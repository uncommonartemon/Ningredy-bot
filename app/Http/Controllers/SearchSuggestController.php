<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\CatalogFacetBuilder;
use App\Services\Catalog\CatalogFilterQuery;
use App\Services\Catalog\OfferPhotos;
use App\Services\Catalog\ProductCardPayload;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The start page's search answers while the visitor types: the first products the
 * catalog's own search finds, so Enter on the same words opens the same list in full.
 * A cart's page asks for offers instead (`offers=1`, decision of 2026-12-17): a product
 * in two conditions is two rows, each put into the cart as it is.
 */
class SearchSuggestController extends Controller
{
    private const LIMIT = 6;

    /** As many offers as a cart's search lists. */
    private const OFFERS = 8;

    public function __invoke(Request $request, CatalogFilterQuery $filterQuery, ProductCardPayload $cards): JsonResponse
    {
        // A longer text is cut to what the search reads, as the catalog does.
        $search = trim(mb_substr(trim((string) $request->validate(['q' => ['required', 'string', 'max:2000']])['q']), 0, CatalogFacetBuilder::SEARCH_LENGTH));
        if (mb_strlen($search) < 2) {
            return response()->json(['items' => [], 'total' => 0]);
        }
        $filters = ['search' => $search];
        $query = Product::query()->visibleInCatalog();
        $filterQuery->products($query, $filters);
        $total = (clone $query)->count();
        $products = $query->with([
            'category:id,name,slug',
            'category.translations:id,category_id,locale,name',
            'brand:id,name,country',
            // Chosen and written as the catalog's cards are: the cheapest offer, «from» when there are more prices.
            'variants' => function ($query) use ($filterQuery, $filters): void {
                $filterQuery->variants($query->getQuery(), $filters);
                $query->cheapestFirst();
            },
            'media' => fn ($query) => OfferPhotos::shown($query)->select(['id', 'product_id', 'product_variant_id', 'disk', 'path', 'url']),
        ])->orderByDesc('published_at')->orderByDesc('id')->limit(self::LIMIT)->get();

        if ($request->boolean('offers')) {
            return response()->json(['items' => $this->offers($products, $cards), 'total' => $total]);
        }

        return response()->json([
            'items' => $products->map(function (Product $product) use ($cards): array {
                $card = $cards->for($product, $product->variants->first());

                return collect($card)->only(['id', 'url', 'title', 'translations', 'brand', 'category', 'price', 'price_from', 'currency', 'own_price', 'stock_status', 'image'])->all();
            })->values(),
            'total' => $total,
        ]);
    }

    /**
     * The offers the words found that can be put into a cart, cheapest first within a product: a sold-out offer
     * standing for its product is not one of them.
     *
     * @param  EloquentCollection<int, Product>  $products
     * @return list<array<string, mixed>>
     */
    private function offers(EloquentCollection $products, ProductCardPayload $cards): array
    {
        $rows = [];
        foreach ($products as $product) {
            foreach ($product->variants as $variant) {
                if ($variant->stock_status === ProductVariant::OUT_OF_STOCK || count($rows) >= self::OFFERS) {
                    continue;
                }
                // A row shows no characteristics: the card's are not read for it.
                $variant->setRelation('attributes', new EloquentCollection);
                $card = $cards->for($product, $variant);
                $rows[] = [
                    'variant_id' => $variant->id,
                    ...collect($card)->only(['url', 'title', 'translations', 'brand', 'condition', 'price', 'own_price', 'currency', 'stock_status', 'image'])->all(),
                    'variant' => ProductCardPayload::offerWords($variant),
                ];
            }
        }

        return $rows;
    }
}
