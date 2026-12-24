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
            .'name (its wordmark), legal_name, company_id (IČO) and legal_address (who buys), visits (the address for bringing things; empty - only the post is offered), parcels (the address for parcels, shown only to a seller who agreed to a price; '
            .'empty - the page says the address comes with the reply), '
            .'phone, email, whatsapp and telegram (buttons beside the form), closed (true stops taking requests). The terms the page tells a seller, each '
            .'optional, and the page is silent about one that is not set: reply_hours, offer_days, postage, return_cost, payout, payout_days, '
            .'kinds_off, examples. Write only a term the person named: it is a promise to strangers. They are apart from the shop\'s own contacts (ManageShopContacts). '
            .'action=show reads everything; action=set changes only the fields given (an empty string clears a line, 0 a number, "none" a choice, an empty list a list; a list is replaced whole). The form is open only when '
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
            // A number and a choice have no empty value in the tool's schema: these stand for it.
            foreach ($fields as $field => $value) {
                if ((isset(BuyoutSite::NUMBERS[$field]) && $value === 0) || (isset(BuyoutSite::CHOICES[$field]) && $value === 'none')) {
                    $fields[$field] = null;
                }
            }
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
        $number = fn (string $field, string $what) => $schema->integer()->min(0)->max(BuyoutSite::NUMBERS[$field])->description($what.' 0 clears it.');
        $line = fn (string $what) => $schema->string()->max(255)->description($what);

        return [
            'action' => $schema->string()->enum(['show', 'set'])->required(),
            'fields' => $schema->object([
                'name' => $line('The page\'s name.'),
                'legal_name' => $line('Who buys: a company or a person.'),
                'company_id' => $line('IČO.'),
                'legal_address' => $line('The buyer\'s registered address.'),
                'visits' => $line('Where things may be brought in person.'),
                'parcels' => $line('Where parcels are sent; seen only by a seller who agreed to a price.'),
                'phone' => $line('A phone number.'),
                'email' => $line('A mail address.'),
                'whatsapp' => $line('A WhatsApp number with its country code, +420...'),
                'telegram' => $line('A Telegram user name.'),
                'reply_hours' => $number('reply_hours', 'Within how many hours, counted on working days, the shop answers.'),
                'offer_days' => $number('offer_days', 'How many days a price the shop named stands.'),
                'postage' => $schema->string()->enum([...BuyoutSite::CHOICES['postage'], 'none'])->description('Who pays the way to the shop; refund - the seller pays and the shop returns it after the purchase.'),
                'return_cost' => $schema->string()->enum([...BuyoutSite::CHOICES['return_cost'], 'none'])->description('Who pays the way back when there is no deal after the check.'),
                'payout' => $schema->array()->items($schema->string()->enum(BuyoutSite::LISTS['payout']))->description('How the money is paid: cash - at the handover in person (said only while visits is set), transfer - to a bank account.'),
                'payout_days' => $number('payout_days', 'Within how many working days after the check the money is paid.'),
                'kinds_off' => $schema->array()->items($schema->string()->enum(BuyoutSite::LISTS['kinds_off']))->description('Kinds not bought for the moment: shown with a note, not to be chosen.'),
                'examples' => $schema->array()->max(BuyoutSite::MOST_EXAMPLES)->items($schema->object([
                    'model' => $schema->string()->max(BuyoutSite::EXAMPLE_MODEL)->required(),
                    'price' => $schema->integer()->min(1)->max(BuyoutSite::EXAMPLE_PRICE)->required()->description('Whole crowns.'),
                ]))->description('Real past purchases of the shop and what was paid; the page shows them from three on. Never invented.'),
                'closed' => $schema->boolean()->description('true: the page takes no requests.'),
            ])->description('For set: only the fields to change.'),
        ];
    }
}
