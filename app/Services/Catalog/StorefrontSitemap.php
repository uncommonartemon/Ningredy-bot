<?php

namespace App\Services\Catalog;

use App\Models\Category;
use App\Models\Product;
use App\Services\Support\SiteHttps;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The shop's pages as a search engine is told of them (decision of 2026-12-11, sitemaps.org 0.9).
 * The pages are drawn in the browser, so the HTML the server sends holds no link to follow, and a
 * search engine that asked for the list got the «not found» page: it learned of no product. The
 * list names what the storefront itself leads to and lets into an index: the start page, the
 * catalog, each category that holds visible products and each product the storefront shows, with the
 * moment it last changed. A search, a filter and an account are views or private and are not in it.
 */
final class StorefrontSitemap
{
    /** One file holds 50 000 addresses by the protocol: the products changed last fill what the other pages leave. */
    public const PRODUCTS = 45000;

    /** @return list<array{loc: string, lastmod: ?string}> every page, its address as the page's own head names it */
    public function pages(): array
    {
        // A product's page changes with its configurations too: a new price is a change of the page.
        $products = Product::query()->select(['id', 'slug', 'category_id', 'updated_at'])->visibleInCatalog()
            ->withMax(['variants as variants_changed_at' => fn (Builder $variant) => $variant->available()], 'updated_at')
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(self::PRODUCTS)->get()
            ->map(fn (Product $product): array => ['slug' => $product->slug, 'category' => (int) $product->category_id,
                'changed' => $this->later($product->updated_at, $product->variants_changed_at ? Carbon::parse($product->variants_changed_at) : null)]);
        $ways = CategoryWays::read();
        $changed = fn (?array $categories = null): ?CarbonInterface => ($categories === null ? $products : $products->whereIn('category', $categories))
            ->reduce(fn (?CarbonInterface $latest, array $product): ?CarbonInterface => $this->later($latest, $product['changed']));
        $page = fn (string $address, ?CarbonInterface $at): array => ['loc' => $address, 'lastmod' => $at?->toAtomString()];

        return [
            $page(SiteHttps::address('/'), $changed()),
            $page(SiteHttps::address('/catalog'), $changed()),
            ...$ways->categories()->filter(fn (Category $category): bool => $ways->count($category) > 0)
                ->map(fn (Category $category): array => $page(StorefrontHead::categoryAddress($category), $changed($ways->treeIds($category))))->values()->all(),
            ...$products->map(fn (array $product): array => $page(SiteHttps::address('/products/'.rawurlencode((string) $product['slug'])), $product['changed']))->all(),
        ];
    }

    public function xml(): string
    {
        $lines = array_map(fn (array $page): string => '<url><loc>'.htmlspecialchars($page['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8').'</loc>'
            .($page['lastmod'] === null ? '' : '<lastmod>'.$page['lastmod'].'</lastmod>').'</url>', $this->pages());

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n".implode("\n", $lines)."\n".'</urlset>'."\n";
    }

    private function later(?CarbonInterface $one, ?CarbonInterface $other): ?CarbonInterface
    {
        return $one === null || ($other !== null && $other->greaterThan($one)) ? $other : $one;
    }
}
