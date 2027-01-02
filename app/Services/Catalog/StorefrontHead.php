<?php

namespace App\Services\Catalog;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Products\CatalogLocales;
use App\Services\Support\SiteHttps;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Support\Header;

/**
 * What a storefront page tells a reader that does not run it (decision of 2026-12-05): a search
 * engine, and the preview a messenger draws under a link. The pages are drawn in the browser, and
 * the HTML the server sent carried the program's name for a title and nothing else: a link to a
 * product in a chat came without its photo, name or price. The head now carries the page's title,
 * a description, the page's own address and a picture, in the visitor's language - the shop's
 * main one for a reader without the page's cookie, as a search engine is.
 */
final class StorefrontHead
{
    /** The shop's name, as resources/js/brand.js writes it; StorefrontHeadTest keeps them equal. */
    public const SHOP = 'Ningready';

    /** A description is cut to what a search result shows. */
    public const DESCRIPTION_LENGTH = 160;

    /** How schema.org names what the shop calls a product's availability and condition. */
    private const AVAILABILITY = ['in_stock' => 'https://schema.org/InStock', 'out_of_stock' => 'https://schema.org/OutOfStock', 'preorder' => 'https://schema.org/PreOrder'];

    /** An opened box is a used item to a search engine: its three conditions are new, refurbished and used. */
    private const CONDITION = ['new' => 'https://schema.org/NewCondition', 'refurbished' => 'https://schema.org/RefurbishedCondition',
        'used' => 'https://schema.org/UsedCondition', 'open_box' => 'https://schema.org/UsedCondition'];

    /** As many photos as a product's facts name. */
    private const PHOTOS = 10;

    /** As many kinds of goods as the start page's description names. */
    public const KINDS = 5;

    /**
     * The head's words in the interface languages: the same as in resources/js/i18n.js
     * (`home.title`, `home.titles`, `home.sorts`, `home.sortsAnd`, `home.conditions`, `home.and`, `home.everyOffer`, `home.factPrices`, `catalog`, `notFound.*`,
     * `cart.*`); StorefrontHeadTest keeps them equal, and the sentences made of them equal to the page's own
     * (resources/js/homeWords.js).
     */
    public const TEXTS = [
        'en' => [
            'home' => 'Laptops and components',
            'homes' => ['laptop' => 'Laptops', 'component' => 'Components', 'other' => 'Electronics', 'laptop_other' => 'Laptops and other electronics',
                'component_other' => 'Components and other electronics'],
            'sorts' => ['ram' => 'memory', 'ssd' => 'SSDs', 'cpu' => 'processors', 'gpu' => 'graphics cards', 'laptop' => 'laptops'],
            'sortsAnd' => 'and',
            'conditions' => ['new' => 'new', 'open_box' => 'open-box', 'used' => 'used', 'refurbished' => 'refurbished'],
            'and' => 'and',
            'everyOffer' => 'Condition, price and stock on every offer.',
            'pricesFrom' => 'prices from',
            'catalog' => 'Electronics catalog',
            'notFound' => 'Page not found',
            'notFoundLead' => 'This address leads nowhere: the product may have been sold or taken off sale. Try the search above or choose what you need.',
            'cart' => 'Cart',
            'pieces' => 'pcs',
            'cartEmpty' => 'The cart is empty',
            'cartMissing' => 'This cart no longer exists',
            'cartMissingLead' => 'An address lives half a year after it was last opened. You can start a new cart below.',
        ],
        'cs' => [
            'home' => 'Notebooky a komponenty',
            'homes' => ['laptop' => 'Notebooky', 'component' => 'Komponenty', 'other' => 'Elektronické přístroje', 'laptop_other' => 'Notebooky a další elektronika',
                'component_other' => 'Komponenty a další elektronika'],
            'sorts' => ['ram' => 'paměti', 'ssd' => 'SSD', 'cpu' => 'procesory', 'gpu' => 'grafické karty', 'laptop' => 'notebooky'],
            'sortsAnd' => 'a',
            'conditions' => ['new' => 'nové', 'open_box' => 'rozbalené', 'used' => 'použité', 'refurbished' => 'repasované'],
            'and' => 'i',
            'everyOffer' => 'U každé nabídky vidíte stav, cenu a dostupnost.',
            'pricesFrom' => 'ceny od',
            'catalog' => 'Katalog elektroniky',
            'notFound' => 'Stránka nenalezena',
            'notFoundLead' => 'Tato adresa nikam nevede: produkt mohl být prodán nebo stažen z prodeje. Zkuste hledání nahoře nebo si vyberte, co potřebujete.',
            'cart' => 'Košík',
            'pieces' => 'ks',
            'cartEmpty' => 'Košík je prázdný',
            'cartMissing' => 'Tento košík už neexistuje',
            'cartMissingLead' => 'Odkaz platí půl roku od posledního otevření. Níže můžete sestavit nový košík.',
        ],
        'uk' => [
            'home' => 'Ноутбуки й комплектуючі',
            'homes' => ['laptop' => 'Ноутбуки', 'component' => 'Комплектуючі', 'other' => 'Електронні пристрої', 'laptop_other' => 'Ноутбуки та інша техніка',
                'component_other' => 'Комплектуючі та інша техніка'],
            'sorts' => ['ram' => 'пам’ять', 'ssd' => 'SSD', 'cpu' => 'процесори', 'gpu' => 'відеокарти', 'laptop' => 'ноутбуки'],
            'sortsAnd' => 'й',
            'conditions' => ['new' => 'нові', 'open_box' => 'з відкритої упаковки', 'used' => 'вживані', 'refurbished' => 'відновлені'],
            'and' => 'та',
            'everyOffer' => 'Біля кожного товару – стан, ціна й наявність.',
            'pricesFrom' => 'ціни від',
            'catalog' => 'Каталог техніки',
            'notFound' => 'Сторінку не знайдено',
            'notFoundLead' => 'Ця адреса нікуди не веде: товар могли продати або зняти з продажу. Спробуйте пошук угорі або виберіть, що вам потрібно.',
            'cart' => 'Кошик',
            'pieces' => 'шт.',
            'cartEmpty' => 'Кошик порожній',
            'cartMissing' => 'Цього кошика вже немає',
            'cartMissingLead' => 'Посилання діє пів року від останнього відкриття. Нижче можна зібрати новий кошик.',
        ],
    ];

    /** What the start page's description calls a kind more fully than its title does; the page itself has no such words. */
    private const FULLY = ['en' => ['ram' => 'RAM'], 'cs' => ['ram' => 'paměti RAM'], 'uk' => ['ram' => 'оперативна пам’ять']];

    /** As many parts as the start page's title names, the laptops beside them: `TITLED` in resources/js/homeWords.js. */
    private const TITLED = 3;

    /**
     * The start page: what the shop sells and in which conditions, both as the catalog holds them now.
     *
     * @param  list<string>  $goods  as HomeGoods::sorts() gives them
     * @param  Collection<int, array{category: Category, word: ?string}>  $kinds  as StorefrontHome::largestKinds() gives them
     * @param  list<array{key: string, count: int}>  $conditions  as OfferFacts::conditions() gives them
     * @param  list<string>  $brands  the names of the brands held: a kind may begin with one
     * @return array<string, mixed>
     */
    public function home(Request $request, array $goods, Collection $kinds, array $conditions, array $brands = []): array
    {
        $text = $this->texts($request);
        $locale = CatalogLocales::visitorLocale($request);
        // The laptops stand after the parts, whatever their number: the description reads as the title does.
        $kinds = $kinds->unique(fn (array $kind): string => $kind['word'] ?? 'category '.$kind['category']->slug)
            ->sortBy(fn (array $kind): int => (int) ($kind['word'] === 'laptop'))->values();
        $names = $kinds->map(fn (array $kind): string => $kind['word'] !== null ? (self::FULLY[$locale] ?? [])[$kind['word']] ?? $text['sorts'][$kind['word']]
            : self::withinSentence($this->categoryName($kind['category'], $locale), $brands));
        $told = fn (Collection $names): string => implode(' ', array_filter([
            $names->isEmpty() ? null : self::sentence($this->listed($names->all(), $text['sortsAnd'])), $this->conditionsLine($text, $conditions), $text['everyOffer']]));
        // A kind fewer rather than a sentence cut in the middle.
        while ($names->isNotEmpty() && mb_strlen($told($names)) > self::DESCRIPTION_LENGTH) {
            $names->pop();
        }
        $title = implode(': ', array_filter([$this->sells($text, $goods, $kinds->pluck('word')->filter()->values()->all()), $this->conditionNames($text, self::titled($conditions))]));

        return [...$this->head($request, $title, $told($names), SiteHttps::address('/')), 'schema' => [$this->shop($request)]];
    }

    /** With a capital and a full stop. A name with capitals of its own («iPhone») keeps them. */
    private static function sentence(string $words): string
    {
        $first = (string) strtok($words, ' ,');

        return (mb_strtolower($first) === $first ? Str::ucfirst($words) : $words).'.';
    }

    /**
     * «Paměti, SSD, procesory a notebooky»: as `sellsTitle()` in resources/js/homeWords.js. A catalog with none of the
     * parts the page has words for is named by its sorts of goods.
     *
     * @param  array<string, mixed>  $text
     * @param  list<string>  $goods
     * @param  list<string>  $words
     */
    private function sells(array $text, array $goods, array $words): string
    {
        $parts = array_slice(array_values(array_diff($words, ['laptop'])), 0, self::TITLED);
        if ($parts === []) {
            return array_diff(['laptop', 'component'], $goods) === [] ? $text['home'] : $text['homes'][implode('_', $goods) ?: 'other'];
        }

        return Str::ucfirst($this->listed(array_map(fn (string $word): string => $text['sorts'][$word],
            in_array('laptop', $words, true) ? [...$parts, 'laptop'] : $parts), $text['sortsAnd']));
    }

    /**
     * The conditions a title names: an opened box is left to the description where there are new and used goods. As
     * `titled()` in resources/js/homeWords.js.
     *
     * @param  list<array{key: string}>  $conditions
     * @return list<array{key: string}>
     */
    private static function titled(array $conditions): array
    {
        return array_diff(['new', 'used'], array_column($conditions, 'key')) === []
            ? array_values(array_filter($conditions, fn (array $condition): bool => $condition['key'] !== 'open_box')) : $conditions;
    }

    /**
     * Words in a row, the last joined by «and»: as `listed()` in resources/js/i18n.js. The Ukrainian «й» stands after a
     * vowel only: «процесори й ноутбуки», but «SSD і ноутбуки». A word of one letter is not left at the end of a line.
     *
     * @param  list<string>  $words
     */
    private function listed(array $words, string $and): string
    {
        $last = array_pop($words);
        if ($words === []) {
            return (string) $last;
        }
        $and = $and === 'й' && preg_match('/[аеєиіїоуюя]$/u', end($words)) !== 1 ? 'і' : $and;

        return implode(', ', $words).' '.$and.(mb_strlen($and) === 1 ? "\u{00A0}" : ' ').$last;
    }

    /**
     * A category is a page of its own; a search, a filter or another order is a view of it, and
     * names the category's page as its own address and asks not to be indexed. Its description is made of what it holds:
     * how many products, from what price, in which conditions.
     *
     * @return array<string, mixed>
     */
    public function catalog(Request $request, ?Category $category, bool $narrowed): array
    {
        $text = $this->texts($request);
        $locale = CatalogLocales::visitorLocale($request);
        $name = $category ? $this->categoryName($category, $locale) : $text['catalog'];
        // The head is written into a whole page only: a visit made by the page itself, or its next portion, is not counted for.
        $holds = $request->hasHeader(Header::INERTIA) ? null : OfferFacts::of($category);
        $description = $holds === null || $holds['products'] === 0 ? null : implode(' ', array_filter([
            $name.': '.implode(', ', array_filter([
                self::productCount($holds['products'], $locale),
                $holds['lowest'] ? $text['pricesFrom'].' '.ShownPrice::written($holds['lowest']['price'], $holds['lowest']['currency'], $locale) : null,
            ])).'.',
            $this->conditionsLine($text, $holds['conditions']), $text['everyOffer'],
        ]));

        return [
            ...$this->head($request, $name, $description, $category ? self::categoryAddress($category) : SiteHttps::address('/catalog')),
            'robots' => $narrowed ? 'noindex, follow' : null,
            'schema' => $category ? [$this->trail($request, $category)] : [],
        ];
    }

    /**
     * A category's name after a comma: with a small letter, unless its first word is written with capitals of its own
     * («SSD disky», «iPhone») or is a brand's name.
     *
     * @param  list<string>  $brands
     */
    private static function withinSentence(string $name, array $brands): string
    {
        $word = (string) strtok($name, ' ');
        $rest = mb_substr($word, 1);

        return $rest === '' || mb_strtolower($rest) !== $rest || in_array(mb_strtolower($word), array_map(mb_strtolower(...), $brands), true) ? $name : Str::lcfirst($name);
    }

    /** As `productCount()` in resources/js/i18n.js; StorefrontHeadTest keeps them equal. */
    public static function productCount(int $count, string $locale): string
    {
        [$tens, $hundreds] = [$count % 10, $count % 100];

        return $count.' '.match ($locale) {
            'cs' => $count === 1 ? 'produkt' : ($count >= 2 && $count <= 4 ? 'produkty' : 'produktů'),
            'uk' => $tens === 1 && $hundreds !== 11 ? 'товар' : ($tens >= 2 && $tens <= 4 && ($hundreds < 12 || $hundreds > 14) ? 'товари' : 'товарів'),
            default => $count === 1 ? 'product' : 'products',
        };
    }

    /**
     * «nové, rozbalené i použité»: as `conditionNames()` in resources/js/homeWords.js.
     *
     * @param  array<string, mixed>  $text
     * @param  list<array{key: string}>  $conditions
     */
    private function conditionNames(array $text, array $conditions): string
    {
        return $this->listed(array_map(fn (array $condition): string => $text['conditions'][$condition['key']], $conditions), $text['and']);
    }

    /**
     * @param  array<string, mixed>  $text
     * @param  list<array{key: string}>  $conditions
     */
    private function conditionsLine(array $text, array $conditions): ?string
    {
        return $conditions === [] ? null : Str::ucfirst($this->conditionNames($text, $conditions)).'.';
    }

    /**
     * A product's page: its name as the visitor reads it, its first photo, and a description that
     * says what a preview under a link should: the price of the configuration shown first and the
     * characteristics its card shows, then the product's own description in the visitor's
     * language. The stored description is the bot's English source and is not shown.
     *
     * For a search engine the page also states the product's facts (decision of 2026-12-11, schema.org
     * `Product`): its name, photos, brand and codes, and what it is offered for - the ordinary
     * price, never a group's, with the availability and the condition of each configuration on
     * sale. A product without a price has no page (decision of 2026-12-19), so every page states an offer.
     *
     * @param  list<string>  $images  the addresses of the product's photos, the one shown first leading
     * @param  list<array<string, mixed>>  $facts  the card's characteristics, as ProductCardPayload::shown gives them
     * @param  string|null  $cover  the address of the gallery's first photo, exactly as the page's data carries it; null for an empty gallery
     * @return array<string, mixed>
     */
    public function product(Request $request, Product $product, array $images, ?float $price, string $currency, array $facts = [], ?string $cover = null): array
    {
        $image = $images[0] ?? null;
        $visitor = CatalogLocales::visitorLocale($request);
        $chain = CatalogLocales::contentChain($visitor);
        $translated = fn (mixed $translations): ?string => collect($chain)->map(fn (string $code): mixed => $translations[$code] ?? null)
            ->first(fn (mixed $value): bool => is_string($value) && trim($value) !== '');
        // The name and the description as the page shows them, with the numbers as the reader writes them (decision of
        // 2026-12-17). The stored description is the English source and is not shown: only a translation is.
        $shown = LocalNumbers::fields($product->translations, ['title' => $product->title, 'description' => $product->description]);
        $of = fn (mixed $translations, string $field): array => collect((array) $translations)->map(fn (mixed $texts): mixed => is_array($texts) ? ($texts[$field] ?? null) : null)->all();
        $text = fn (string $field): ?string => $field === 'description' && $translated($of($product->translations, $field)) === null
            ? null : $translated($of($shown, $field));
        // As attributeValue() and attributeUnit() in resources/js/i18n.js: a bare number gets its unit.
        $fact = fn (array $value): string => $translated($value['translations'] ?? []) ?? CategoryStandard::written((string) ($value['value'] ?? ''), $value['unit'] ?? null);
        $line = implode(' · ', array_filter([$price === null ? null : ShownPrice::written($price, $currency, $visitor), ...array_map($fact, $facts)], 'filled'));
        $own = $text('description');
        $name = $text('title') ?? $product->title;

        return [
            ...$this->head($request, $name,
                trim($line.($line !== '' && filled($own) ? '. ' : '').($own ?? '')) ?: null,
                SiteHttps::address('/products/'.$product->slug)),
            'type' => 'product',
            'image' => $image ? SiteHttps::address($image) : $this->head($request, '', '', '')['image'],
            'card' => $image ? 'summary_large_image' : 'summary',
            'price' => $price === null ? null : ShownPrice::whole($price),
            'currency' => $currency,
            // Loaded with the page itself (decision of 2026-12-24). Not the picture above: that one may be a photo the gallery
            // of this offer does not show, and a photo loaded for nothing only holds the page back.
            'preload' => $cover,
            'schema' => array_values(array_filter([
                $this->facts($product, $name, $own, $images, $visitor),
                $product->category ? $this->trail($request, $product->category, $name) : null,
            ])),
        ];
    }

    /**
     * A cart's page (decision of 2026-12-17): what a link sent in a chat shows under it - how many pieces, the sums, the
     * first names in the visitor's language, the first photo. A cart is somebody's and is never indexed. A reader
     * without the page's cookie, as a search engine or a messenger is, reads the shop's main language and ordinary
     * prices.
     *
     * @param  array<string, mixed>|null  $sheet  the cart as `Carts::sheet()` gives it; null for the empty page `/cart`
     * @return array<string, mixed>
     */
    public function cart(Request $request, ?array $sheet): array
    {
        $text = $this->texts($request);
        $address = $sheet['url'] ?? SiteHttps::address('/cart');
        if ($sheet === null || $sheet['lines'] === []) {
            return [...$this->head($request, $text['cart'], $text['cartEmpty'], $address), 'robots' => 'noindex'];
        }
        $visitor = CatalogLocales::visitorLocale($request);
        $chain = CatalogLocales::contentChain($visitor);
        $name = fn (array $line): string => collect($chain)->map(fn (string $code): mixed => $line['translations'][$code]['title'] ?? null)
            ->first(fn (mixed $value): bool => is_string($value) && trim($value) !== '') ?? (string) $line['title'];
        $counted = array_values(array_filter($sheet['lines'], fn (array $line): bool => $line['counted'] > 0)) ?: $sheet['lines'];
        $sums = implode(' + ', array_filter(array_map(fn (array $total): ?string => ShownPrice::written($total['sum'], $total['currency'], $visitor), $sheet['totals'])));
        $description = implode(' · ', array_filter([
            $sheet['pieces'] > 0 ? $sheet['pieces'].' '.$text['pieces'] : null,
            $sums,
            implode(', ', array_map($name, array_slice($counted, 0, 3))),
        ], 'filled'));
        $image = collect($sheet['lines'])->pluck('image')->first(fn (mixed $image): bool => filled($image));

        return [
            ...$this->head($request, $text['cart'], $description, $address),
            'image' => $image ? SiteHttps::address($image) : SiteHttps::address('/apple-touch-icon.png'),
            'card' => $image ? 'summary_large_image' : 'summary',
            'robots' => 'noindex',
        ];
    }

    /** @return array<string, mixed> */
    public function cartMissing(Request $request): array
    {
        $text = $this->texts($request);

        return [...$this->head($request, $text['cartMissing'], $text['cartMissingLead'], null), 'robots' => 'noindex'];
    }

    /**
     * The product as schema.org states one. What it is offered for is what a buyer is offered
     * (`ProductVariant::offeredAmong()`, decision of 2026-12-14): a single offer is an `Offer` and gives
     * the product its codes; several are an `AggregateOffer` from the lowest price to the highest,
     * each an offer of its own at its own address. An offer always has a price (decision of 2026-12-19).
     *
     * @param  list<string>  $images
     * @return array<string, mixed>
     */
    private function facts(Product $product, string $name, ?string $description, array $images, string $locale): array
    {
        $address = SiteHttps::address('/products/'.$product->slug);
        $priced = ProductVariant::offeredAmong($product->variants);
        $offer = fn (ProductVariant $variant, bool $alone): array => array_filter([
            '@type' => 'Offer',
            'url' => $alone ? $address : $address.'?variant='.$variant->id,
            'price' => ShownPrice::whole((float) $variant->price),
            'priceCurrency' => $variant->currency ?: 'CZK',
            'availability' => self::AVAILABILITY[$variant->stockOnSite()] ?? null,
            'itemCondition' => self::CONDITION[$variant->condition] ?? null,
            ...($alone ? [] : $this->codes($variant)),
        ], fn (mixed $value): bool => $value !== null);
        $offers = match (true) {
            $priced->isEmpty() => null,
            $priced->count() === 1 => $offer($priced->first(), true),
            // Prices in more than one currency have no lowest: the offers stand side by side.
            $priced->pluck('currency')->map(fn (mixed $code): string => $code ?: 'CZK')->unique()->count() > 1 => $priced->map(fn (ProductVariant $variant): array => $offer($variant, false))->all(),
            default => [
                '@type' => 'AggregateOffer',
                'lowPrice' => ShownPrice::whole($priced->min(fn (ProductVariant $variant): float => (float) $variant->price)),
                'highPrice' => ShownPrice::whole($priced->max(fn (ProductVariant $variant): float => (float) $variant->price)),
                'priceCurrency' => $priced->first()->currency ?: 'CZK',
                'offerCount' => $priced->count(),
                'offers' => $priced->map(fn (ProductVariant $variant): array => $offer($variant, false))->all(),
            ],
        };

        return array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $name,
            'url' => $address,
            'image' => array_map(fn (string $image): string => SiteHttps::address($image), array_slice($images, 0, self::PHOTOS)),
            'description' => filled($description) ? Str::limit(trim(preg_replace('/\s+/u', ' ', strip_tags($description))), 1000, '…') : null,
            'brand' => $product->brand ? ['@type' => 'Brand', 'name' => $product->brand->name] : null,
            'model' => $product->model,
            'category' => $product->category ? $this->categoryName($product->category, $locale) : null,
            ...($priced->count() === 1 ? $this->codes($priced->first()) : []),
            'offers' => $offers,
        ], fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }

    /** @return array<string, string> the codes a configuration is known by */
    private function codes(ProductVariant $variant): array
    {
        return array_filter(['sku' => $variant->sku, 'mpn' => $variant->mpn, 'gtin' => $variant->gtin], 'filled');
    }

    /**
     * The way to a page from the catalog, as a search result may show it in place of the address
     * (schema.org `BreadcrumbList`): the catalog, the category's parents, the category, and the
     * product when the page is one. A category the shop switched off is not a step of it.
     *
     * @return array<string, mixed>
     */
    private function trail(Request $request, Category $category, ?string $product = null): array
    {
        $locale = CatalogLocales::visitorLocale($request);
        $ways = new CategoryWays(CategoryWays::activeCategories(), collect());
        $known = $ways->find($category->slug);
        $steps = [[$this->texts($request)['catalog'], SiteHttps::address('/catalog')]];
        foreach ($known ? $ways->trail($known) : [] as $step) {
            $steps[] = [$this->categoryName($step, $locale), self::categoryAddress($step)];
        }
        if ($product !== null) {
            $steps[] = [$product, null];
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(fn (array $step, int $index): array => array_filter([
                '@type' => 'ListItem', 'position' => $index + 1, 'name' => $step[0], 'item' => $step[1],
            ]), $steps, array_keys($steps)),
        ];
    }

    /**
     * Whose site this is (schema.org `WebSite` and `OnlineStore`): the shop's name, its mark, and
     * the ways to reach it that the storefront itself shows. Nothing is stated that is not filled
     * in the shop's contacts.
     *
     * @return array<string, mixed>
     */
    private function shop(Request $request): array
    {
        $contacts = ShopContacts::get();
        $home = SiteHttps::address('/');
        [$site, $shop] = [$home.'/#site', $home.'/#shop'];

        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                ['@type' => 'WebSite', '@id' => $site, 'name' => self::SHOP, 'url' => $home,
                    'inLanguage' => CatalogLocales::visitorLocale($request), 'publisher' => ['@id' => $shop]],
                array_filter([
                    '@type' => 'OnlineStore', '@id' => $shop, 'name' => self::SHOP, 'url' => $home,
                    'logo' => SiteHttps::address('/apple-touch-icon.png'),
                    'legalName' => $contacts['legal_name'],
                    'vatID' => $contacts['vat_id'],
                    'telephone' => $contacts['phone'],
                    'email' => $contacts['email'],
                    'address' => $contacts['address'],
                    'sameAs' => $contacts['telegram'] ? ['https://t.me/'.$contacts['telegram']] : null,
                ]),
            ],
        ];
    }

    /** A category's page: the address its head names as its own, and the sitemap lists. */
    public static function categoryAddress(Category $category): string
    {
        return SiteHttps::address('/catalog').'?category='.rawurlencode((string) $category->slug);
    }

    /** @return array<string, mixed> */
    public function notFound(Request $request): array
    {
        $text = $this->texts($request);

        return [...$this->head($request, $text['notFound'], $text['notFoundLead'], null), 'robots' => 'noindex'];
    }

    /** @return array<string, mixed> */
    private function head(Request $request, string $heading, ?string $description, ?string $canonical): array
    {
        $locale = CatalogLocales::visitorLocale($request);

        return [
            'lang' => $locale,
            'og_locale' => ['cs' => 'cs_CZ', 'uk' => 'uk_UA', 'en' => 'en_US', 'ru' => 'ru_RU'][$locale] ?? null,
            'heading' => $heading,
            'title' => $heading === '' ? self::SHOP : "{$heading} — ".self::SHOP,
            'description' => $description === null ? null : Str::limit(trim(preg_replace('/\s+/u', ' ', strip_tags($description))), self::DESCRIPTION_LENGTH, '…'),
            'canonical' => $canonical,
            'type' => 'website',
            'image' => SiteHttps::address('/apple-touch-icon.png'),
            'card' => 'summary',
            'robots' => null,
            'schema' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function texts(Request $request): array
    {
        $locale = CatalogLocales::visitorLocale($request);

        return self::TEXTS[$locale] ?? self::TEXTS[CatalogLocales::storefrontLocales()[0] ?? 'en'] ?? self::TEXTS['en'];
    }

    /** As `categoryName()` in resources/js/i18n.js: the visitor's language, the shop's main one, English, the stored name. */
    private function categoryName(Category $category, string $locale): string
    {
        $names = $category->translations->pluck('name', 'locale');
        foreach (array_unique([$locale, CatalogLocales::storefrontLocales()[0] ?? 'cs', 'en']) as $code) {
            if (filled($names[$code] ?? null)) {
                return $names[$code];
            }
        }

        return $category->name;
    }
}
