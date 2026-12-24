<?php

namespace App\Services\Catalog;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Products\CatalogLocales;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use NumberFormatter;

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

    /**
     * The head's words in the interface languages: the same as in resources/js/i18n.js
     * (`home.title`, `home.lead`, `catalog`, `notFound.title`, `cart.title`, `cart.pieces`, `cart.empty`,
     * `cart.missing`); StorefrontHeadTest keeps them equal.
     */
    public const TEXTS = [
        'en' => [
            'home' => 'Restored and new laptops and parts',
            'lead' => 'Restored and new laptops and parts at prices worth seeing. Just take a look at the catalog.',
            'catalog' => 'Electronics catalog',
            'notFound' => 'Page not found',
            'cart' => 'Cart',
            'pieces' => 'pcs',
            'cartEmpty' => 'The cart is empty',
            'cartMissing' => 'This cart no longer exists',
        ],
        'cs' => [
            'home' => 'Repasované i nové notebooky a komponenty',
            'lead' => 'Repasované i nové notebooky a komponenty za ceny, které se vyplatí porovnat. Stačí nahlédnout do katalogu.',
            'catalog' => 'Katalog elektroniky',
            'notFound' => 'Stránka nenalezena',
            'cart' => 'Košík',
            'pieces' => 'ks',
            'cartEmpty' => 'Košík je prázdný',
            'cartMissing' => 'Tento košík už neexistuje',
        ],
        'uk' => [
            'home' => 'Відновлені та нові ноутбуки й комплектуючі',
            'lead' => 'Відновлені та нові ноутбуки й комплектуючі за цінами, які варто побачити. Просто загляньте в каталог.',
            'catalog' => 'Каталог техніки',
            'notFound' => 'Сторінку не знайдено',
            'cart' => 'Кошик',
            'pieces' => 'шт.',
            'cartEmpty' => 'Кошик порожній',
            'cartMissing' => 'Цього кошика вже немає',
        ],
    ];

    /** @return array<string, mixed> */
    public function home(Request $request): array
    {
        $text = $this->texts($request);

        return [...$this->head($request, $text['home'], $text['lead'], url('/')), 'schema' => [$this->shop($request)]];
    }

    /**
     * A category is a page of its own; a search, a filter or another order is a view of it, and
     * names the category's page as its own address and asks not to be indexed.
     *
     * @return array<string, mixed>
     */
    public function catalog(Request $request, ?Category $category, bool $narrowed): array
    {
        $text = $this->texts($request);
        $name = $category ? $this->categoryName($category, CatalogLocales::visitorLocale($request)) : $text['catalog'];

        return [
            ...$this->head($request, $name, $text['lead'], $category ? self::categoryAddress($category) : url('/catalog')),
            'robots' => $narrowed ? 'noindex, follow' : null,
            'schema' => $category ? [$this->trail($request, $category)] : [],
        ];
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
        $line = implode(' · ', array_filter([$this->price($price, $currency, $visitor), ...array_map($fact, $facts)], 'filled'));
        $own = $text('description');
        $name = $text('title') ?? $product->title;

        return [
            ...$this->head($request, $name,
                trim($line.($line !== '' && filled($own) ? '. ' : '').($own ?? '')) ?: $this->texts($request)['lead'],
                url('/products/'.$product->slug)),
            'type' => 'product',
            'image' => $image ? url($image) : $this->head($request, '', '', '')['image'],
            'card' => $image ? 'summary_large_image' : 'summary',
            'price' => $price,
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
        $address = $sheet['url'] ?? url('/cart');
        if ($sheet === null || $sheet['lines'] === []) {
            return [...$this->head($request, $text['cart'], $text['cartEmpty'], $address), 'robots' => 'noindex'];
        }
        $visitor = CatalogLocales::visitorLocale($request);
        $chain = CatalogLocales::contentChain($visitor);
        $name = fn (array $line): string => collect($chain)->map(fn (string $code): mixed => $line['translations'][$code]['title'] ?? null)
            ->first(fn (mixed $value): bool => is_string($value) && trim($value) !== '') ?? (string) $line['title'];
        $counted = array_values(array_filter($sheet['lines'], fn (array $line): bool => $line['counted'] > 0)) ?: $sheet['lines'];
        $sums = implode(' + ', array_filter(array_map(fn (array $total): ?string => $this->price($total['sum'], $total['currency'], $visitor), $sheet['totals'])));
        $description = implode(' · ', array_filter([
            $sheet['pieces'] > 0 ? $sheet['pieces'].' '.$text['pieces'] : null,
            $sums,
            implode(', ', array_map($name, array_slice($counted, 0, 3))),
        ], 'filled'));
        $image = collect($sheet['lines'])->pluck('image')->first(fn (mixed $image): bool => filled($image));

        return [
            ...$this->head($request, $text['cart'], $description, $address),
            'image' => $image ? url($image) : url('/apple-touch-icon.png'),
            'card' => $image ? 'summary_large_image' : 'summary',
            'robots' => 'noindex',
        ];
    }

    /** @return array<string, mixed> */
    public function cartMissing(Request $request): array
    {
        $text = $this->texts($request);

        return [...$this->head($request, $text['cartMissing'], $text['lead'], null), 'robots' => 'noindex'];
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
        $address = url('/products/'.$product->slug);
        $priced = ProductVariant::offeredAmong($product->variants);
        $offer = fn (ProductVariant $variant, bool $alone): array => array_filter([
            '@type' => 'Offer',
            'url' => $alone ? $address : $address.'?variant='.$variant->id,
            'price' => self::amount($variant->price),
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
                'lowPrice' => self::amount($priced->min(fn (ProductVariant $variant): float => (float) $variant->price)),
                'highPrice' => self::amount($priced->max(fn (ProductVariant $variant): float => (float) $variant->price)),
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
            'image' => array_map(fn (string $image): string => url($image), array_slice($images, 0, self::PHOTOS)),
            'description' => filled($description) ? Str::limit(trim(preg_replace('/\s+/u', ' ', strip_tags($description))), 1000, '…') : null,
            'brand' => $product->brand ? ['@type' => 'Brand', 'name' => $product->brand->name] : null,
            'model' => $product->model,
            'category' => $product->category ? $this->categoryName($product->category, $locale) : null,
            ...($priced->count() === 1 ? $this->codes($priced->first()) : []),
            'offers' => $offers,
        ], fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }

    /** A price as a number: whole units without a fraction, as the storefront writes them. */
    private static function amount(mixed $price): int|float
    {
        $amount = round((float) $price, 2);

        return $amount === floor($amount) ? (int) $amount : $amount;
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
        $steps = [[$this->texts($request)['catalog'], url('/catalog')]];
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
        $home = url('/');
        [$site, $shop] = [$home.'/#site', $home.'/#shop'];

        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                ['@type' => 'WebSite', '@id' => $site, 'name' => self::SHOP, 'url' => $home,
                    'inLanguage' => CatalogLocales::visitorLocale($request), 'publisher' => ['@id' => $shop]],
                array_filter([
                    '@type' => 'OnlineStore', '@id' => $shop, 'name' => self::SHOP, 'url' => $home,
                    'logo' => url('/apple-touch-icon.png'),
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
        return url('/catalog').'?category='.rawurlencode((string) $category->slug);
    }

    /** @return array<string, mixed> */
    public function notFound(Request $request): array
    {
        $text = $this->texts($request);

        return [...$this->head($request, $text['notFound'], $text['lead'], null), 'robots' => 'noindex'];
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
            'image' => url('/apple-touch-icon.png'),
            'card' => 'summary',
            'robots' => null,
            'schema' => [],
        ];
    }

    /** As the storefront writes a price (resources/js/price.js): whole units in the visitor's language. */
    private function price(?float $price, string $currency, string $locale): ?string
    {
        if ($price === null) {
            return null;
        }
        $tag = ['cs' => 'cs_CZ', 'uk' => 'uk_UA', 'en' => 'en_US', 'ru' => 'ru_RU'][$locale] ?? 'cs_CZ';
        if (class_exists(NumberFormatter::class)) {
            $format = new NumberFormatter($tag, NumberFormatter::CURRENCY);
            $format->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 0);
            $written = $format->formatCurrency($price, $currency);
            if ($written !== false) {
                return $written;
            }
        }

        return number_format($price, 0, ',', ' ').' '.$currency;
    }

    /** @return array<string, string> */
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
