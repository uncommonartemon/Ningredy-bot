<?php

namespace App\Services\Catalog;

use App\Filament\Support\LocalizedName;
use App\Jobs\GoOverCategoryValues;
use App\Jobs\TranslateProductText;
use App\Models\AiOperation;
use App\Models\AttributeDefinition;
use App\Models\Category;
use App\Models\Product;
use App\Models\TelegramUpdate;
use App\Services\Products\CardTranslationState;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDOException;
use Throwable;

/**
 * The values of the catalog put in order on request (decision of 2026-12-22): the work of `catalog:file-values --model
 * --apply`, started by a button of the admin or by a phrase in the chat. It rewrites many products at once and cannot be
 * taken back, so it is two steps: a pass asks the model category by category and only writes down what it would join;
 * then, on a separate word, exactly what was shown is joined, without a model.
 *
 * A pass is one row of `ai_operations`, so an update of the bot does not lose it and the journal of operations shows it.
 * `payload`: the categories to go over, by slug, and who asked. `result`: the categories `done`, the ones that `failed`
 * and why, the `proposals` with their numbers, the chats that were `shown` them, and what was `applied`. Only the last
 * pass counts: its numbers are the ones a person has before their eyes.
 *
 * One category is one job (`GoOverCategoryValues`). The worker that answers the chat serves this queue too: the whole
 * catalog in one job would keep the bot silent for minutes, between two categories it is free to answer.
 */
final class ValuesPass
{
    public const string ACTION = 'values_pass';

    /** A pass that has not moved for this long has lost its worker: it does not hold up a new one. */
    public const int DEAD_AFTER_MINUTES = 15;

    public function __construct(private readonly AttributeValueKeeper $keeper, private readonly CardTranslationState $translations) {}

    /**
     * Starts a pass over the categories named, each with the kinds under it, or over every category with products. One
     * pass runs at a time: while one does, it is the one returned and nothing is started. A message that is handled
     * twice gets the pass it started the first time.
     *
     * @param  list<string>  $slugs
     * @return AiOperation|null null when these categories have no products; `isFor()` tells whether it is the one asked for
     */
    public function start(array $slugs, string $by, ?TelegramUpdate $asked = null): ?AiOperation
    {
        $categories = $this->categories($slugs);
        if ($categories === []) {
            return null;
        }
        sort($slugs);
        $key = $asked === null ? null : self::ACTION.':'.$asked->id.':'.substr(sha1(implode(' ', $slugs)), 0, 16);
        $pass = DB::transaction(function () use ($categories, $slugs, $by, $asked, $key): AiOperation {
            $standing = ($key === null ? null : AiOperation::query()->where('idempotency_key', $key)->first()) ?? $this->running();
            if ($standing !== null) {
                return $standing;
            }
            // A pass its worker left behind is closed: should its job come back later, there is nothing for it to go on with.
            foreach (AiOperation::query()->where('action', self::ACTION)->where('status', 'running')->get() as $dead) {
                [$done, $of] = self::progress($dead);
                $dead->update(['status' => 'failed', 'executed_at' => now(), 'error' => "Остановился: просмотрено категорий {$done} из {$of}. Начат новый."]);
            }

            return AiOperation::query()->create([
                'telegram_update_id' => $asked?->id, 'telegram_user_id' => $asked?->telegram_user_id,
                'tool' => class_basename(self::class), 'action' => self::ACTION, 'idempotency_key' => $key, 'status' => 'running',
                'payload' => ['categories' => $categories, 'named' => $slugs, 'by' => $by],
                'result' => ['done' => [], 'failed' => [], 'proposals' => []],
            ]);
        });
        if ($pass->wasRecentlyCreated) {
            GoOverCategoryValues::dispatch($pass->id, $categories[0]);
        }

        return $pass;
    }

    /**
     * Whether this message asked for this pass, and not for other categories while it was under way.
     *
     * @param  list<string>  $slugs
     */
    public static function isFor(AiOperation $pass, TelegramUpdate $asked, array $slugs): bool
    {
        sort($slugs);

        return (int) $pass->telegram_update_id === (int) $asked->id && $pass->payload['named'] === $slugs;
    }

    public function last(): ?AiOperation
    {
        return AiOperation::query()->where('action', self::ACTION)->latest('id')->first();
    }

    /** The pass under way, if there is one. */
    public function running(): ?AiOperation
    {
        $last = $this->last();

        return $last?->status === 'running' && $last->updated_at->gt(now()->subMinutes(self::DEAD_AFTER_MINUTES)) ? $last : null;
    }

    /** The last pass while something it found waits for a word. */
    public function waiting(): ?AiOperation
    {
        $last = $this->last();

        return $last !== null && $last->status !== 'running' && self::open($last) !== [] ? $last : null;
    }

    /** @return array{0: int, 1: int} how many categories of how many a pass has gone over */
    public static function progress(AiOperation $pass): array
    {
        return [count($pass->result['done'] ?? []) + count($pass->result['failed'] ?? []), count($pass->payload['categories'] ?? [])];
    }

    /** @return list<int> the numbers that wait for a word: neither joined, nor found changed, nor left out */
    public static function open(AiOperation $pass): array
    {
        $applied = self::applied($pass->result);

        return array_values(array_diff(array_column($pass->result['proposals'] ?? [], 'number'), $applied['joined'], $applied['changed'], $applied['left']));
    }

    /**
     * What was done with the proposals: their numbers by what became of them, how many values were rewritten, by whom and when.
     *
     * @param  array<string, mixed>|null  $result
     * @return array{joined: list<int>, changed: list<int>, left: list<int>, values: int, by: ?string, at: ?string}
     */
    public static function applied(?array $result): array
    {
        return [...['joined' => [], 'changed' => [], 'left' => [], 'values' => 0, 'by' => null, 'at' => null], ...($result['applied'] ?? [])];
    }

    /**
     * One category, for the job that has it: what the model would join is written down and the next category is queued.
     *
     * @return AiOperation|null the pass, when this was the last of its categories
     */
    public function goOver(int $passId, string $slug): ?AiOperation
    {
        $pass = AiOperation::query()->find($passId);
        if ($pass === null || ! in_array($slug, self::ahead($pass), true)) {
            return null;
        }
        // The fifteen minutes are counted from here, not from the wait in the queue behind a long search.
        $pass->touch();
        try {
            $category = Category::query()->where('slug', $slug)->first();
            $found = $category === null ? [] : $this->keeper->fileCategory($category, true, false);
        } catch (Throwable $exception) {
            report($exception);

            return $this->close($passId, $slug, failure: ['why' => $exception instanceof PDOException ? 'database' : 'model', 'error' => self::brief($exception)]);
        }

        return $this->close($passId, $slug, $found);
    }

    /**
     * A category whose job died: it is named in the result, and the pass goes on.
     *
     * @return AiOperation|null the pass, when this was the last of its categories
     */
    public function lost(int $passId, string $slug, ?Throwable $exception): ?AiOperation
    {
        return $this->close($passId, $slug, failure: match (true) {
            // The queue's own words name a class of the program, not what happened to the category.
            $exception instanceof TimeoutExceededException => ['why' => 'timeout', 'error' => ''],
            $exception instanceof MaxAttemptsExceededException => ['why' => 'stopped', 'error' => ''],
            default => ['why' => 'stopped', 'error' => self::brief($exception)],
        });
    }

    /**
     * What a pass proposes as a person reads it, by number: the category and the characteristic are named in the
     * language of whoever reads.
     *
     * @param  list<int>|null  $numbers  null - all of them
     * @return Collection<int, array{number: int, category: string, category_name: string, key: string, characteristic: string, from: string, to: string, rows: int, by: string}>
     */
    public function proposals(AiOperation $pass, ?array $numbers = null): Collection
    {
        $proposals = collect($pass->result['proposals'] ?? [])->when($numbers !== null, fn (Collection $all): Collection => $all->whereIn('number', $numbers));
        $categories = self::categoryNames($proposals->pluck('category')->unique()->values()->all());
        $characteristics = AttributeDefinition::query()->whereIn('key', $proposals->pluck('key')->unique()->values()->all())->get()
            ->mapWithKeys(fn (AttributeDefinition $definition): array => [$definition->key => LocalizedName::of($definition)]);

        return $proposals->map(fn (array $proposal): array => [...$proposal,
            'category_name' => $categories[$proposal['category']] ?? $proposal['category'],
            'characteristic' => $characteristics[$proposal['key']] ?? $proposal['name']])->keyBy('number');
    }

    /**
     * The categories that were not gone over, those with one reason in one line: «ОЗУ, SSD: модель не ответила (…)».
     *
     * @return list<string>
     */
    public function failures(AiOperation $pass): array
    {
        $failed = collect($pass->result['failed'] ?? []);
        $names = self::categoryNames($failed->pluck('category')->all());

        return $failed->groupBy(fn (array $category): string => match ($category['why']) {
            'model' => __('модель не ответила'),
            'database' => __('ошибка базы данных'),
            'timeout' => __('не хватило времени'),
            default => __('работа прервалась'),
        }.(blank($category['error']) ? '' : ' ('.$category['error'].')'))
            ->map(fn (Collection $same, string $reason): string => $same->take(10)->map(fn (array $category): string => $names[$category['category']] ?? $category['category'])->implode(', ')
                .($same->count() > 10 ? ' '.__('и ещё :count', ['count' => $same->count() - 10]) : '').': '.$reason)->values()->all();
    }

    /**
     * Remembers that a chat was sent the result: only a message that came after it can be the person's word on it. The
     * first time counts, so a list shown once more does not take back a word given since.
     */
    public function shownIn(AiOperation $pass, string $chatId): void
    {
        $this->change($pass, function (array $result) use ($chatId): array {
            $result['shown'][$chatId] ??= (int) TelegramUpdate::query()->max('id');

            return $result;
        });
    }

    /** Whether the chat had the result before this message came. */
    public static function shownBefore(AiOperation $pass, TelegramUpdate $message): bool
    {
        $last = $pass->result['shown'][(string) $message->chat_id] ?? null;

        return $last !== null && $message->id > $last;
    }

    /**
     * Joins the proposals with these numbers, exactly as they were shown and without a model. Every category is a
     * transaction of its own, which also writes down what became of its proposals: what is done is not done twice, and a
     * category that could not be written waits for the same word again. What waited and was not named is left as it was;
     * it can still be named by its number.
     *
     * Returned is what this word did, by number; `failed` names the categories nothing was written in, and why.
     *
     * @param  list<int>  $numbers
     * @return array{joined: list<int>, changed: list<int>, left: list<int>, values: int, failed: list<string>}
     */
    public function apply(AiOperation $pass, array $numbers, string $by): array
    {
        [$joined, $changed, $left, $values, $failed, $touched] = [[], [], [], 0, [], []];
        foreach ($this->proposals($pass, $numbers)->groupBy('category') as $slug => $chosen) {
            try {
                $written = [];
                $mine = [[], []];
                $this->change($pass, function (array $result) use ($slug, $chosen, &$written, &$mine): array {
                    $applied = self::applied($result);
                    // The admin and the chat may have the same list open: whoever comes second finds it done.
                    $open = $chosen->whereNotIn('number', [...$applied['joined'], ...$applied['changed']])->values();
                    $category = Category::query()->where('slug', (string) $slug)->first();
                    $written = $category === null || $open->isEmpty() ? [] : $this->keeper->joinShown($category, $open->all());
                    $marks = array_flip(array_map(AttributeValueKeeper::mark(...), $written));
                    $mine = $open->partition(fn (array $proposal): bool => isset($marks[AttributeValueKeeper::mark($proposal)]))
                        ->map(fn (Collection $part): array => $part->pluck('number')->all())->all();

                    return [...$result, 'applied' => [...$applied, 'joined' => [...$applied['joined'], ...$mine[0]],
                        'changed' => [...$applied['changed'], ...$mine[1]], 'values' => $applied['values'] + array_sum(array_column($written, 'rows'))]];
                });
            } catch (Throwable $exception) {
                report($exception);
                $failed[] = $chosen[0]['category_name'].': '.self::brief($exception);

                continue;
            }
            // Counted only now: what was taken back with its transaction was not done.
            [$joined, $changed] = [[...$joined, ...$mine[0]], [...$changed, ...$mine[1]]];
            $values += array_sum(array_column($written, 'rows'));
            array_push($touched, ...array_merge(...array_column($written, 'products')));
        }
        $this->change($pass, function (array $result) use ($numbers, $by, &$left): array {
            $applied = self::applied($result);
            $left = array_values(array_diff(array_column($result['proposals'], 'number'), $applied['joined'], $applied['changed'], $numbers));

            return [...$result, 'applied' => [...$applied, 'left' => $left, 'by' => $by, 'at' => now()->toIso8601String()]];
        });
        // A value rewritten in a spelling that has no translation yet is translated like any new text, once per product.
        foreach ($touched === [] ? [] : array_intersect(array_unique($touched), $this->translations->pendingProductIds()) as $productId) {
            TranslateProductText::dispatch((int) $productId);
        }

        return ['joined' => $joined, 'changed' => $changed, 'left' => $left, 'values' => $values, 'failed' => $failed];
    }

    /**
     * The categories with products, or of them the ones named with the kinds under them, in the order of the catalog.
     *
     * @param  list<string>  $slugs
     * @return list<string>
     */
    private function categories(array $slugs): array
    {
        $order = array_flip(app(CatalogMap::class)->slugs());

        return Category::query()->whereIn('id', Product::query()->whereNotNull('category_id')->select('category_id'))
            ->when($slugs !== [], fn ($query) => $query->whereIn('id', collect($slugs)->flatMap(fn (string $slug): array => Category::treeIdsBySlug($slug))->unique()->all()))
            // One that is switched off is not in the map and goes last.
            ->pluck('slug')->sortBy(fn (string $slug): int => $order[$slug] ?? PHP_INT_MAX)->values()->all();
    }

    /** @return list<string> the categories a pass still has before it; none once it is over */
    private static function ahead(AiOperation $pass): array
    {
        return $pass->status !== 'running' ? [] : array_values(array_diff($pass->payload['categories'], $pass->result['done'],
            array_column($pass->result['failed'], 'category')));
    }

    /**
     * Writes down what came of a category and goes on: to the next one, or, after the last, to a finished pass whose
     * proposals have their numbers.
     *
     * @param  list<array<string, mixed>>  $found
     * @param  array{why: string, error: string}|null  $failure
     */
    private function close(int $passId, string $slug, array $found = [], ?array $failure = null): ?AiOperation
    {
        $pass = DB::transaction(function () use ($passId, $slug, $found, $failure): ?AiOperation {
            $pass = AiOperation::query()->lockForUpdate()->find($passId);
            // A pass closed meanwhile, or a job run twice: there is nothing to add.
            if ($pass === null || ! in_array($slug, self::ahead($pass), true)) {
                return null;
            }
            $result = $pass->result;
            if ($failure !== null) {
                $result['failed'][] = ['category' => $slug, ...$failure];
            } else {
                $result['done'][] = $slug;
                array_push($result['proposals'], ...array_map(fn (array $change): array => array_diff_key($change, ['products' => true]), $found));
            }
            $pass->fill(['result' => $result]);
            if (self::ahead($pass) === []) {
                $pass->fill(['result' => [...$result, 'proposals' => self::numbered($result['proposals'])], 'executed_at' => now(),
                    // A pass that went over nothing at all has failed; one category out of many is told in its result.
                    ...($result['done'] === [] ? ['status' => 'failed', 'error' => $result['failed'][0]['error']] : ['status' => 'completed'])]);
            }
            $pass->save();

            return $pass;
        });
        if ($pass === null || $pass->status !== 'running') {
            return $pass;
        }
        GoOverCategoryValues::dispatch($pass->id, self::ahead($pass)[0]);

        return null;
    }

    /**
     * The numbers a person names them by. What the model proposed comes first: those are the ones to check, and a chat
     * shows only as many as one message holds.
     *
     * @param  list<array<string, mixed>>  $proposals
     * @return list<array<string, mixed>>
     */
    private static function numbered(array $proposals): array
    {
        return collect($proposals)->sortBy(fn (array $proposal): int => $proposal['by'] === 'model' ? 0 : 1)->values()
            ->map(fn (array $proposal, int $index): array => ['number' => $index + 1, ...$proposal])->all();
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $change  from the result as it is now to what it becomes */
    private function change(AiOperation $pass, callable $change): void
    {
        DB::transaction(function () use ($pass, $change): void {
            $fresh = AiOperation::query()->lockForUpdate()->findOrFail($pass->id);
            $fresh->update(['result' => $change($fresh->result)]);
        });
        $pass->refresh();
    }

    /**
     * @param  list<string>  $slugs
     * @return array<string, string> slug => the name in the language of whoever reads
     */
    private static function categoryNames(array $slugs): array
    {
        return Category::query()->with('translations')->whereIn('slug', $slugs)->get()
            ->mapWithKeys(fn (Category $category): array => [$category->slug => (string) LocalizedName::of($category)])->all();
    }

    private static function brief(?Throwable $exception): string
    {
        return mb_substr(Str::squish((string) $exception?->getMessage()), 0, 200);
    }
}
