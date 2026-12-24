<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductMedia;
use App\Models\ProductVariant;
use App\Services\Photos\SmallPhotos;
use Illuminate\Support\Facades\Storage;

/**
 * The shape one product takes on its way to a Vue card. It lived inside
 * CatalogController until the home page needed the same cards: two copies of
 * this would drift the moment one of them gained a field, and the front end
 * would then have to guess which page it was rendering on.
 */
class ProductCardPayload
{
    /** As many characteristics as a card shows. */
    public const int SHOWN = 4;

    public function __construct(private readonly SmallPhotos $small) {}

    /**
     * What a product is loaded with for a card that shows its cheapest offer.
     *
     * @return array<int|string, mixed>
     */
    public static function relations(): array
    {
        return [
            'category:id,name,slug',
            'category.translations:id,category_id,locale,name',
            'brand:id,name,slug,aliases,country',
            'attributes' => fn ($query) => $query->whereNull('product_variant_id')->with('definition.group'),
            'variants' => fn ($query) => $query->offered()->with('attributes.definition.group')->cheapestFirst(),
            'media' => fn ($query) => OfferPhotos::shown($query)->select(['id', 'product_id', 'product_variant_id', 'disk', 'path', 'url']),
        ];
    }

    /**
     * The card of a product, showing the configuration given or, without one, the first the storefront offers. The
     * configurations loaded with the product are the ones the card speaks for - in the catalog those matching its
     * filters: the card says «from» when they have more than one price (decision of 2026-12-14), decided on ordinary
     * prices as filters and sorting are.
     *
     * @return array<string, mixed>
     */
    public function for(Product $product, ?ProductVariant $selectedVariant = null): array
    {
        $offers = ProductVariant::offeredAmong($product->variants);
        $variant = $selectedVariant ?? $offers->first();
        $attributes = $product->relationLoaded('attributes')
            ? $product->attributes->whereNull('product_variant_id') : collect();
        $attributes = $attributes->concat($variant?->attributes ?? [])->keyBy('attribute_definition_id');
        $pricing = app(CustomerPricing::class)->for($variant);
        $photo = $this->photo($product, $variant);

        return [
            'id' => $product->id,
            'slug' => $product->slug,
            'variant_id' => $variant?->id,
            'url' => '/products/'.$product->slug.($variant ? '?variant='.$variant->id : ''),
            'title' => $product->title,
            // A card shows its name only; the description stays on the product's own page. Its numbers are written as each
            // reader writes them (decision of 2026-12-17).
            'translations' => LocalNumbers::fields(array_filter(array_map(fn (mixed $text): array => array_intersect_key((array) $text, ['title' => true]),
                array_replace_recursive($product->translations ?? [], $variant?->translations ?? []))), ['title' => $product->title]),
            'condition' => $variant?->condition ?? 'new',
            'brand' => $product->brand?->name,
            'model' => $product->model,
            'type' => $product->product_type,
            'category' => $product->category ? [
                'name' => $product->category->name,
                'slug' => $product->category->slug,
                'translations' => $product->category->translations->pluck('name', 'locale')->all(),
            ] : null,
            'price' => $pricing['price'],
            // A customer of a group sees the group's price, with the ordinary one crossed out when it is higher.
            'compare_at_price' => $pricing['regular_price'] !== null && $pricing['regular_price'] > $pricing['price']
                ? $pricing['regular_price'] : ($variant?->compare_at_price !== null ? (float) $variant->compare_at_price : null),
            'own_price' => $pricing['regular_price'] !== null,
            'price_from' => $offers->pluck('price')->map(fn (mixed $price): string => (string) $price)->unique()->count() > 1,
            // How many offers the card stands for (decision of 2026-12-17): one is put into the cart from the card, more
            // are chosen on the product's page.
            'offers' => $offers->count(),
            'currency' => $variant?->currency ?: 'CZK',
            'stock_status' => $variant?->stockOnSite() ?? ProductVariant::UNKNOWN,
            'image' => $this->address($photo),
            // The same photo in the widths there are, the original last; empty when there is only the original.
            'image_set' => $photo ? $this->small->set($photo->disk, $photo->path) : [],
            'attributes' => self::shown(SaidOnce::characteristics(AttributePresentation::values($attributes), $product, $variant),
                $keys = array_values((array) ($product->card_attribute_keys ?? []))),
            'card_keys' => $keys,
        ];
    }

    /**
     * The characteristics a card shows (decision of 2026-12-05): the ones chosen for it, in
     * their order, then the others in the order of the product's page, four in all; the brand and
     * the codes the page says elsewhere are not among them (SaidOnce). A card used
     * to carry every characteristic with its translations - eight kilobytes a card, a third of a
     * megabyte for a portion - to show four. The order is the one `cardAttributes()` in
     * resources/js/attributeGroups.js gives, which still orders what arrives.
     *
     * @param  list<array<string, mixed>>  $values  as SaidOnce::characteristics gives them
     * @param  list<string>  $keys  the characteristics chosen for the card
     * @return list<array<string, mixed>>
     */
    public static function shown(array $values, array $keys): array
    {
        $blocks = [];
        $loose = [];
        foreach ($values as $value) {
            $group = $value['group'] ?? null;
            if (($group['id'] ?? null) === null || trim((string) ($group['name'] ?? '')) === '') {
                $loose[] = $value;

                continue;
            }
            $blocks[(string) $group['id']]['group'] ??= $group;
            $blocks[(string) $group['id']]['values'][] = $value;
        }
        $blocks = array_values($blocks);
        usort($blocks, fn (array $a, array $b): int => ((int) ($a['group']['sort_order'] ?? 0) <=> (int) ($b['group']['sort_order'] ?? 0))
            ?: strcmp(mb_strtolower((string) $a['group']['name']), mb_strtolower((string) $b['group']['name']))
            ?: ((int) $a['group']['id'] <=> (int) $b['group']['id']));
        $ordered = [];
        foreach ($blocks as $block) {
            usort($block['values'], fn (array $a, array $b): int => ((int) ($a['sort_order'] ?? 0) <=> (int) ($b['sort_order'] ?? 0))
                ?: strcmp((string) $a['key'], (string) $b['key']));
            array_push($ordered, ...$block['values']);
        }
        array_push($ordered, ...$loose);
        $position = array_flip($keys);
        $chosen = array_values(array_filter($ordered, fn (array $value): bool => isset($position[$value['key']])));
        usort($chosen, fn (array $a, array $b): int => $position[$a['key']] <=> $position[$b['key']]);
        $others = array_filter($ordered, fn (array $value): bool => ! isset($position[$value['key']]));

        return array_slice([...$chosen, ...$others], 0, self::SHOWN);
    }

    /**
     * The words a cart's line and the cart's search name an offer by, beside the product's title: its own name unless it
     * is the default one (stored in Russian, named in the visitor's language by the page), its colour, and their
     * translations, with the numbers as each reader writes them (decision of 2026-12-17).
     *
     * @return array{name: ?string, is_base_configuration: bool, color: ?string, translations: array<string, array<string, string>>}
     */
    public static function offerWords(ProductVariant $variant): array
    {
        return [
            'name' => $variant->name,
            'is_base_configuration' => $variant->name === ProductVariant::DEFAULT_NAME,
            'color' => $variant->color,
            'translations' => LocalNumbers::fields(array_filter(array_map(fn (mixed $text): array => array_filter(array_intersect_key((array) $text, ['name' => true, 'color' => true]),
                fn (mixed $value): bool => is_string($value) && trim($value) !== ''), (array) ($variant->translations ?? []))),
                ['name' => $variant->name, 'color' => $variant->color]),
        ];
    }

    /** The first photo the offer shows (OfferPhotos); the caller loads `media` through `OfferPhotos::shown()`. */
    public function imageUrl(Product $product, ?ProductVariant $variant): ?string
    {
        return $this->address($this->photo($product, $variant));
    }

    private function photo(Product $product, ?ProductVariant $variant): ?ProductMedia
    {
        $photos = $product->relationLoaded('media') ? $product->media : OfferPhotos::shown($product->media())->get();

        return OfferPhotos::of($photos, OfferPhotos::source($photos, $variant))->first();
    }

    private function address(?ProductMedia $media): ?string
    {
        if (! $media?->path || ! $media?->disk) {
            return $media?->url;
        }

        return $media->disk === 'public'
            ? '/storage/'.str_replace('\\', '/', $media->path)
            : Storage::disk($media->disk)->url($media->path);
    }
}
