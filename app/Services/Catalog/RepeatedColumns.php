<?php

namespace App\Services\Catalog;

use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductVariant;

/**
 * Characteristics that repeat a column the shop keeps itself: the brand of a product, the condition and the colour of a
 * configuration (decision of 2026-12-02 for the filters, of 2026-12-19 for the cards). Research brought them as facts
 * of a page, and a used module's card said «Condition: New» beside its offer «Б/у». The column is the shop's word: a
 * characteristic that says otherwise never reaches a card, whoever writes it. A colour or a brand written as a
 * characteristic stays allowed while the column is empty or says the same; the condition is never a characteristic,
 * because it belongs to each offer and a product has several.
 */
final class RepeatedColumns
{
    /** The characteristics and the columns they repeat. The storefront's filters leave them out too (CatalogFacetBuilder). */
    public const array KEYS = ['brand', 'condition', 'color'];

    /** The characteristic that is never one: the condition of each offer is a column of the configuration. */
    public const string CONDITION = 'condition';

    /**
     * Why a value of the characteristic must not stand on that product or configuration, in words; null when it may.
     * A product's own value is held against every configuration of the product, a configuration's against its own.
     */
    public static function refusal(?string $key, string $value, ?int $productId, ?int $variantId): ?string
    {
        if (! in_array($key, self::KEYS, true)) {
            return null;
        }
        $colours = $key !== 'color' ? [] : ProductVariant::query()->when($variantId !== null, fn ($query) => $query->whereKey($variantId),
            fn ($query) => $query->where('product_id', $productId))->pluck('color')->all();
        $productId ??= $variantId === null ? null : ProductVariant::query()->whereKey($variantId)->value('product_id');
        $brandId = $key !== 'brand' || $productId === null ? null : Product::query()->whereKey($productId)->value('brand_id');

        return self::against($key, $value, $colours, $brandId === null ? null : Brand::query()->find($brandId));
    }

    /**
     * The same answer against the columns as a form holds them before they are saved: the colours of the configurations
     * the value belongs to and the product's brand.
     *
     * @param  list<mixed>  $colours
     */
    public static function against(?string $key, string $value, array $colours, ?Brand $brand): ?string
    {
        $value = trim($value);

        return match ($key) {
            self::CONDITION => __('Состояние — поле предложения («Новый», «Б/у»…), а не характеристика: у товара их может быть несколько.'),
            'color' => ($other = collect($colours)->map(fn (mixed $colour): string => trim((string) $colour))
                ->first(fn (string $colour): bool => $colour !== '' && AttributeValueKeeper::tight($colour) !== AttributeValueKeeper::tight($value))) === null ? null
                : __('Цвет «:value» спорит с цветом конфигурации «:column»: цвет хранит сама конфигурация.', ['value' => $value, 'column' => $other]),
            'brand' => $brand === null || $brand->spells($value) ? null
                : __('Бренд «:value» спорит с брендом товара «:column»: бренд хранит сам товар.', ['value' => $value, 'column' => $brand->name]),
            default => null,
        };
    }
}
