<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\TellsOffers;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\ProductVariant;
use App\Models\TelegramUpdate;
use App\Services\Catalog\PlainColour;
use App\Services\Catalog\ProductSearch;
use App\Services\Catalog\SearchWord;
use App\Services\Catalog\TypedCodes;
use App\Services\Catalog\UnitNumber;
use App\Services\Products\ProductCondition;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * The assistant's look into the catalog: before anything else is done with a product, and before a search on the internet
 * is paid for. It finds by the same words as the admin and the storefront (`ProductSearch`, `SearchWord`), and first of
 * all by a code that stands whole in what was typed (`TypedCodes`): a sticker's line is mostly codes, and an item the shop
 * has already must not be searched and written a second time (decision of 2026-12-22).
 */
class SearchCatalog implements Tool
{
    use TellsOffers;

    /** As many words as a sticker's line has: the size may be its last one. */
    private const int WORDS = 24;

    /** How many cards are named when none is what was asked for. */
    private const int NEAREST = 3;

    /** What may be asked for beside the words, and what stands for «not asked». */
    private const array UNFILTERED = ['active_only' => false, 'product_type' => '', 'brand' => '', 'cpu' => '', 'gpu' => '', 'color' => '', 'condition' => null,
        'ram_min' => null, 'ram_max' => null, 'price_min' => null, 'price_max' => null];

    /** The filters a card may fail though it has every word: they are named among what it lacks. */
    private const array UNSAID = ['product_type' => ['product_type'], 'condition' => ['condition'], 'ram' => ['ram_min', 'ram_max'], 'price' => ['price_min', 'price_max']];

    /** Words that name a part, sold by itself or built into a computer. */
    private const string PART = '/(?<!\p{L})(?:gpu|cpu|ssd|ram|motherboard|видеокарт|процессор|материн|оператив)/u';

    /** The share of the cards a word that tells one item from the others is on. */
    private const float RARE = 0.05;

    /**
     * The words of a request, not of a product: a whole phrase may come as the query («Покажи последние активные товары
     * локального каталога»). By their beginnings, so that one entry stands for every case, number and gender.
     */
    private const string ASKING = '/^(?:найди|найти|найд[её]|покаж|поиск|ищи|есть$|наш[аиеу]?$|нас$|у$|баз[аеуы]$|привет|здравствуй|как$|как(?:ой|ая|ие|ую)$|дела$|товар|котор|каталог|можеш|сможе|пожалуйст'
        .'|нужн|име[ею]т|последн|актив|локальн|налич|сколько$|что$|вс[её]$|список|списк|цен[аыеу]$|ценой$|стоит$|прода[жеёю]|магазин|склад[аеу]?$|остат|остал|сейчас$|карточк'
        .'|крон|кч$|kč$|czk$|eur$|евро$|грн$|гб$|gb$|find$|show$|list$|product$|products$|catalog$|stock$|price$|please$)/u';

    /**
     * Words a card need not say: the type of goods, a condition, which is a field of its own, and what a person adds for
     * himself. A card that has them comes before one that has not.
     */
    private const string LOOSE = '~^(?:ноутбук|laptop|notebook|компьютер|desktop|workstation|компонент|component|детал|комплектующ|ram$|рам$|озу$'
        .'|игров|gaming$|graphics$|generation$|inch|дюйм|нов(?:ый|ая|ое|ые|ую|ого|ой|ых|ий|а|е|і)$|б/?у$|new$|used$)~u';

    public function __construct(private readonly ?TelegramUpdate $update = null) {}

    public function description(): Stringable|string
    {
        return 'Search the complete local electronics catalog, including product attributes and variants. Use this before web research. Pass structured brand, type, CPU, GPU, RAM, color or price filters when the request contains them. Words are found however they are typed: in any language, case or ending, a size in any notation, a code with or without its hyphens and spaces. Results explicitly show whether a product is published and active, whether it is on sale (on_sale), and whether the public site shows it (shown_on_site, with not_shown_reason: not_published, off_sale, priced_variant_inactive - on sale, its configuration with a price is switched off -, no_price - on sale, no configuration has a price - or sold_out - on sale, nothing in stock to sell; it comes back to the site by itself when units come). active_only lists what the site shows, so a sold-out product is not in it: before calling an item missing from the catalog, search without active_only. A product whose SKU, MPN, EAN or model code stands whole in the query is listed first with exact_code_match=true; one whose code is a part of a longer code of the query (a sticker line with a lot or serial) follows with code_part_match=true and the rest in extra_in_query; one whose code differs from the one typed only by signs that look alike (0 and O, 1 and I, 8 and B) with similar_code_match=true: the sticker was misread. One whose model name stands whole in the query has model_match=true: the same model, so compare its size, colour, version and condition with what was asked. A query that is the number of a stock unit (U-000642, u642, №642) finds the product of that unit, with the number in matched_unit: it says nothing of the product\'s own name or model. «#12» is a product\'s id as well: the product with that id has matched_product_id, and when another one has matched_unit, ask which was meant. words_not_found names words of the query that the card has nowhere: another size or version there means another item, a serial number, a batch or a date does not. When nothing fits, count is 0 and `nearest` names up to three cards, each with what it lacks (words of the query, or the name of a filter it fails) and with similar_code when its code is a sign or two away from the one typed (a slip, or the next size of the line): not what was asked, unless only marks of one piece, another spelling of the same name or a filter you guessed yourself is lacking. A product with several offers (configurations switched on, each of its own condition and price) lists each in `offers` with its condition, price (null: none, and the site does not offer it) and how many are in stock; with active_only, only those the site offers.';
    }

    public function handle(Request $request): Stringable|string
    {
        $input = $request->all();
        $query = trim((string) ($input['query'] ?? ''));
        $limit = min(max((int) ($input['limit'] ?? 5), 1), 10);
        $filters = $this->filters($input, $query);
        // A unit's number, however it is shortened, finds the product of the unit (decision of 2026-12-23). «#642» is the
        // unit alone; «U2723» is a monitor's name as well, so there the unit's product only joins what the words find.
        $number = UnitNumber::marked($query);
        $owner = $number?->unit()?->variant?->product_id;
        // «#12» is how the bot writes a product's id too: the product with that id is listed beside the unit's.
        $byId = $number?->productId === null ? null : Product::query()->whereKey($number->productId)->value('id');
        $query = ($owner !== null || $byId !== null) && $number->signed ? $number->code : $query;
        [$words, $telling, $said] = $this->asked($query, $filters);
        $having = array_map(fn (SearchWord $word): array => array_flip(array_filter([...self::having($word, $filters['active_only']), $owner, $byId])), $words);
        $lacks = fn (int $id, array $of): array => array_values(array_map(fn (int $at): string => $words[$at]->typed,
            array_filter($of, fn (int $at): bool => ! isset($having[$at][$id]))));

        // A code names one sellable item: its product comes first, whatever the other words and the filters say of it.
        $codes = $this->codesTyped($query, $filters['active_only']);
        $whole = array_keys(array_filter($codes, fn (array $match): bool => $match['by'] !== 'name'));
        // The others have every telling word, or the name of the model when none has every word, and the most of the rest.
        $rest = array_values(array_diff(array_keys($words), $said));
        $found = function (string $type) use ($filters, $whole, $codes, $telling, $rest, $lacks): array {
            $fitting = array_diff($this->fitting([...$filters, 'product_type' => $type])->latest('id')->pluck('id')->all(), $whole);
            $found = array_filter($fitting, fn (int $id): bool => $lacks($id, $telling) === []) ?: array_filter($fitting, fn (int $id): bool => isset($codes[$id]));
            $least = $found === [] ? 0 : min(array_map(fn (int $id): int => count($lacks($id, $rest)), $found));
            $found = array_filter($found, fn (int $id): bool => count($lacks($id, $rest)) === $least);
            // «i7-4770» is in «i7-4770S» as well: the card whose model is the whole of it comes first.
            usort($found, fn (int $one, int $other): int => isset($codes[$other]) <=> isset($codes[$one]));

            return $found;
        };
        // «SSD» and «RAM» are said of a part and of a computer that has one: the parts come first, and shut nothing out.
        $part = $filters['product_type'] === '' && preg_match(self::PART, mb_strtolower($query)) === 1;
        $listed = array_slice([...$whole, ...(($part ? $found('component') : []) ?: $found($filters['product_type']))], 0, $limit);

        $products = Product::query()->whereKey($listed)->withPricedOffer()
            ->with(['brand:id,name', 'category:id,name,slug', 'attributes.definition:id,key,label', 'variants.attributes.definition:id,key,label'])
            ->get()->sortBy(fn (Product $product): int => (int) array_search($product->id, $listed, true))->values();
        $offers = ProductVariant::query()->whereIn('product_id', $listed)->tap(fn (Builder $variant) => $this->offered($variant, $filters))->pluck('id')->all();
        $rows = $products->map(fn (Product $product): array => $this->row($product, $codes[$product->id] ?? null, $offers, $filters, $words,
            // A code is the item itself, and a sticker says much beside it; a model is made in several sizes.
            ($codes[$product->id]['by'] ?? null) === 'code' ? [] : $lacks($product->id, array_values(array_filter($rest,
                fn (int $at): bool => preg_match(self::LOOSE, mb_strtolower($words[$at]->typed)) !== 1)))))->all();
        // A card that is here for its unit says so, or it would pass for one whose name has the word.
        $rows = array_map(fn (array $row): array => [...$row, ...($row['id'] === $owner ? ['matched_unit' => $number->code] : []),
            ...($row['id'] === $byId ? ['matched_product_id' => $byId] : [])], $rows);

        return json_encode([
            'count' => count($rows),
            'searched_local_catalog' => true,
            'products' => $rows,
            ...($rows === [] && $words !== [] ? ['nearest' => $this->nearest($query, $words, [...$telling, ...$said], $having, $filters, array_keys($codes))] : []),
            'matching_drafts' => $this->matchingDrafts($query, array_map(fn (int $at): SearchWord => $words[$at], $telling)),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> what was asked for beside the words, by the names of the tool's own fields */
    private function filters(array $input, string $query): array
    {
        $text = fn (string $key): string => trim((string) ($input[$key] ?? ''));
        $filters = [...self::UNFILTERED, 'active_only' => filter_var($input['active_only'] ?? false, FILTER_VALIDATE_BOOL),
            'product_type' => trim((string) ($input['product_type'] ?? $this->computerSaid($query))),
            'brand' => $text('brand'), 'cpu' => $text('cpu'), 'gpu' => $text('gpu'), 'color' => $text('color'),
            'condition' => in_array($input['condition'] ?? null, ProductCondition::VALUES, true) ? $input['condition'] : null];
        foreach (['ram_min', 'ram_max', 'price_min', 'price_max'] as $key) {
            $filters[$key] = $this->number($input[$key] ?? null);
        }
        // A size is the memory when the words say so; «SSD 512 ГБ» asks for no such laptop.
        if ($filters['ram_min'] === null && preg_match('/(?<![\d.,])(\d+(?:[.,]\d+)?)\s*(?:gb|гб)\s*(?:of\s+)?(?:ram|рам|озу|оператив)/iu', $query, $match) === 1) {
            $filters['ram_min'] = $filters['ram_max'] = (float) str_replace(',', '.', $match[1]);
        }

        return $filters;
    }

    /**
     * The words of the query, and of them those that name the item - no card is listed without them - and those a filter has
     * answered already. A size may be missing on a card, so it is told, not demanded.
     *
     * @param  array<string, mixed>  $filters
     * @return array{0: list<SearchWord>, 1: list<int>, 2: list<int>} the words, the places of the telling ones and of the answered ones
     */
    private function asked(string $query, array $filters): array
    {
        $numbers = array_filter([$filters['price_min'], $filters['price_max']], fn (?float $number): bool => $number !== null);
        $kept = array_filter(preg_split('/\s+/u', mb_scrub($query)) ?: [], function (string $word) use ($numbers): bool {
            $word = mb_strtolower((string) preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $word));

            return $word !== '' && preg_match(self::ASKING, $word) !== 1 && ! (is_numeric($word) && in_array((float) $word, $numbers, true));
        });
        // What the filters name is looked for by the same words when no card fits them. A sign between them: «RTX 5070» and
        // «16 GB», asked for apart, are no words that follow each other.
        $named = array_filter([$filters['brand'], $filters['cpu'], $filters['gpu'], $filters['color']], fn (string $value): bool => $value !== '');
        $words = SearchWord::of(implode(' ; ', [implode(' ', $kept), ...$named]), self::WORDS);
        $said = $telling = [];
        foreach ($words as $at => $word) {
            $answered = array_filter($named, fn (string $value): bool => $word->matches($value)) !== []
                || ($filters['color'] !== '' && PlainColour::isPlain($word->typed) && PlainColour::isPlain($filters['color'])
                    && array_intersect(PlainColour::rows($word->typed), PlainColour::rows($filters['color'])) !== []);
            if ($answered) {
                $said[] = $at;
            } elseif (! $word->size && preg_match(self::LOOSE, mb_strtolower($word->typed)) !== 1) {
                $telling[] = $at;
            }
        }

        return [$words, $telling, $said];
    }

    /** @return list<int> the products a word names: as everywhere in the admin, and by the colour of a configuration */
    private static function having(SearchWord $word, bool $activeOnly): array
    {
        $plain = PlainColour::isPlain($word->typed) ? PlainColour::under(PlainColour::rows($word->typed)) : [];

        return Product::query()->when($activeOnly, fn (Builder $products): Builder => $products->visibleInCatalog())
            ->where(fn (Builder $any): Builder => ProductSearch::having($any, $word)
                ->orWhereHas('variants', fn (Builder $variant): Builder => $word->in($variant, 'color')->when($plain !== [], fn (Builder $shade): Builder => $shade->orWhereIn('color', $plain))))
            ->pluck('id')->all();
    }

    /**
     * The products the filters leave.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Product>
     */
    private function fitting(array $filters): Builder
    {
        $offered = array_filter(array_diff_key($filters, array_flip(['active_only', 'product_type', 'brand'])), fn (mixed $value): bool => $value !== null && $value !== '');

        return Product::query()
            ->when($filters['active_only'], fn (Builder $products): Builder => $products->visibleInCatalog())
            ->when($filters['product_type'] !== '', fn (Builder $products): Builder => $products->whereIn('product_type', self::types($filters['product_type'])))
            ->when($filters['brand'] !== '', fn (Builder $products): Builder => $products->whereIn('brand_id', self::brands($filters['brand'])))
            ->when($offered !== [], fn (Builder $products): Builder => $products->whereHas('variants', fn (Builder $variant) => $this->offered($variant, $filters)));
    }

    /** @return list<string> a monitor is a component on one card and something other on the next: nothing tells the two apart */
    private static function types(string $type): array
    {
        return in_array($type, ['component', 'other'], true) ? ['component', 'other'] : [$type];
    }

    /** @return list<int> the brands a name means: by any of its spellings, or by its words */
    private static function brands(string $name): array
    {
        $words = SearchWord::of($name);

        return Brand::query()->get()->filter(fn (Brand $brand): bool => $brand->spells($name)
            || array_filter($words, fn (SearchWord $word): bool => ! $word->matches($brand->name)) === [])->modelKeys();
    }

    /**
     * The configurations that are what the filters ask for: all of it in one configuration.
     *
     * @param  Builder<ProductVariant>  $variant
     * @param  array<string, mixed>  $filters
     */
    private function offered(Builder $variant, array $filters): void
    {
        // «gray» or «серый» finds «Luna Grey» too, as the storefront's filter does; «Luna Grey» asked by name finds it alone.
        $color = $filters['color'];
        $plain = $color !== '' && PlainColour::isPlain($color) ? PlainColour::under(PlainColour::rows($color)) : [];
        $variant->when($filters['condition'] !== null, fn (Builder $q): Builder => $q->where('condition', $filters['condition']))
            // What the site offers: an active configuration with a price and something to sell (decisions of 2026-12-19 and 2026-12-23).
            ->when($filters['active_only'], fn (Builder $q): Builder => $q->offered())
            ->when($color !== '', fn (Builder $q): Builder => $q->where(fn (Builder $named): Builder => $named->where('color', 'like', '%'.addcslashes($color, '%_\\').'%')
                ->when($plain !== [], fn (Builder $either): Builder => $either->orWhereIn('color', $plain))))
            ->when($filters['price_min'] !== null, fn (Builder $q): Builder => $q->where('price', '>=', $filters['price_min']))
            ->when($filters['price_max'] !== null, fn (Builder $q): Builder => $q->where('price', '<=', $filters['price_max']));
        foreach (['cpu', 'gpu'] as $key) {
            $words = SearchWord::of($filters[$key]);
            if ($words !== []) {
                // A processor and a graphics card have no such characteristic: they are it, by their names.
                $variant->where(fn (Builder $either): Builder => self::whose($either, $key, function (Builder $value) use ($words): void {
                    foreach ($words as $word) {
                        $word->in($value, 'value');
                    }
                })->orWhereHas('product', function (Builder $product) use ($words): void {
                    foreach ($words as $word) {
                        $product->where(fn (Builder $named): Builder => ProductSearch::named($named, $word));
                    }
                }));
            }
        }
        if ($filters['ram_min'] !== null || $filters['ram_max'] !== null) {
            $variant->where(fn (Builder $either): Builder => self::whose($either, 'ram', fn (Builder $value): Builder => $value
                ->when($filters['ram_min'] !== null, fn (Builder $q): Builder => $q->where('numeric_value', '>=', $filters['ram_min']))
                ->when($filters['ram_max'] !== null, fn (Builder $q): Builder => $q->where('numeric_value', '<=', $filters['ram_max']))));
        }
    }

    /**
     * The configurations with such a value of a characteristic: their own, or their product's where they have none.
     *
     * @param  Builder<ProductVariant>  $variant
     * @return Builder<ProductVariant>
     */
    private static function whose(Builder $variant, string $key, \Closure $value): Builder
    {
        $of = fn (Builder $values): Builder => $values->whereHas('definition', fn (Builder $definition): Builder => $definition->where('key', $key));

        return $variant->whereHas('attributes', fn (Builder $own): Builder => $of($own)->where($value))
            ->orWhere(fn (Builder $inherited): Builder => $inherited->whereDoesntHave('attributes', $of)
                ->whereHas('product.attributes', fn (Builder $shared): Builder => $of($shared)->whereNull('product_variant_id')->where($value)));
    }

    /**
     * The products whose code or model stands whole in the query, the surest first: the code itself, a code inside the
     * longer line of a sticker, one read with signs that look alike, then a model of several words («Core i7-14700»),
     * which many sizes and colours may share.
     *
     * @return array<int, array{by: string, code: string, variant_id: ?int, line?: string, rest?: string, misread?: string}> by product id
     */
    private function codesTyped(string $query, bool $activeOnly): array
    {
        $typed = new TypedCodes($query);
        $found = [];
        $note = function (int $product, string $by, ?string $code, ?int $variant) use ($typed, &$found): void {
            $standing = $typed->standing($code);
            if ($standing !== null) {
                $rank = match (true) {
                    $by === 'name' => 3,
                    isset($standing['misread']) => 2,
                    default => $standing['line'] === null ? 0 : 1,
                };
                $found[$product][$rank] ??= ['by' => $by, 'code' => (string) $code, 'variant_id' => $variant, ...array_filter($standing, is_string(...))];
            }
        };
        foreach (self::codes($activeOnly) as [$product, $by, $code, $variant]) {
            $note($product, $by, $code, $variant);
        }
        $surest = array_map(fn (array $ranks): array => ['rank' => min(array_keys($ranks)), ...$ranks[min(array_keys($ranks))]], $found);
        uasort($surest, fn (array $one, array $other): int => $one['rank'] <=> $other['rank']);

        return $surest;
    }

    /**
     * Every code of the catalog, read as plain rows: each is looked for in the text, not the text's words among the codes.
     *
     * @return iterable<array{0: int, 1: string, 2: ?string, 3: ?int}> the product, what it is («code», the «model», or the
     *                                                                 «name» of a model of several words), the code, the configuration
     */
    private static function codes(bool $activeOnly): iterable
    {
        $variants = ProductVariant::query()
            ->when($activeOnly, fn (Builder $variant): Builder => $variant->offered()->whereHas('product', fn (Builder $product): Builder => $product->visibleInCatalog()))
            ->orderBy('id')->toBase()->get(['id', 'product_id', ...ProductSearch::CODES]);
        foreach ($variants as $variant) {
            foreach (ProductSearch::CODES as $kind) {
                yield [(int) $variant->product_id, 'code', $variant->{$kind}, (int) $variant->id];
            }
        }
        $products = Product::query()->when($activeOnly, fn (Builder $product): Builder => $product->visibleInCatalog())->orderBy('id')->toBase()->get(['id', 'model']);
        foreach ($products as $product) {
            yield [(int) $product->id, preg_match('/\s/u', trim((string) $product->model)) === 1 ? 'name' : 'model', $product->model, null];
        }
    }

    /**
     * What no card is, by the cards nearest to it: the ones of the model a filter has left out, the ones whose code is a
     * sign or two away, or those that share a word few cards have in their name or a code. A brand, a size, two signs («R7»
     * is in «R732» too) and a word of a description are shared by things that have nothing to do with each other.
     *
     * @param  list<SearchWord>  $words
     * @param  list<int>  $telling  those that name an item, in the query or in a filter
     * @param  list<array<int, int>>  $having  the products of every word
     * @param  array<string, mixed>  $filters
     * @param  list<int>  $models  the products whose model stands whole in the query
     * @return list<array<string, mixed>>
     */
    private function nearest(string $query, array $words, array $telling, array $having, array $filters, array $models): array
    {
        $typed = new TypedCodes($query);
        $similar = $away = [];
        foreach (self::codes($filters['active_only']) as [$product, $by, $code]) {
            $signs = $by === 'name' ? null : $typed->away($code);
            if ($signs !== null && $signs < ($away[$product] ?? 3)) {
                [$similar[$product], $away[$product]] = [$code, $signs];
            }
        }
        $all = Product::query()->count();
        $brands = Brand::query()->pluck('name');
        $rare = ['name' => [], 'brand' => []];
        foreach (array_filter($telling, fn (int $at): bool => mb_strlen($words[$at]->typed) > 2) as $at) {
            $named = array_intersect(array_keys($having[$at]), Product::query()->where(fn (Builder $any): Builder => ProductSearch::named($any, $words[$at])
                ->orWhereHas('variants', fn (Builder $variant): Builder => $words[$at]->in($variant, ...ProductSearch::CODES)))->pluck('id')->all());
            $of = $brands->contains(fn (string $name): bool => $words[$at]->matches($name)) ? 'brand' : 'name';
            if (count($named) <= max(self::NEAREST, $of === 'name' ? $all * self::RARE : 0)) {
                $rare[$of] = [...$rare[$of], ...$named];
            }
        }
        $near = array_map(fn (int $signs): float => (4 - $signs) * log(1 + $all), $away);
        foreach ($having as $at => $ids) {
            foreach (array_keys($ids) as $id) {
                $near[$id] = ($near[$id] ?? 0) + log(1 + $all / count($ids)) * (mb_strlen($words[$at]->typed) > 2 ? 1 : 0.25);
            }
        }
        $near = array_intersect_key($near, array_flip([...$models, ...array_keys($similar)] ?: $rare['name'] ?: $rare['brand']));
        arsort($near);
        $ids = array_slice(array_keys(array_filter($near, fn (float $weight): bool => $weight >= max($near) / 2)), 0, self::NEAREST);
        $fails = array_map(fn (array $keys): array => array_diff($ids, $this->fitting([...self::UNFILTERED, ...array_intersect_key($filters, array_flip($keys))])
            ->whereKey($ids)->pluck('id')->all()), $ids === [] ? [] : self::UNSAID);

        return Product::query()->whereKey($ids)->with('variants')->withPricedOffer()->get()
            ->sortBy(fn (Product $product): int => (int) array_search($product->id, $ids, true))
            ->map(function (Product $product) use ($words, $having, $fails, $models, $similar): array {
                $variant = $product->variants->sortByDesc('is_default')->first();

                return ['id' => $product->id, 'title' => $product->title, ...(in_array($product->id, $models, true) ? ['model_match' => true] : []),
                    ...(isset($similar[$product->id]) ? ['similar_code' => $similar[$product->id]] : []), 'condition' => $variant?->condition, 'price' => $variant?->price,
                    'currency' => $variant?->currency, 'in_stock' => (int) $product->variants->sum('quantity'), ...$product->siteState(),
                    'lacks' => [
                        ...array_values(array_map(fn (int $at): string => $words[$at]->typed,
                            array_filter(array_keys($words), fn (int $at): bool => ! isset($having[$at][$product->id])))),
                        ...array_keys(array_filter($fails, fn (array $ids): bool => in_array($product->id, $ids, true))),
                    ]];
            })->values()->all();
    }

    /**
     * @param  array<string, mixed>|null  $match
     * @param  list<int>  $offers  the configurations the filters leave
     * @param  array<string, mixed>  $filters
     * @param  list<SearchWord>  $words
     * @param  list<string>  $lacking
     * @return array<string, mixed>
     */
    private function row(Product $product, ?array $match, array $offers, array $filters, array $words, array $lacking): array
    {
        // Its configurations as the site offers them when active_only asks for what the site shows; the other filters are
        // not applied to a product listed for its code.
        $offered = $match !== null && $filters['active_only'] ? ProductVariant::offeredAmong($product->variants)->modelKeys() : null;
        $variants = $product->variants->sortBy([['is_default', 'desc'], ['id', 'asc']])
            ->filter(fn (ProductVariant $variant): bool => $match === null || $match['by'] === 'name' ? in_array($variant->id, $offers, true)
                : $offered === null || in_array($variant->id, $offered, true))->values();
        $variant = ($match === null ? null : $variants->firstWhere('id', $match['variant_id'])) ?? $variants->first();
        // The configuration's own characteristics, and those of the product a word of the query names: a card has many.
        $shown = $product->attributes->whereNull('product_variant_id')
            ->filter(fn (AttributeValue $value): bool => array_filter($words, fn (SearchWord $word): bool => $word->matches($value->value)) !== [])
            ->concat($variant?->attributes ?? []);

        return [
            ...match (true) {
                $match === null => [],
                $match['by'] === 'name' => ['model_match' => true, 'matched_model' => $match['code']],
                isset($match['misread']) => ['similar_code_match' => true, 'matched_code' => $match['code'], 'query_code' => Str::upper($match['misread'])],
                // «BM9C1a» is one item to who types it alone, and another one with a size the card does not have.
                $match['by'] === 'model' && ! isset($match['line']) && $lacking !== [] => ['model_match' => true, 'matched_model' => $match['code']],
                isset($match['line']) => ['code_part_match' => true, 'matched_code' => $match['code'], 'query_code' => Str::upper($match['line']),
                    'extra_in_query' => Str::upper($match['rest'])],
                default => ['exact_code_match' => true, 'matched_code' => $match['code']],
            },
            ...($lacking === [] ? [] : ['words_not_found' => $lacking]),
            'id' => $product->id,
            'title' => $product->title,
            'brand' => $product->brand?->name,
            'model' => $product->model,
            'product_type' => $product->product_type,
            'category' => $product->category?->name,
            'status' => $product->status,
            'active' => $product->is_active,
            // on_sale false = taken off sale: the card sleeps until the same product comes in again.
            // shown_on_site false = the site does not show it, not_shown_reason says why: no_price is a
            // product on sale that waits for a price (decision of 2026-12-19), priced_variant_inactive one on
            // sale whose configuration with a price is switched off, sold_out one with nothing to sell (2026-12-23).
            ...$product->siteState(),
            'in_stock' => (int) $variants->sum('quantity'),
            'variant_id' => $variant?->id,
            'condition' => $variant?->condition,
            'price' => $variant?->price,
            'currency' => $variant?->currency,
            'stock_status' => $variant?->stock_status,
            'color' => $variant?->color,
            'attributes' => $shown->mapWithKeys(fn (AttributeValue $value): array => [$value->definition?->key ?? 'attribute' => $value->value])->all(),
            // A product of several offers (decision of 2026-12-13): a price or a condition said of «it» is asked about.
            // Under active_only its configurations were read as the site offers them, each with a price (decision of
            // 2026-12-19); otherwise one switched on without a price is named too, with none: it is the one a price
            // is given to next.
            ...($variants->where('is_active', true)->count() > 1
                ? ['offers' => $variants->where('is_active', true)->map(fn (ProductVariant $offer): array => self::offer($offer))->values()->all()] : []),
        ];
    }

    /**
     * Drafts of this operator waiting for a decision about the same product: a new search for one of them would pay again
     * for a card that is already there. The same one by its code, or by every word that names an item.
     *
     * @param  list<SearchWord>  $telling
     * @return list<array{id: int, title: ?string, model: ?string}>
     */
    private function matchingDrafts(string $query, array $telling): array
    {
        if ($this->update === null || $query === '') {
            return [];
        }
        $typed = new TypedCodes($query);

        return ProductDraft::query()->where('status', 'pending_review')
            ->where('requested_by_telegram_user_id', $this->update->telegram_user_id)
            ->latest('id')->get(['id', 'title', 'model', 'specifications'])
            ->filter(function (ProductDraft $draft) use ($typed, $telling): bool {
                $values = array_filter(array_column((array) $draft->specifications, 'value'), 'is_string');
                $codes = array_filter((array) $draft->specifications, fn (mixed $row): bool => is_array($row) && is_string($row['value'] ?? null)
                    && in_array(Str::lower((string) ($row['key'] ?? '')), ['sku', 'mpn', 'gtin', 'ean', 'upc'], true));

                return array_filter([$draft->model, ...array_column($codes, 'value')], fn (?string $code): bool => $typed->standing($code) !== null) !== []
                    || ($telling !== [] && array_filter($telling, fn (SearchWord $word): bool => array_filter([$draft->title, $draft->model, ...$values],
                        fn (?string $text): bool => $word->matches($text)) === []) === []);
            })
            ->take(5)->map(fn (ProductDraft $draft): array => ['id' => $draft->id, 'title' => $draft->title, 'model' => $draft->model])->values()->all();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->required(),
            'product_type' => $schema->string()->enum(['laptop', 'desktop', 'component', 'other']),
            'brand' => $schema->string(),
            'cpu' => $schema->string(),
            'gpu' => $schema->string(),
            'ram_min' => $schema->number(),
            'ram_max' => $schema->number(),
            'color' => $schema->string()->description('A plain colour in any language finds every shade of it («gray» finds «Luna Grey»); the maker\'s own name finds that one.'),
            'condition' => $schema->string()->enum(ProductCondition::VALUES),
            'price_min' => $schema->number(),
            'price_max' => $schema->number(),
            'active_only' => $schema->boolean(),
            'limit' => $schema->integer(),
        ];
    }

    /** The type of a computer the words name; what is a part of one says nothing sure (`PART`). */
    private function computerSaid(string $query): string
    {
        $query = Str::lower($query);

        return match (true) {
            Str::contains($query, ['laptop', 'notebook', 'ноутбук', 'macbook']) => 'laptop',
            Str::contains($query, ['desktop', 'workstation', 'компьютер', 'готовый пк', 'mini pc']) => 'desktop',
            default => '',
        };
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
