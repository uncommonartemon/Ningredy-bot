<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductMedia;
use App\Models\ProductVariant;
use App\Services\Catalog\AttributePresentation;
use App\Services\Catalog\BuyerNotes;
use App\Services\Catalog\CategoryStandard;
use App\Services\Catalog\CustomerPricing;
use App\Services\Catalog\LocalNumbers;
use App\Services\Catalog\OfferPhotos;
use App\Services\Catalog\ProductCardPayload;
use App\Services\Catalog\SaidOnce;
use App\Services\Catalog\StorefrontHead;
use App\Services\Photos\SmallPhotos;
use App\Services\Products\PhotoSourceNotice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    /** How many other products of the kind the page offers under its own. */
    private const int MORE = 4;

    public function __invoke(Product $product, Request $request, StorefrontHead $head): Response
    {
        // A product the storefront does not show - taken off sale, without a price, or without units - has no page
        // (decisions of 2026-12-19 and 2026-12-23): an old link to it gets the shop's own «not found» page.
        abort_unless($product->isShownOnSite(), 404);

        $product->load([
            'brand:id,name,slug,aliases,country,country_translations,website_url',
            'category:id,name,slug',
            'category.translations:id,category_id,locale,name',
            'attributes' => fn ($query) => $query->whereNull('product_variant_id'),
            'attributes.definition:id,key,label,default_unit,sort_order,translations,attribute_group_id',
            'attributes.definition.group',
            'media' => fn ($query) => OfferPhotos::shown($query),
            'sources:id,product_id,title,url,domain,source_type,retrieved_at',
            // The offers, the cheapest first (decision of 2026-12-14); the page selects the requested one, else the main one.
            'variants' => fn ($query) => $query->offered()->with([
                'attributes.definition:id,key,label,default_unit,sort_order,translations,attribute_group_id',
                'attributes.definition.group',
            ])->cheapestFirst(),
        ]);
        // Whose photos each offer shows is decided here once (OfferPhotos); the page filters `media` by it.
        $photosOf = fn (?ProductVariant $variant): ?int => OfferPhotos::source($product->media, $variant);
        $requested = $product->variants->firstWhere('id', $request->integer('variant'));
        $shared = $this->attributes($product->attributes);
        $own = $product->variants->mapWithKeys(fn (ProductVariant $variant): array => [$variant->id => $this->attributes($variant->attributes)])->all();
        // The characteristics the page has for an offer: the product's, and in place of any of them the offer's own.
        $having = fn (?ProductVariant $variant): array => array_values([...array_column($shared, null, 'key'), ...array_column($own[$variant?->id] ?? [], null, 'key')]);

        // The offer the page opens with - the requested one, else the main one, else the cheapest, as Show.vue selects it.
        $opened = $requested ?? $product->variants->firstWhere('is_default', true) ?? $product->variants->first();

        $page = [
            'product' => [
                'id' => $product->id,
                'slug' => $product->slug,
                'selected_variant_id' => $requested?->id,
                'title' => $product->title,
                'model' => $product->model,
                'description' => $product->description,
                // With the numbers as each reader writes them (decision of 2026-12-17); English stays as written.
                'translations' => LocalNumbers::fields($product->translations, ['title' => $product->title, 'description' => $product->description]),
                'type' => $product->product_type,
                'brand' => $product->brand ? [...$product->brand->only(['name', 'country', 'website_url']),
                    'country_translations' => $product->brand->country_translations ?? []] : null,
                'category' => $product->category ? [
                    'name' => $product->category->name,
                    'slug' => $product->category->slug,
                    'translations' => $product->category->translations->pluck('name', 'locale')->all(),
                ] : null,
                'featured' => $product->is_featured,
                'published_at' => $product->published_at?->toIso8601String(),
                'media' => $product->media->map(fn (ProductMedia $media) => [
                    'id' => $media->id,
                    'variant_id' => $media->product_variant_id,
                    'url' => $this->mediaUrl($media),
                    // The gallery's row of thumbnails; null when the photo is no wider than that. The photo itself keeps
                    // the address the head preloads.
                    'thumb' => app(SmallPhotos::class)->address($media->disk, $media->path, SmallPhotos::WIDTHS[0]),
                    // A photo is described by the product's title in the visitor's language. The
                    // stored description is the English title the bot wrote, read aloud and shown
                    // in its place to a buyer whose photo does not load.
                    'alt' => null,
                    'role' => $media->role,
                    'primary' => $media->is_primary,
                    'photo_notice' => PhotoSourceNotice::fromContext($media->photo_source_context),
                ])->values(),
                'attributes' => $shared,
                'variants' => $product->variants->map(fn ($variant) => [
                    ...$this->prices($variant),
                    'id' => $variant->id,
                    'name' => $variant->name,
                    // The default configuration's stored name is Russian; the shop names it in its own language.
                    'is_base_configuration' => $variant->name === ProductVariant::DEFAULT_NAME,
                    'sku' => $variant->sku,
                    'mpn' => $variant->mpn,
                    'gtin' => $variant->gtin,
                    'color' => $variant->color,
                    'condition' => $variant->condition,
                    // The page reads a configuration's own title and description before the product's (Show.vue).
                    'translations' => LocalNumbers::fields($variant->translations, ['name' => $variant->name, 'color' => $variant->color],
                        before: ['title' => $product->title, 'description' => $product->description]),
                    'currency' => $variant->currency ?: 'CZK',
                    'stock_status' => $variant->stockOnSite(),
                    'quantity' => $variant->quantity,
                    'warranty_months' => $variant->warranty_months,
                    'is_default' => $variant->is_default,
                    'attributes' => $own[$variant->id],
                    // What the page says already while this offer is chosen: the characteristics it does not list again, and
                    // the codes it does (decision of 2026-12-18). The offer is switched in the browser, so each brings its own.
                    'said' => SaidOnce::said($having($variant), $product, $variant),
                    'codes' => SaidOnce::codes($product, $variant),
                    // The configuration whose photos this offer shows; null for the product's shared photos.
                    'media_variant_id' => $photosOf($variant),
                ])->values(),
                'sources' => $product->sources->map->only([
                    'id', 'title', 'url', 'domain', 'source_type', 'retrieved_at',
                ])->values(),
            ],
            // Which characteristics matter for this kind of thing and in what order (decision of 2026-12-23): the ones chosen
            // for the product's card, then the form of its category, its own or the nearest parent's.
            'facts' => [
                'card' => array_values((array) ($product->card_attribute_keys ?? [])),
                'form' => app(CategoryStandard::class)->formKeys($product->category),
            ],
            // What the shop itself says about VAT, conditions and delivery; empty until it says it.
            'buyer' => BuyerNotes::forStorefront(),
            // Whether «similar goods» in stock would open on anything: asked only for a product somebody cannot buy, and
            // such a page exists only for one shown without units on purpose (`show_sold_out`, decision of 2026-12-23).
            'similar' => $product->variants->contains(fn (ProductVariant $variant): bool => ! $variant->isSellable()) && $this->hasSimilarInStock($product),
            'more' => $this->more($product, (float) ($opened?->price ?? 0)),
        ];
        // The offer the page opens with, at its ordinary price, with its first photo and the characteristics its card
        // shows: a link preview and a search result name the price the visitor then sees.
        $facts = SaidOnce::characteristics($having($opened), $product, $opened);
        $cover = OfferPhotos::of($product->media, $photosOf($opened))->first();
        $cover = $cover ? $this->mediaUrl($cover) : null;

        return Inertia::render('Products/Show', $page)->withViewData('head', $head->product(
            $request, $product,
            // The photo of the offer the page opens with leads; the other photos follow, for the product's facts.
            array_values(array_unique(array_filter([$cover, ...$page['product']['media']->pluck('url')->all()]))),
            $opened?->price === null ? null : (float) $opened->price, $opened?->currency ?: 'CZK',
            ProductCardPayload::shown($facts, array_values((array) ($product->card_attribute_keys ?? []))),
            $cover,
        ));
    }

    /**
     * The price the visitor sees: a customer of a group gets the group's price, with the
     * ordinary one crossed out when it is higher.
     *
     * @return array{price: float|null, compare_at_price: float|null, own_price: bool}
     */
    private function prices(ProductVariant $variant): array
    {
        $pricing = app(CustomerPricing::class)->for($variant);

        return [
            'price' => $pricing['price'],
            'compare_at_price' => $pricing['regular_price'] !== null && $pricing['regular_price'] > $pricing['price']
                ? $pricing['regular_price'] : ($variant->compare_at_price !== null ? (float) $variant->compare_at_price : null),
            'own_price' => $pricing['regular_price'] !== null,
        ];
    }

    /** Another product of the same kind that the catalog shows as in stock. */
    private function hasSimilarInStock(Product $product): bool
    {
        return $product->category !== null && Product::query()->visibleInCatalog()->whereKeyNot($product->id)
            ->whereIn('category_id', Category::treeIdsBySlug($product->category->slug))
            ->whereHas('variants', fn (Builder $variant): Builder => $variant->sellable()->where('stock_status', ProductVariant::IN_STOCK))->exists();
    }

    /**
     * Other products of the same kind, the kinds under it included, as the catalog's own cards (decision of 2026-12-24):
     * only those the storefront shows and that can be bought, the nearest first by the ordinary price their card shows.
     *
     * @return list<array<string, mixed>>
     */
    private function more(Product $product, float $price): array
    {
        if ($product->category === null) {
            return [];
        }
        $cards = app(ProductCardPayload::class);

        return Product::query()->visibleInCatalog()->whereKeyNot($product->id)
            ->whereIn('category_id', Category::treeIdsBySlug($product->category->slug))
            ->whereHas('variants', fn (Builder $variant): Builder => $variant->sellable())
            ->withMin(['variants as catalog_price' => fn (Builder $variant): Builder => $variant->sellable()], 'price')
            ->orderByRaw('ABS(catalog_price - ?)', [$price])->orderBy('id')->limit(self::MORE)
            ->with(ProductCardPayload::relations())->get()
            ->map(fn (Product $other): array => $cards->for($other, $other->variants->first()))->values()->all();
    }

    private function attributes($attributes): array
    {
        return AttributePresentation::values($attributes);
    }

    private function mediaUrl(ProductMedia $media): string
    {
        if ($media->disk && $media->path) {
            if ($media->disk === 'public') {
                return '/storage/'.str_replace('\\', '/', $media->path);
            }

            return Storage::disk($media->disk)->url($media->path);
        }

        return $media->url;
    }
}
