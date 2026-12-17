<?php

namespace App\Services\Catalog;

use App\Models\Category;
use App\Models\Product;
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
            'lead' => 'Repasované i nové notebooky a komponenty za ceny, které stojí za vidění. Stačí nahlédnout do katalogu.',
            'catalog' => 'Katalog techniky',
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

        return $this->head($request, $text['home'], $text['lead'], url('/'));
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
            ...$this->head($request, $name, $text['lead'], $category ? url('/catalog').'?category='.rawurlencode($category->slug) : url('/catalog')),
            'robots' => $narrowed ? 'noindex, follow' : null,
        ];
    }

    /**
     * A product's page: its name as the visitor reads it, its first photo, and a description that
     * says what a preview under a link should: the price of the configuration shown first and the
     * characteristics its card shows, then the product's own description in the visitor's
     * language. The stored description is the bot's English source and is not shown.
     *
     * @param  list<array<string, mixed>>  $facts  the card's characteristics, as ProductCardPayload::shown gives them
     * @return array<string, mixed>
     */
    public function product(Request $request, Product $product, ?string $image, ?float $price, string $currency, array $facts = []): array
    {
        $visitor = CatalogLocales::visitorLocale($request);
        $chain = CatalogLocales::contentChain($visitor);
        $translated = fn (mixed $translations): ?string => collect($chain)->map(fn (string $code): mixed => $translations[$code] ?? null)
            ->first(fn (mixed $value): bool => is_string($value) && trim($value) !== '');
        $text = fn (string $field): ?string => $translated(collect((array) ($product->translations ?? []))->map(fn (mixed $texts): mixed => is_array($texts) ? ($texts[$field] ?? null) : null)->all());
        // As attributeValue() and attributeUnit() in resources/js/i18n.js: a bare number gets its unit.
        $fact = fn (array $value): string => $translated($value['translations'] ?? []) ?? trim((string) ($value['value'] ?? '')
            .(preg_match('/^[\d\s.,]+$/', (string) ($value['value'] ?? '')) && filled($value['unit'] ?? null) ? ' '.$value['unit'] : ''));
        $line = implode(' · ', array_filter([$this->price($price, $currency, $visitor), ...array_map($fact, $facts)], 'filled'));
        $own = $text('description');

        return [
            ...$this->head($request, $text('title') ?? $product->title,
                trim($line.($line !== '' && filled($own) ? '. ' : '').($own ?? '')) ?: $this->texts($request)['lead'],
                url('/products/'.$product->slug)),
            'type' => 'product',
            'image' => $image ? url($image) : $this->head($request, '', '', '')['image'],
            'card' => $image ? 'summary_large_image' : 'summary',
            'price' => $price,
            'currency' => $currency,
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
