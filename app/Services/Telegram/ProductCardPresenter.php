<?php

namespace App\Services\Telegram;

use App\Models\AppSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\AttributePresentation;
use App\Services\Catalog\CategoryStandard;
use App\Services\Products\CatalogPhotoSelection;
use App\Services\Products\ProductCondition;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProductCardPresenter
{
    /**
     * The card's line for a product on sale that the site does not show for want of a price (decision of 2026-12-19):
     * the real reason, and what makes it appear.
     */
    public const string NO_PRICE_LINE = '💰 Без цены: на сайте не показывается. Назовите цену — и товар появится на сайте.';

    /** The same when a price alone would not bring it to the site: there is nothing in stock either (decision of 2026-12-23). */
    public const string NO_PRICE_NOR_STOCK_LINE = '💰 Без цены и не в наличии: на сайте не показывается. Назовите цену — и товар появится на сайте, когда будет в наличии.';

    /**
     * The card's line for a product on sale whose configuration with a price is switched off: the price is there, so
     * the cure is switching that configuration on, not naming a price.
     */
    public const string VARIANT_OFF_LINE = '💰 Конфигурация с ценой выключена: на сайте не показывается. Включите её («Активен» в данных конфигурации) — и товар появится на сайте.';

    /** The same when that configuration has nothing in stock either. */
    public const string VARIANT_OFF_NOR_STOCK_LINE = '💰 Конфигурация с ценой выключена и не в наличии: на сайте не показывается. Включите её («Активен» в данных конфигурации) — и товар появится на сайте, когда она будет в наличии.';

    /** The card's line for a product on sale with nothing in stock (decision of 2026-12-23): it comes back by itself. */
    public const string SOLD_OUT_LINE = '📭 Нет в наличии: на сайте не показывается. Когда придут штуки, товар вернётся на сайт сам.';

    /**
     * The same for a product that has units, but not for sale: on a configuration switched off, without a price or marked
     * «Нет» by hand. More units would not bring it back, so none are promised to.
     */
    public const string UNITS_NOT_FOR_SALE_LINE = '📭 На сайте не показывается: штуки есть, но их конфигурация выключена, без цены или в ней указано «Нет в наличии». Исправьте это — и товар вернётся на сайт.';

    /** What a card published without units is, after «Товар #id». */
    public const string SAVED_SOLD_OUT = 'сохранён. Штук в наличии нет: на сайте он появится сам, когда они придут.';

    /** The same when units are there, but not for sale. */
    public const string SAVED_UNITS_NOT_FOR_SALE = 'сохранён. На сайте не показывается: штуки есть, но их конфигурация выключена, без цены или в ней указано «Нет в наличии».';

    /** What a card published without a price is, after «Товар #id»: saved, and shown once it has a price. */
    public const string SAVED_WITHOUT_PRICE = 'сохранён. Цены нет: на сайте он появится, когда будет цена.';

    /** The same when there is nothing in stock either: a price alone would not show it. */
    public const string SAVED_WITHOUT_PRICE_NOR_STOCK = 'сохранён. На сайте он появится, когда будут цена и наличие.';

    /** What a card published with its configuration that has a price switched off is, after «Товар #id». */
    public const string SAVED_VARIANT_OFF = 'сохранён. Конфигурация с ценой выключена: на сайте он появится, когда её включат.';

    /** The same when that configuration has nothing in stock either. */
    public const string SAVED_VARIANT_OFF_NOR_STOCK = 'сохранён. На сайте он появится, когда конфигурацию с ценой включат и она будет в наличии.';

    /**
     * What a configuration published without a price into a product the site shows is, after «Товар #id:»: the product's
     * page is there, this configuration is not offered on it until it has a price.
     */
    public const string VARIANT_SAVED_WITHOUT_PRICE = 'конфигурация сохранена. Цены у неё нет: на сайте она появится, когда будет цена.';

    /** The same when that configuration has nothing in stock either. */
    public const string VARIANT_SAVED_WITHOUT_PRICE_NOR_STOCK = 'конфигурация сохранена. На сайте она появится, когда будут цена и наличие.';

    /** The card's line for a configuration without a price in a product the site shows: the site does not offer it. */
    public const string VARIANT_NO_PRICE_LINE = '💰 У этой конфигурации цены нет: на сайте она не предлагается. Назовите цену — и она появится.';

    /** The same when that configuration has nothing in stock either. */
    public const string VARIANT_NO_PRICE_NOR_STOCK_LINE = '💰 У этой конфигурации нет ни цены, ни наличия: на сайте она не предлагается. Назовите цену — и она появится, когда будет в наличии.';

    /**
     * What the chat hears when a card is published, with the configuration it published. A card is often confirmed
     * before its price is known: then it is saved, and the site shows it once it has a price (decision of 2026-12-19).
     * The site is named only for what it shows.
     */
    public static function published(Product $product, ?ProductVariant $variant = null): string
    {
        return self::savedNotShown($product, $product->notShownReason(), $variant)
            ?? "✅ Товар #{$product->id} добавлен в каталог и активен.";
    }

    /**
     * The first line for a card published on sale that the site does not show, by the reason: saved, and when it
     * appears; and for a configuration published without a price into a product the site shows - saved, and offered
     * once it has a price. Null for a card the site shows with this configuration, and for any other reason - one the
     * publication itself does not put on sale.
     */
    public static function savedNotShown(Product $product, ?string $reason, ?ProductVariant $variant = null): ?string
    {
        return match (true) {
            $reason === Product::NO_PRICE => "✅ Товар #{$product->id} ".($product->cureShowsIt($reason) ? self::SAVED_WITHOUT_PRICE : self::SAVED_WITHOUT_PRICE_NOR_STOCK),
            $reason === Product::PRICED_VARIANT_INACTIVE => "✅ Товар #{$product->id} ".($product->cureShowsIt($reason) ? self::SAVED_VARIANT_OFF : self::SAVED_VARIANT_OFF_NOR_STOCK),
            $reason === Product::SOLD_OUT && ! $product->hasUnits() => "✅ Товар #{$product->id} ".self::SAVED_SOLD_OUT,
            $reason === Product::SOLD_OUT => "✅ Товар #{$product->id} ".self::SAVED_UNITS_NOT_FOR_SALE,
            $reason === null && $variant !== null && ! $variant->isPriced() => "✅ Товар #{$product->id}: "
                .($variant->hasStockToOffer() ? self::VARIANT_SAVED_WITHOUT_PRICE : self::VARIANT_SAVED_WITHOUT_PRICE_NOR_STOCK),
            default => null,
        };
    }

    /** The card's line for a product the site does not show, by the reason `Product::notShownReason()` gave; none for one it shows. */
    public static function notShownLine(Product $product, ?string $reason): ?string
    {
        return match ($reason) {
            null => null,
            Product::NO_PRICE => $product->cureShowsIt($reason) ? self::NO_PRICE_LINE : self::NO_PRICE_NOR_STOCK_LINE,
            Product::PRICED_VARIANT_INACTIVE => $product->cureShowsIt($reason) ? self::VARIANT_OFF_LINE : self::VARIANT_OFF_NOR_STOCK_LINE,
            Product::SOLD_OUT => $product->hasUnits() ? self::UNITS_NOT_FOR_SALE_LINE : self::SOLD_OUT_LINE,
            Product::NOT_PUBLISHED => '📝 Не опубликован: на сайте не показывается',
            default => '💤 Снят с продажи: на сайте не показывается',
        };
    }

    /**
     * What the chat hears when a change of the stock took products off the site or brought them back (decision of
     * 2026-12-23), or brought units to a product off sale, with the words that put it back (decision of 2026-12-30); null
     * when it did none of it. One product is not named: the message is about it.
     *
     * @param  array{left: array<int, string>, back: array<int, string>, asleep: array<int, string>}  $now  titles by product, as `SiteChange::now()` gives them
     */
    public static function siteLine(array $now, bool $aboutOne): ?string
    {
        ['left' => $left, 'back' => $back, 'asleep' => $asleep] = $now;
        $named = fn (array $titles): string => implode(', ', array_slice($titles, 0, 3)).(count($titles) > 3 ? ' и ещё '.(count($titles) - 3) : '');

        return implode(' ', array_filter([
            $left === [] ? null : ($aboutOne ? 'Товар ушёл с сайта: нет в наличии.' : 'Ушли с сайта, нет в наличии: '.$named($left).'.'),
            $back === [] ? null : ($aboutOne ? 'Товар снова на сайте.' : 'Снова на сайте: '.$named($back).'.'),
            $asleep === [] ? null : ($aboutOne ? 'Товар снят с продажи: на сайте его нет.' : 'Сняты с продажи, на сайте их нет: '.$named($asleep).'.')
                .(count($asleep) === 1 ? ' Вернуть: «верни в продажу '.array_key_first($asleep).'».' : ''),
        ])) ?: null;
    }

    /**
     * @param  array<int, int>  $productIds
     */
    public function sendMany(TelegramClient $telegram, string $chatId, array $productIds, bool $withManagementLinks = false, ?string $telegramUserId = null): void
    {
        $productIds = array_slice($productIds, 0, 10);
        $products = Product::query()
            ->with(['brand:id,name', 'defaultVariant'])
            ->whereIn('id', $productIds)
            ->get()
            ->sortBy(fn (Product $product): int => (int) array_search($product->id, $productIds, true));

        foreach ($products as $product) {
            try {
                $this->send($telegram, $chatId, $product,
                    replyMarkup: $withManagementLinks ? app(CatalogTelegramNavigation::class)->product($product) : null,
                    telegramUserId: $telegramUserId);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * @param  array<int, array<int, array<string, string>>>|null  $replyMarkup
     */
    public function send(
        TelegramClient $telegram,
        string $chatId,
        Product $product,
        ?string $prefixLine = null,
        ?array $replyMarkup = null,
        ?string $condition = null,
        ?int $variantId = null,
        ?string $telegramUserId = null,
    ): void {
        $caption = $this->caption($product, $prefixLine, $condition, $variantId);
        $variantId = $product->variants()->available()
            ->when($condition !== null, fn ($query) => $query->where('condition', $condition))
            ->when($variantId !== null, fn ($query) => $query->whereKey($variantId))
            ->orderByDesc('is_default')->orderBy('id')->value('id');
        $hasVariantImages = $variantId !== null && $product->media()->where('product_variant_id', $variantId)
            ->where('type', 'image')->whereIn('verification_status', ['verified', 'source_verified', 'manual'])->exists();
        $shown = $product->media()
            ->when($hasVariantImages, fn ($query) => $query->where('product_variant_id', $variantId), fn ($query) => $query->whereNull('product_variant_id'))
            ->where('type', 'image')
            ->whereIn('verification_status', ['verified', 'source_verified', 'manual'])
            ->orderByDesc('is_primary')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->filter(fn ($item): bool => filled($item->disk) && filled($item->path))
            ->filter(fn ($item): bool => is_file(Storage::disk($item->disk)->path($item->path)) && is_readable(Storage::disk($item->disk)->path($item->path)))
            ->take(10)
            ->values();
        $paths = $shown->map(fn ($item): string => Storage::disk($item->disk)->path($item->path))->all();

        if ($paths !== []) {
            $telegram->sendMediaGroupFiles($chatId, $paths, $caption);
            if ($variantId !== null) {
                app(CatalogPhotoSelection::class)->remember($chatId, $product,
                    $product->variants()->findOrFail($variantId), $shown, $telegramUserId);
            }

            if ($replyMarkup !== null) {
                $telegram->sendMessage($chatId, '📋 Выберите действие:', $replyMarkup);
            }
        } else {
            $telegram->sendMessage($chatId, $caption, $replyMarkup);
        }
    }

    public function caption(Product $product, ?string $prefixLine = null, ?string $condition = null, ?int $variantId = null): string
    {
        $product->loadMissing([
            'brand', 'attributes.definition.group', 'sources',
        ]);
        $variant = $product->variants()->available()->with('attributes.definition.group')
            ->when($condition !== null, fn ($query) => $query->where('condition', $condition))
            ->when($variantId !== null, fn ($query) => $query->whereKey($variantId))
            ->orderByDesc('is_default')->orderBy('id')->first();
        $identity = collect([$product->brand?->name, $product->model])->filter()->unique()->implode(' · ');
        $price = $variant?->isPriced()
            ? trim(number_format((float) $variant->price, 0, '.', ' ').' '.(string) ($variant->currency ?? ''))
            : null;
        // As the site says it: «в наличии» with no unit behind it is not said (decision of 2026-12-23).
        $stock = match ($variant?->stockOnSite()) {
            'in_stock' => 'В наличии',
            'out_of_stock' => 'Нет в наличии',
            'preorder' => 'Предзаказ',
            default => null,
        };
        $publicUrl = rtrim((string) AppSetting::valueFor(
            AppSetting::TELEGRAM_PROXY_URL,
            (string) config('services.telegram.proxy_url'),
        ), '/');
        // A product the site does not show - taken off sale, without a price or without units - has no public page: the link would
        // open «не найдено».
        $reason = $product->notShownReason();
        $link = $publicUrl !== '' && $reason === null ? "{$publicUrl}/products/{$product->slug}" : null;

        $header = implode("\n", array_filter([
            $prefixLine,
            "#{$product->id} · {$product->title}",
            $identity !== '' && $identity !== $product->title ? $identity : null,
            $variant ? '📦 '.(ProductCondition::options()[$variant->condition] ?? $variant->condition) : null,
            implode(' · ', array_filter([$price, $stock])) ?: null,
            // The site shows the product, and the configuration this card shows has no price: the site does not offer it.
            $reason === null && $variant !== null && ! $variant->isPriced()
                ? ($variant->hasStockToOffer() ? self::VARIANT_NO_PRICE_LINE : self::VARIANT_NO_PRICE_NOR_STOCK_LINE)
                : self::notShownLine($product, $reason),
        ]));

        $attributes = collect($product->attributes)->whereNull('product_variant_id')
            ->merge($variant?->attributes ?? [])
            ->keyBy('attribute_definition_id')
            ->filter(fn ($attribute): bool => $attribute->definition !== null && filled($attribute->value));
        $specs = implode("\n", AttributePresentation::lines(collect(AttributePresentation::values($attributes)),
            function (array $attribute): string {
                $emoji = SpecificationEmoji::for($attribute['key'] ?? $attribute['label']);
                // Only a bare number gets its unit: «16 GB DDR5 (2 x 8 GB)» and «1 TB» of a characteristic in GB say theirs.
                $value = CategoryStandard::written((string) $attribute['value'], $attribute['unit']);

                return "{$emoji} {$attribute['label']}: {$value}";
            }));
        $sources = $product->sources->pluck('url')->filter()->take(3)
            ->map(fn (string $url): string => "• {$url}")->implode("\n");
        // Telegram caps photo/album captions at 1024 chars (vs 4096 for plain
        // text messages), so specs/sources are clipped to whatever fits after
        // the header and link.
        $body = implode("\n\n", array_filter([
            $specs !== '' ? "Характеристики:\n{$specs}" : null,
            $sources !== '' ? "Источники:\n{$sources}" : null,
        ]));
        $available = max(0, 1024 - mb_strlen($header."\n\n".($link ?? '')) - 8);

        return mb_substr(implode("\n\n", array_filter([
            $header,
            mb_substr($body, 0, $available),
            $link,
        ])), 0, 1024);
    }
}
