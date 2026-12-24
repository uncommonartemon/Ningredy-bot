<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\RecordsOperations;
use App\Models\TelegramUpdate;
use App\Services\Buyout\BuyoutSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/** The buyout page's settings from the chat, the same as the admin page «Настройки → Выкуп» (decision of 2026-12-23). */
class ManageBuyoutSite implements Tool
{
    use RecordsOperations;

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'The settings of the buyout page («страница выкупа»), a separate site where people offer used technology to the shop: '
            .'name (its wordmark), legal_name, company_id (IČO) and legal_address (who buys), visits (the address for bringing things; empty - only the post is offered), '
            .'phone, email, closed (true stops taking requests). They are apart from the shop\'s own contacts (ManageShopContacts). '
            .'action=show reads everything; action=set changes only the fields given (an empty string clears one). The form is open only when '
            .'legal_name and a phone or email are set and closed is false; `form_open` says it. The page\'s domain is set on the server, not here.';
    }

    public function handle(Request $request): Stringable|string
    {
        $action = (string) $request->string('action');
        $answer = fn (array $site): array => ['settings' => $site, 'form_open' => BuyoutSite::forPage()['open'], 'host' => BuyoutSite::host()];
        try {
            if ($action === 'show') {
                return $this->json(['ok' => true, ...$answer(BuyoutSite::get())]);
            }
            if ($action !== 'set') {
                return $this->json(['ok' => false, 'error' => 'Unknown action.']);
            }
            $fields = array_intersect_key((array) ($request['fields'] ?? []), array_flip(BuyoutSite::FIELDS));
            if ($fields === []) {
                return $this->json(['ok' => false, 'error' => 'No field was given. Fields: '.implode(', ', BuyoutSite::FIELDS).'.']);
            }

            return $this->json($this->recordOperation($this->update, class_basename(self::class), 'set_buyout_site', ['fields' => $fields],
                function () use ($fields, $answer): array {
                    $before = BuyoutSite::get();

                    return ['before' => array_intersect_key($before, $fields), ...$answer(BuyoutSite::save($fields))];
                }));
        } catch (Throwable $exception) {
            return $this->json(['ok' => false, 'error' => mb_substr($exception->getMessage(), 0, 800)]);
        }
    }

    public function schema(JsonSchema $schema): array
    {
        $line = fn (string $what) => $schema->string()->max(255)->description($what);

        return [
            'action' => $schema->string()->enum(['show', 'set'])->required(),
            'fields' => $schema->object([
                'name' => $line('The page\'s name.'),
                'legal_name' => $line('Who buys: a company or a person.'),
                'company_id' => $line('IČO.'),
                'legal_address' => $line('The buyer\'s registered address.'),
                'visits' => $line('Where things may be brought in person.'),
                'phone' => $line('A phone number.'),
                'email' => $line('A mail address.'),
                'closed' => $schema->boolean()->description('true: the page takes no requests.'),
            ])->description('For set: only the fields to change.'),
        ];
    }
}
