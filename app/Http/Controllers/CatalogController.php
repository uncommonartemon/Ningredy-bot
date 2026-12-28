<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\CatalogFacetBuilder;
use App\Services\Catalog\CatalogFilterQuery;
use App\Services\Catalog\CatalogPortion;
use App\Services\Catalog\OfferPhotos;
use App\Services\Catalog\ProductCardPayload;
use App\Services\Catalog\StorefrontHead;
use App\Services\Products\CatalogLocales;
use App\Services\Products\ProductCondition;
use App\Services\Support\SqliteUnicode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Inertia\Response;
use Inertia\ResponseFactory;
use Inertia\Support\Header;

class CatalogController extends Controller
{
    public function __construct(
        private readonly ProductCardPayload $cards,
        private readonly CatalogFilterQuery $filterQuery,
        private readonly CatalogFacetBuilder $facetBuilder,
        private readonly StorefrontHead $head,
    ) {}

    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->facetBuilder->reset();
        $filters = $request->validate([
            // A longer text (a pasted name) is cut to the search's length below, not refused:
            // a refused address sent the visitor to the start page without a word.
            'search' => ['nullable', 'string', 'max:2000'],
            'category' => ['nullable', 'string', 'max:80'],
            'brands' => ['nullable', 'array', 'max:50'],
            'brands.*' => ['string', 'max:80'],
            'types' => ['nullable', 'array', 'max:20'],
            'types.*' => ['string', 'max:80'],
            'countries' => ['nullable', 'array', 'max:50'],
            'countries.*' => ['string', 'max:80'],
            'colors' => ['nullable', 'array', 'max:50'],
            'colors.*' => ['string', 'max:80'],
            'stock' => ['nullable', 'array', 'max:20'],
            'stock.*' => ['string', 'max:80'],
            'condition' => ['nullable', 'array', 'max:10'],
            'condition.*' => ['string', Rule::in(ProductCondition::VALUES)],
            'attributes' => ['nullable', 'array', 'max:30'],
            'attributes.*' => ['array', 'max:50'],
            // As long as a filter's cell (`FilterCell`): every row that is offered can be ticked.
            'attributes.*.*' => ['string', 'max:255'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0'],
            'sort' => ['nullable', 'string', 'in:newest,price_asc,price_desc,title'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $filters = $this->facetBuilder->normalize($filters);
        // What the words and the ticked characteristics name is looked up once for the list (the filters do the same).
        $found = $this->filterQuery->withLookups($filters);
        $query = Product::query()->visibleInCatalog()->with([
            'category:id,name,slug',
            'category.translations:id,category_id,locale,name',
            'brand:id,name,slug,aliases,country',
            'attributes' => fn ($query) => $query->whereNull('product_variant_id')->with('definition.group'),
            // A card shows the cheapest offer that matches the filters (decision of 2026-12-14), whichever way the list is sorted.
            'variants' => function ($query) use ($found): void {
                $this->filterQuery->variants($query->getQuery(), $found);
                $query->with('attributes.definition.group')->cheapestFirst();
            },
            'media' => fn ($query) => OfferPhotos::shown($query)->select(['id', 'product_id', 'product_variant_id', 'disk', 'path', 'url']),
        ]);
        $this->filterQuery->products($query, $found);
        $this->applySort($query, $found, $request);
        // The catalog comes in portions of the shop's own size (decision of 2026-12-05): `page`
        // names a portion, and the page joins the next one to those it already shows.
        $products = $query->paginate(CatalogPortion::size())->appends(Arr::except($filters, ['page']))
            ->through(fn (Product $product): array => $this->cards->for($product, $product->variants->first()));
        // An address that names a portion past the last one (an old link, a catalog that got
        // shorter) has nothing to show: the visitor gets the catalog from its beginning. A page
        // that asks for its next portion and finds none is simply told there is no more.
        if ($products->currentPage() > $products->lastPage() && ! $request->hasHeader(Header::PARTIAL_COMPONENT)) {
            return redirect()->to($this->address($request, Arr::except($filters, ['page'])));
        }

        // Keep the address/history consistent with the filters actually applied.
        // Clone the factory so this URL resolver cannot leak into another response.
        $inertia = clone app(ResponseFactory::class);
        $canonicalUrl = $this->address($request, $filters);
        $inertia->resolveUrlUsing(fn () => $canonicalUrl);

        return $inertia->render('Catalog/Index', [
            // Joined by product: one that moved into the next portion while the visitor was
            // reading (a product was added or sold meanwhile) is not shown twice.
            'products' => $inertia->scroll($products)->matchOn('data.id'),
            'filters' => $this->filterPayload($filters),
            // Read only when asked for: a request for the next portion asks for the products alone.
            'facets' => fn (): array => $this->facetBuilder->build($filters, $products->total()),
        ])->withViewData('head', $this->head->catalog(
            $request,
            filled($filters['category'] ?? null) ? Category::query()->with('translations')->firstWhere('slug', $filters['category']) : null,
            // Words, filters, another order or a later portion: a view of the category's page.
            collect($request->query())->except('category')->reject(fn (mixed $value, string $key): bool => blank($value) || ($key === 'sort' && $value === 'newest'))->isNotEmpty(),
        ));
    }

    /** The catalog's address with exactly the filters that were applied. */
    private function address(Request $request, array $filters): string
    {
        $query = Arr::query(array_filter($filters, fn ($value) => $value !== null && $value !== '' && $value !== []));

        return $request->getBaseUrl().$request->getPathInfo().($query !== '' ? '?'.$query : '');
    }

    private function applySort(Builder $query, array $filters, Request $request): void
    {
        match ($filters['sort'] ?? 'newest') {
            // Both ways by the price the card shows: the cheapest offer that matches (decision of 2026-12-14). Every product
            // listed has one, and every offer a price (decision of 2026-12-19).
            'price_asc', 'price_desc' => $query->withMin(
                ['variants as catalog_price' => fn (Builder $variant) => $this->filterQuery->variants($variant, $filters)],
                'price',
            )->orderBy('catalog_price', $filters['sort'] === 'price_desc' ? 'desc' : 'asc'),
            // By the name the visitor reads (decision of 2026-12-05): the stored name is the one the
            // bot wrote, and a list ordered by it looked shuffled under the names on the cards.
            'title' => $this->orderByName($query, CatalogLocales::visitorLocale($request)),
            default => $query->orderByDesc('published_at')->orderByDesc('id'),
        };
        $query->orderBy('id');
    }

    /**
     * The name the visitor reads, ordered by the rules of its language: the translation the card
     * shows (the visitor's language, then the shop's main one), then the stored name.
     */
    private function orderByName(Builder $query, string $visitor): void
    {
        // Stored translations only: the English name is the product's own column.
        $chain = array_values(array_diff(CatalogLocales::contentChain($visitor), [CatalogLocales::CONTENT_SOURCE]));
        $grammar = $query->getQuery()->getGrammar();
        $names = array_map(fn (string $code): string => 'NULLIF('.$grammar->wrap("products.translations->{$code}->title").", '')", $chain);
        $name = 'COALESCE('.implode(', ', [...$names, 'products.title']).')';
        $collation = SqliteUnicode::collation($query->getConnection(), $chain[0] ?? 'en');
        $query->orderByRaw($collation ? "{$name} {$collation}" : "LOWER({$name})");
    }

    private function filterPayload(array $filters): array
    {
        return [
            'search' => $filters['search'] ?? '',
            'category' => $filters['category'] ?? '',
            'brands' => Arr::wrap($filters['brands'] ?? []),
            'types' => Arr::wrap($filters['types'] ?? []),
            'countries' => Arr::wrap($filters['countries'] ?? []),
            'colors' => Arr::wrap($filters['colors'] ?? []),
            'stock' => Arr::wrap($filters['stock'] ?? []),
            'condition' => Arr::wrap($filters['condition'] ?? []),
            'attributes' => $filters['attributes'] ?? [],
            'min_price' => $filters['min_price'] ?? null,
            'max_price' => $filters['max_price'] ?? null,
            'sort' => $filters['sort'] ?? 'newest',
        ];
    }
}
