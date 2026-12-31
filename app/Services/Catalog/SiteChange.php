<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockUnit;
use Illuminate\Support\Collection;

/**
 * What a change of the stock did to the storefront (decision of 2026-12-23). A product leaves the site by itself with its
 * last unit and comes back by itself with the first one, so whoever sold, wrote off, received or typed a quantity is told
 * when that happened. The state is read before the change and once more when asked, both times from the database: an
 * object loaded earlier keeps the facts it was read with. Only a real change counts - a product on preorder, one shown
 * without units on purpose or one that was not on the site for another reason neither leaves nor comes back.
 *
 * Units that came to a product taken off sale change nothing on the site, and whoever brought them expects otherwise: such
 * a product is named as well (decision of 2026-12-30). It stays off sale - waking it is the person's word.
 */
final class SiteChange
{
    /** @param  array<int, array{reason: ?string, units: int}>  $before  why the site did not show each product, by its id - null: it did - and its units in stock */
    private function __construct(private readonly array $before) {}

    /** @param  iterable<int|string|null>  $ids */
    public static function ofProducts(iterable $ids): self
    {
        return new self(self::read(collect($ids)->filter()->unique()->values()->all())
            ->map(fn (Product $product): array => ['reason' => $product->notShownReason(), 'units' => (int) $product->units_in_stock])->all());
    }

    /** @param  iterable<int|string|null>  $ids  units, whatever became of them */
    public static function ofUnits(iterable $ids): self
    {
        return self::ofLines([['unit_ids' => collect($ids)->all()]]);
    }

    /**
     * The products of a sale's or a write-off's lines: each names a configuration, its units, or both.
     *
     * @param  iterable<mixed>  $lines
     */
    public static function ofLines(iterable $lines): self
    {
        $lines = collect($lines)->filter(fn (mixed $line): bool => is_array($line));
        $units = $lines->flatMap(fn (array $line): array => (array) ($line['unit_ids'] ?? []))->filter(fn (mixed $id): bool => is_numeric($id));
        $variants = $lines->pluck('variant_id')->filter(fn (mixed $id): bool => is_numeric($id))
            ->concat($units->isEmpty() ? [] : StockUnit::query()->whereIntegerInRaw('id', $units)->pluck('product_variant_id'))->filter()->unique();

        return self::ofProducts($variants->isEmpty() ? [] : ProductVariant::query()->whereIntegerInRaw('id', $variants)->pluck('product_id'));
    }

    /** Whether the change was about one product: then it need not be named. */
    public function aboutOne(): bool
    {
        return count($this->before) === 1;
    }

    /**
     * The products that left the site for want of units, those that came back to it, and those that got units while off
     * sale and so are still not on it, by id with their titles.
     *
     * @return array{left: array<int, string>, back: array<int, string>, asleep: array<int, string>}
     */
    public function now(): array
    {
        $now = self::read(array_keys($this->before));
        $moved = fn (?string $from, ?string $to): array => $now->filter(fn (Product $product, int $id): bool => $this->before[$id]['reason'] === $from
            && $product->notShownReason() === $to)->map(fn (Product $product): string => (string) $product->title)->all();

        return ['left' => $moved(null, Product::SOLD_OUT), 'back' => $moved(Product::SOLD_OUT, null),
            'asleep' => $now->filter(fn (Product $product, int $id): bool => ! $product->isOnSale() && (int) $product->units_in_stock > $this->before[$id]['units'])
                ->map(fn (Product $product): string => (string) $product->title)->all()];
    }

    /**
     * The same for one product, as the chat's tools say it beside its state: nothing when nothing changed.
     *
     * @return array{left_site?: true, back_on_site?: true, still_off_sale?: true}
     */
    public function facts(int $productId): array
    {
        $now = $this->now();

        return match (true) {
            isset($now['left'][$productId]) => ['left_site' => true],
            isset($now['back'][$productId]) => ['back_on_site' => true],
            isset($now['asleep'][$productId]) => ['still_off_sale' => true],
            default => [],
        };
    }

    /**
     * @param  list<int|string>  $ids
     * @return Collection<int, Product>
     */
    private static function read(array $ids): Collection
    {
        return $ids === [] ? collect() : Product::query()->whereIntegerInRaw('id', $ids)->withPricedOffer()
            ->withSum('variants as units_in_stock', 'quantity')->orderBy('id')
            ->get(['id', 'title', 'status', 'is_active', 'show_sold_out'])->keyBy('id')->toBase();
    }
}
