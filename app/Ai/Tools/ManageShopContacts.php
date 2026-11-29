<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\RecordsOperations;
use App\Models\TelegramUpdate;
use App\Services\Catalog\ShopContacts;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/**
 * The shop's contacts from the chat, through the same setting as the admin page
 * «Настройки → Витрина» (decision of 2026-11-29).
 */
class ManageShopContacts implements Tool
{
    use RecordsOperations;

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'How a visitor of the site reaches the shop («контакты магазина», «телефон на сайте», «часы работы», «адрес», «IČO»): '
            .'phone, email, telegram (a username or a t.me link), whatsapp (a number in international format), address, map_url, hours, '
            .'and the seller\'s identification - legal_name, company_id (IČO), vat_id (DIČ), legal_note. The site shows what is filled: '
            .'contacts at the foot of every page and the ways to write or call under a product\'s price; nothing while nothing is filled. '
            .'action=show reads everything; action=set changes only the fields given in fields (an empty string clears a field). '
            .'hours is a list of {days: [1..7], from: "10:00", to: "18:00"} with 1 = Monday; it replaces all hours, an empty list clears them; '
            .'a day that is not listed is closed.';
    }

    public function handle(Request $request): Stringable|string
    {
        $action = (string) $request->string('action');
        try {
            if ($action === 'show') {
                return $this->json(['ok' => true, 'contacts' => ShopContacts::get(), 'shown_on_site' => ShopContacts::forStorefront() !== null]);
            }
            if ($action !== 'set') {
                return $this->json(['ok' => false, 'error' => 'Unknown action.']);
            }
            $fields = array_intersect_key((array) ($request['fields'] ?? []), array_flip(ShopContacts::FIELDS));
            if ($fields === []) {
                return $this->json(['ok' => false, 'error' => 'No contact field was given. Fields: '.implode(', ', ShopContacts::FIELDS).'.']);
            }

            return $this->json($this->recordOperation($this->update, class_basename(self::class), 'set_contacts', ['fields' => $fields],
                function () use ($fields): array {
                    $before = ShopContacts::get();
                    $after = ShopContacts::save($fields);

                    return ['before' => array_intersect_key($before, $fields), 'contacts' => $after, 'shown_on_site' => ShopContacts::forStorefront() !== null];
                }));
        } catch (Throwable $exception) {
            return $this->json(['ok' => false, 'error' => mb_substr($exception->getMessage(), 0, 800)]);
        }
    }

    public function schema(JsonSchema $schema): array
    {
        $line = fn (string $what) => $schema->string()->max(500)->description($what);

        return [
            'action' => $schema->string()->enum(['show', 'set'])->required(),
            'fields' => $schema->object([
                'phone' => $line('As the shop writes it: +420 777 123 456.'),
                'email' => $line('The shop\'s mail address.'),
                'telegram' => $line('A username (@shop) or a t.me link.'),
                'whatsapp' => $line('A number in international format.'),
                'address' => $line('Where the shop is.'),
                'map_url' => $line('A link to the place on a map.'),
                'hours' => $schema->array()->max(7)->items($schema->object([
                    'days' => $schema->array()->items($schema->integer()->min(1)->max(7))->required(),
                    'from' => $schema->string()->required(),
                    'to' => $schema->string()->required(),
                ])),
                'legal_name' => $line('The seller: a company or a person.'),
                'company_id' => $line('IČO.'),
                'vat_id' => $line('DIČ.'),
                'legal_note' => $line('The register entry, as the seller is obliged to state it.'),
            ])->description('For set: only the fields to change.'),
        ];
    }
}
