<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\RecordsOperations;
use App\Models\TelegramUpdate;
use App\Services\Catalog\BuyerNotes;
use App\Services\Products\CatalogLocales;
use App\Services\Products\ProductCondition;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/**
 * What the shop tells a buyer beside a price, from the chat, through the same setting as the admin page
 * «Настройки → Витрина» (decision of 2026-12-23).
 */
class ManageBuyerNotes implements Tool
{
    use RecordsOperations;

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'What a product\'s page on the site tells a buyer beside the price («цены с НДС / без НДС», «что значит б/у на сайте», «строка о доставке», '
            .'«самовывоз»). vat: with, without, or an empty string for «not said». conditions: one short sentence for each condition, saying what it means in this '
            .'shop. delivery: one line about delivery and collection, under the cart button. The page shows what is filled and nothing in place of the rest. '
            .'action=show reads everything; action=set changes only what is given, an empty string clears it. Each text is written for every language of the site ('
            .implode(', ', CatalogLocales::storefrontLocales()).'), at most '.BuyerNotes::LENGTH.' characters: translate what the person said, add nothing to it. '
            .'`without_text` names the languages a text still lacks; a visitor reading one of them sees the main language\'s.';
    }

    public function handle(Request $request): Stringable|string
    {
        $action = (string) $request->string('action');
        try {
            if ($action === 'show') {
                return $this->json(['ok' => true, ...self::shown()]);
            }
            if ($action !== 'set') {
                return $this->json(['ok' => false, 'error' => 'Unknown action.']);
            }
            $fields = self::given(array_intersect_key((array) ($request['fields'] ?? []), array_flip(BuyerNotes::FIELDS)));
            if ($fields === []) {
                return $this->json(['ok' => false, 'error' => 'Nothing to set was given. Fields: '.implode(', ', BuyerNotes::FIELDS).'.']);
            }

            return $this->json($this->recordOperation($this->update, class_basename(self::class), 'set_buyer_notes', ['fields' => $fields],
                function () use ($fields): array {
                    $before = BuyerNotes::get();
                    BuyerNotes::save($fields);

                    return ['before' => array_intersect_key($before, $fields), ...self::shown()];
                }));
        } catch (Throwable $exception) {
            return $this->json(['ok' => false, 'error' => mb_substr($exception->getMessage(), 0, 800)]);
        }
    }

    /**
     * A model may send the optional fields it does not use as null, down to one language of a text: not given, and never
     * a wish to clear. Only an empty string clears.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function given(array $fields): array
    {
        return array_filter(array_map(fn (mixed $value): mixed => is_array($value) ? self::given($value) : $value, $fields),
            fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /** @return array{notes: array<string, mixed>, without_text: array<string, list<string>>} */
    private static function shown(): array
    {
        $notes = BuyerNotes::get();
        $lacks = fn (array $texts): array => array_values(array_diff(CatalogLocales::storefrontLocales(), array_keys($texts)));

        // A text nobody wrote in any language is a choice, not a gap.
        return ['notes' => $notes, 'without_text' => array_filter(array_map($lacks,
            array_filter([...$notes['conditions'], 'delivery' => $notes['delivery']])))];
    }

    public function schema(JsonSchema $schema): array
    {
        $texts = fn (string $what) => $schema->object(array_map(
            fn (string $language) => $schema->string()->max(BuyerNotes::LENGTH)->description($language), CatalogLocales::STOREFRONT_OPTIONS))->description($what);

        return [
            'action' => $schema->string()->enum(['show', 'set'])->required(),
            'fields' => $schema->object([
                'vat' => $schema->string()->enum([...BuyerNotes::VAT, ''])->description('Whether the prices on the site include VAT.'),
                'conditions' => $schema->object(array_combine(ProductCondition::VALUES, array_map(
                    fn (string $condition) => $texts('What «'.$condition.'» means in this shop.'), ProductCondition::VALUES))),
                'delivery' => $texts('How the goods reach the buyer.'),
            ])->description('For set: only what to change.'),
        ];
    }
}
