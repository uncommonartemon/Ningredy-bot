<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\RecordsOperations;
use App\Exceptions\RefusedInTheChat;
use App\Jobs\AuditCharacteristics;
use App\Models\AiOperation;
use App\Models\AttributeDefinition;
use App\Models\TelegramUpdate;
use App\Services\Catalog\AttributeDictionary;
use App\Services\Catalog\AttributeKeeper;
use App\Services\Catalog\CatalogMap;
use App\Services\Catalog\ValuesPass;
use App\Services\Telegram\ShownChanges;
use App\Services\Telegram\TelegramDatabaseOperator;
use App\Services\Telegram\ValuesPassMessage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use RuntimeException;
use Stringable;
use Throwable;

/**
 * The characteristic dictionary from the chat (decision of 2026-11-13): merge two characteristics
 * that mean one property, and have the dictionary's model propose merges and groups. The values
 * the characteristics hold are put in order here too (decision of 2026-12-22, `ValuesPass`): a
 * pass the bot shows itself, and what it showed on the person's word in a later message.
 */
class ManageCharacteristicDictionary implements Tool
{
    use RecordsOperations;

    private const array ACTIONS = ['audit', 'merge', 'review', 'apply', 'values', 'values_show', 'values_apply'];

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'The characteristic dictionary keeps one characteristic per meaning. action=audit («аудит характеристик», «наведи '
            .'порядок в характеристиках») starts the audit: the model reads every characteristic with its values and products, '
            .'fixes what it is sure of and sends the doubtful cases to this chat with buttons. action=merge with from_key and into_key moves every '
            .'value of from_key into into_key (a value the product already has under into_key stays), keeps from_key and its names as '
            .'other names of into_key so the bot never creates it again, and removes from_key; a built-in key always stays, so the '
            .'merge may go the other way (the result says swapped). Merge when the operator says two characteristics are one. '
            .'action=review asks the dictionary\'s model for duplicates and for groups of characteristics without one; it changes '
            .'nothing: show the proposals to the operator in Russian. action=apply applies the proposals the operator confirmed: '
            .'proposals_json {"merges":[{"from":"…","into":"…"}],"groups":[{"key":"…","group":{"id":1,"name":"Memory","name_cs":null}}]} '
            .'copied from the review. Other names of a characteristic are its aliases column (ManageDatabase). '
            .'All these are about characteristics, their names; the values they hold are another thing: action=values («сведи значения», «в фильтре '
            .'одно и то же написано по-разному») has the model find the spellings of one value, over every category with products or those in '
            .'`category`. It is paid, takes minutes and writes nothing: the bot sends the numbered list «было → станет» here itself. '
            .'action=values_apply writes what that list showed, without a model, once the person agreed in a later message: «примени» - all of it, '
            .'«кроме 3 и 7» - except="3, 7", «только 1-5» - only="1-5". action=values_show has the bot send the last list again, from=N the rest of '
            .'a long one. With `problems` nothing was done: say what they name.';
    }

    public function handle(Request $request): Stringable|string
    {
        try {
            app(TelegramDatabaseOperator::class)->assertAuthorized($this->update);
            $action = (string) ($request['action'] ?? '');
            if ($action === 'audit') {
                AuditCharacteristics::dispatch((string) $this->update->chat_id);

                return $this->json(['ok' => true, 'started' => true,
                    'to_do' => 'The audit runs now. Tell the operator in one sentence that the bot sends the result here itself: what was fixed at once and buttons for each doubtful case.']);
            }
            if ($action === 'review') {
                return $this->json(['ok' => true, ...app(AttributeKeeper::class)->review(),
                    'to_do' => 'Nothing is applied yet. Show these proposals to the operator and apply only what they confirm.']);
            }
            if ($action === 'merge') {
                $from = AttributeDefinition::query()->where('key', (string) ($request['from_key'] ?? ''))->first();
                $into = AttributeDefinition::query()->where('key', (string) ($request['into_key'] ?? ''))->first();
                throw_if($from === null || $into === null, RuntimeException::class, 'No characteristic with that key; read attribute_definitions first.');
                $result = $this->recordOperation($this->update, class_basename(self::class), 'merge_characteristics',
                    ['from' => $from->key, 'into' => $into->key], fn (): array => app(AttributeDictionary::class)->merge($from, $into),
                    AttributeDefinition::class, $into->id);

                return $this->json(['ok' => true, ...$result]);
            }
            if ($action === 'apply') {
                $proposals = json_decode((string) ($request['proposals_json'] ?? ''), true, 16, JSON_THROW_ON_ERROR);
                $result = $this->recordOperation($this->update, class_basename(self::class), 'apply_dictionary_review', (array) $proposals,
                    fn (): array => app(AttributeKeeper::class)->apply((array) ($proposals['merges'] ?? []), (array) ($proposals['groups'] ?? [])));

                return $this->json(['ok' => true, ...$result]);
            }

            return $this->json(match ($action) {
                'values' => $this->startValues((array) $request->array('category')),
                'values_show' => $this->showValues($request->integer('from')),
                'values_apply' => $this->applyValues($request->string('only')->toString(), $request->string('except')->toString()),
                default => ['ok' => false, 'error' => 'action must be one of: '.implode(', ', self::ACTIONS).'.'],
            });
        } catch (RefusedInTheChat $refused) {
            return $this->json(['ok' => false, 'written' => false, 'problems' => $refused->problems]);
        } catch (Throwable $exception) {
            return $this->json(['ok' => false, 'error' => mb_substr($exception->getMessage(), 0, 800),
                'message' => 'Не сделано из-за ошибки. Скажи это оператору прямо.']);
        }
    }

    /**
     * @param  array<mixed>  $slugs
     * @return array<string, mixed>
     */
    private function startValues(array $slugs): array
    {
        $slugs = array_values(array_unique(array_filter(array_map('strval', $slugs), 'filled')));
        $unknown = array_values(array_diff($slugs, app(CatalogMap::class)->slugs()));
        if ($unknown !== []) {
            throw RefusedInTheChat::because('category_not_found', 'Name the categories by their slugs from the catalog map.', ['category' => $unknown]);
        }
        $pass = app(ValuesPass::class)->start($slugs, $this->who(), $this->update)
            ?? throw RefusedInTheChat::because('no_products', 'These categories have no products, so there are no values to compare. Say so.', ['category' => $slugs]);
        [$done, $of] = ValuesPass::progress($pass);
        if (! ValuesPass::isFor($pass, $this->update, $slugs)) {
            throw RefusedInTheChat::because('already_running', 'One pass runs at a time, and this one is under way: say how far it is. '
                .'When it is over, action=values_show has the bot send its result here.', ['done' => $done, 'of' => $of, 'started_by' => $pass->payload['by']]);
        }

        return ['ok' => true, 'started' => true, 'written' => false, 'categories' => $of,
            'to_do' => 'Tell the person in one sentence that the bot goes over the values, category by category, for some minutes, sends the list «было → станет» here itself, and changes nothing until they say so.'];
    }

    /** @return array<string, mixed> */
    private function showValues(int $from): array
    {
        $pass = $this->finishedPass();
        $last = count($pass->result['proposals']);
        if ($from > max(1, $last)) {
            throw RefusedInTheChat::because('no_such_numbers', 'The list ends before this number.', ['from' => $from, 'last' => $last]);
        }

        return ['ok' => true, 'sent' => true, 'written' => false, ...app(ValuesPassMessage::class)->send($pass, (string) $this->update->chat_id, max(1, $from)),
            'to_do' => 'The bot has just sent the list to the chat. Do not repeat it: answer with one short sentence.'];
    }

    /**
     * What was shown is written, on a word that came after it. Keyed by the message and what it asked: handled twice, it
     * is answered with what it did the first time.
     *
     * @return array<string, mixed>
     */
    private function applyValues(string $only, string $except): array
    {
        return $this->recordOperation($this->update, class_basename(self::class), 'apply_values', ['only' => $only, 'except' => $except],
            function (callable $commit) use ($only, $except): array {
                $values = app(ValuesPass::class);
                $pass = $this->finishedPass();
                $known = array_column($pass->result['proposals'], 'number');
                if ($known === []) {
                    throw RefusedInTheChat::because('nothing_to_join', 'The last pass has nothing to join. Say so; `not_looked_at` names the categories it could not go over, and why.',
                        ['not_looked_at' => $values->failures($pass)]);
                }
                if (! ValuesPass::shownBefore($pass, $this->update)) {
                    throw RefusedInTheChat::because(ShownChanges::NOT_SHOWN, 'This message came before the list did, so it is no word on it. Call action=values_show and wait for their next message.');
                }
                $applied = ValuesPass::applied($pass->result);
                $asked = array_diff(self::numbers($only, $known) ?? ValuesPass::open($pass), self::numbers($except, $known) ?? []);
                $over = array_values(array_intersect($asked, [...$applied['joined'], ...$applied['changed']]));
                $chosen = array_values(array_diff($asked, $over));
                if ($chosen === []) {
                    throw $applied['at'] === null ? RefusedInTheChat::because('nothing_chosen', 'Nothing is left of the list when these numbers are taken out. Ask which ones to join.')
                        : RefusedInTheChat::because('already_applied', 'This was applied already: say when and how much. What was left out (`left`) stays as it is; to join it too the person names its numbers.',
                            ['applied_at' => $applied['at'], 'by' => $applied['by'], 'joined' => count($applied['joined']), 'values' => $applied['values'], 'left' => $applied['left']]);
                }
                $done = $values->apply($pass, $chosen, $this->who());

                return $commit(fn (): array => ['ok' => $done['failed'] === [], 'written' => $done['joined'] !== [],
                    'joined' => count($done['joined']), 'values' => $done['values'], 'left' => $done['left'], ...($over === [] ? [] : ['already_applied' => $over]),
                    'changed_since' => $values->proposals($pass, $done['changed'])->map(fn (array $proposal): array => ['number' => $proposal['number'],
                        'category' => $proposal['category_name'], 'characteristic' => $proposal['characteristic'], 'from' => $proposal['from'], 'to' => $proposal['to']])->values()->all(),
                    'not_written' => $done['failed'],
                    'next' => 'Say how many spellings were joined and in how many values. `changed_since` were not touched: the products changed after the list was made. '
                        .'`left` were left out. `not_written` names a category nothing was written in, and why: the same words once more finish it.']);
            }, staged: true);
    }

    /** The last pass, once it is over; until then the answer says how things stand. */
    private function finishedPass(): AiOperation
    {
        $values = app(ValuesPass::class);
        $pass = $values->last() ?? throw RefusedInTheChat::because('never_looked', 'Nobody has looked for the spellings yet, so there is no list. Offer to start: action=values.');
        if ($pass->status !== 'running') {
            return $pass;
        }
        [$done, $of] = ValuesPass::progress($pass);

        throw $values->running() !== null
            ? RefusedInTheChat::because('still_running', 'The pass is still under way: say how far it is. Nothing can be applied before its list is sent.', ['done' => $done, 'of' => $of])
            : RefusedInTheChat::because('stopped', 'The pass has not moved for a quarter of an hour: say how far it got. A new one can be started with action=values.', ['done' => $done, 'of' => $of]);
    }

    /**
     * «1-5, 8» as the numbers of the list. What cannot be read as such is asked about, never taken for something else.
     *
     * @param  list<int>  $known
     * @return list<int>|null null when none were named
     */
    private static function numbers(string $said, array $known): ?array
    {
        $parts = preg_split('/[\s,;]+/u', trim((string) preg_replace('/\s*[-–—]\s*/u', '-', $said)), flags: PREG_SPLIT_NO_EMPTY);
        $numbers = [];
        foreach ($parts as $part) {
            if (preg_match('/^(\d{1,5})(?:-(\d{1,5}))?$/', $part, $range) !== 1) {
                throw RefusedInTheChat::because('unclear_numbers', 'Give the numbers of the list as «3, 7» or «1-5, 8»; when the words do not tell which, ask.', ['numbers' => $said]);
            }
            $numbers = [...$numbers, ...range((int) $range[1], (int) ($range[2] ?? $range[1]))];
        }
        $strange = array_values(array_diff($numbers, $known));
        if ($strange !== []) {
            throw RefusedInTheChat::because('no_such_numbers', 'The list has no such numbers. Say how far it goes and ask.', ['numbers' => array_slice($strange, 0, 20), 'last' => max($known)]);
        }

        return $numbers === [] ? null : $numbers;
    }

    /** Whose word it was, as the admin names it. */
    private function who(): string
    {
        return filled($this->update->username) ? '@'.$this->update->username : 'Telegram '.$this->update->telegram_user_id;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(self::ACTIONS)->required(),
            'from_key' => $schema->string()->max(255),
            'into_key' => $schema->string()->max(255),
            'proposals_json' => $schema->string()->max(100000),
            'category' => $schema->array()->max(200)->items($schema->string()->enum(app(CatalogMap::class)->slugs()))
                ->description('For values: only these categories, by slug; a node with kinds stands for all of them. Omit for the whole catalog.'),
            'only' => $schema->string()->max(500)->description('For values_apply: only these numbers of the list, as «1-5, 8». Omit for all.'),
            'except' => $schema->string()->max(500)->description('For values_apply: all but these numbers of the list, as «3, 7».'),
            'from' => $schema->integer()->min(1)->description('For values_show: the number to list from, when the person asks for the rest.'),
        ];
    }
}
