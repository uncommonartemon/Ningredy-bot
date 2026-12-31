<?php

namespace App\Services\Catalog;

use App\Models\AppSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockUnit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Keeps a configuration's quantity and its units in stock the same number (operator's decision, 2026-11-11). Whoever changes the quantity - the admin
 * form, a button, the bot in Telegram - gets units added or taken away; whoever changes a
 * unit - the books, the chat - gets the quantity moved.
 *
 * A unit that leaves because the quantity went down is taken as sold, at the configuration's
 * price and now, and the units that left in one step are one sale without a buyer (decision of
 * 2026-12-06; `Sales`). That holds for a unit nobody wrote anything about too (decision of
 * 2026-11-30): every item the shop had stays in the history of purchases, and a row that was a
 * slip of the hand is deleted there, by hand.
 *
 * The books are a history, and a sold-out product is deleted from the catalog sooner or later.
 * So a unit carries its product's name and currency itself, and what the books know about it
 * stays when the product goes.
 *
 * What the storefront says about a configuration follows its units too (decision of 2026-12-12): the
 * last one gone makes «в наличии» «нет», and items there again are «в наличии» (`recount()`).
 */
class StockUnits
{
    /** The most units one configuration is given at once; a slip of the hand is not a warehouse. */
    private const int MOST_UNITS = 1000;

    /** The setting that holds the last number given to a unit. */
    private const string LAST_NUMBER = 'stock.last_unit_number';

    private bool $busy = false;

    /**
     * The next unit number, taken at once. The product form shows a number the moment a row is
     * added (operator, 2026-11-11), so it is given before the unit is saved. A number is never
     * given twice; one that was taken and not used is a gap, which costs nothing.
     */
    public function nextCode(): string
    {
        return DB::transaction(function (): string {
            // Units a migration wrote by itself took their row's id: the counter never goes below those.
            $number = max((int) AppSetting::valueFor(self::LAST_NUMBER, '0'), (int) StockUnit::query()->max('id')) + 1;
            AppSetting::put(self::LAST_NUMBER, (string) $number);

            return UnitNumber::written($number);
        });
    }

    /** A number the form brings back is used only if it was really given out and no unit has it. */
    private function givenAndFree(mixed $code): ?string
    {
        if (! is_string($code) || preg_match('/^U-(\d{6,})$/D', $code, $number) !== 1
            || (int) $number[1] > (int) AppSetting::valueFor(self::LAST_NUMBER, '0')) {
            return null;
        }

        return StockUnit::query()->where('code', $code)->exists() ? null : $code;
    }

    /**
     * After a configuration was saved. `$rows` are the product form's rows for its units in
     * stock, or null when the quantity alone was changed.
     *
     * @param  array<int|string, array<string, mixed>>|null  $rows
     */
    public function afterVariantSaved(ProductVariant $variant, ?array $rows, bool $inserted = false): void
    {
        if ($variant->wasChanged('currency')) {
            $variant->stockUnits()->toBase()->update(['currency' => $variant->currency]);
        }
        // Only a save that wrote the quantity is about the quantity: the save that inserted the configuration,
        // or one that changed the number. A later save of the same object is neither, however new that object
        // still calls itself - it would match the units against a quantity it remembers from before a sale.
        if ($this->busy || ($rows === null && ! $inserted && ! $variant->wasChanged('quantity'))) {
            return;
        }
        // Counted before the units follow the save: the storefront's word moves only when their number crosses zero.
        $before = $variant->stockUnits()->inStock()->count();
        // What leaves in this one step is one deal.
        app(Sales::class)->together(fn () => $this->quietly(function () use ($variant, $rows, $before, $inserted): void {
            if ($rows !== null) {
                $this->applyRows($variant, $rows);
            }
            $this->matchQuantity($variant);
            $this->recount($variant, $before, saved: true, inserted: $inserted);
        }));
    }

    /** After a unit was added, removed or changed its state by itself: the quantity follows. */
    public function unitChanged(StockUnit $unit): void
    {
        if ($this->busy) {
            return;
        }
        $this->quietly(function () use ($unit): void {
            foreach (array_unique(array_filter([$unit->product_variant_id, $unit->getOriginal('product_variant_id')])) as $variantId) {
                $variant = ProductVariant::query()->find($variantId);
                // The stored quantity is the count of the moment before this unit changed: the two are kept equal.
                if ($variant !== null) {
                    $this->recount($variant, (int) $variant->quantity);
                }
            }
        });
    }

    /**
     * Takes one unit out of the stock as sold: a sale of this very unit, with whatever is known about the buyer.
     *
     * @param  array<string, mixed>  $details  customer_id, buyer_name, buyer_contact, payment_method, document, note
     */
    public function sell(StockUnit $unit, ?string $price = null, mixed $at = null, array $details = []): Sale
    {
        $sale = app(Sales::class)->record([['unit_ids' => [$unit->id], 'price' => $price]], [...$details, 'sold_at' => $at]);
        // The caller's own object is the unit that was sold: it reads as sold from here on.
        $unit->refresh();

        return $sale;
    }

    /**
     * Takes items out of the stock without a sale (decision of 2026-12-12): lost, broken, used for parts, not found
     * when the shelf was counted. One step for as many items as it is about, with why and when. It is not a sale: it
     * brings no money and no buyer, and the books count what was paid for the items as written off. Only an item in
     * stock is written off; one that left already is not touched. Without a reason nothing is (`whyWrittenOff()`).
     *
     * @param  StockUnit|iterable<StockUnit>  $units
     * @param  array{reason?: mixed, at?: mixed}  $details  why, and the day when it is not today
     * @return int how many were written off
     */
    public function writeOff(StockUnit|iterable $units, array $details = []): int
    {
        $state = ['status' => StockUnit::WRITTEN_OFF, 'sold_at' => null, 'sold_price' => null,
            'write_off_reason' => self::whyWrittenOff($details['reason'] ?? null),
            'written_off_at' => self::dayOf($details['at'] ?? null)];

        return DB::transaction(function () use ($units, $state): int {
            $written = 0;
            foreach ($units instanceof StockUnit ? [$units] : $units as $unit) {
                // The books decide, not the object in hand: another step may have taken the item meanwhile, or its row.
                $now = $unit->fresh();
                if ($now?->status === StockUnit::IN_STOCK) {
                    $unit->setRawAttributes($now->getAttributes(), sync: true)->update($state);
                    $written++;
                }
            }

            return $written;
        });
    }

    /**
     * Why an item left without a sale, asked of every write-off whoever writes it (decision of 2026-12-30): the windows
     * and the chat's tool come here through `writeOff()`, any other change of a unit's state through the unit itself.
     *
     * @param  string  $field  the name the caller knows the reason by: the refusal stands under it
     */
    public static function whyWrittenOff(mixed $reason, string $field = 'reason'): string
    {
        return self::text($reason) ?? throw ValidationException::withMessages([
            $field => __('Укажите причину списания: без неё штука остаётся в наличии.')]);
    }

    /**
     * Items written off when it is known how many and not which - the shelf was counted and two are missing: the
     * line names the configuration and the quantity, and may name the very units, as a line of a sale does.
     *
     * @param  array{variant_id?: mixed, quantity?: mixed, unit_ids?: mixed}  $line
     * @param  array{reason?: mixed, at?: mixed}  $details
     * @return Collection<int, StockUnit> the units written off
     */
    public function writeOffSome(array $line, array $details = []): Collection
    {
        return DB::transaction(function () use ($line, $details): Collection {
            $units = new Collection($this->leavingBy($line));
            $this->writeOff($units, $details);

            return $units;
        });
    }

    /**
     * The units a line takes out of the stock - a line of a sale or of a write-off: the ones it names, then as many
     * more of the configuration as its quantity asks for, chosen as `nextToLeave` chooses. A line that cannot be
     * done as it stands is refused, with the reason under its own field.
     *
     * @param  array<string, mixed>  $line  variant_id, quantity, unit_ids
     * @param  list<int>  $taken  units other lines of the same step already took
     * @return list<StockUnit>
     */
    public function leavingBy(array $line, array $taken = []): array
    {
        $named = array_values(array_unique(array_map('intval', array_filter((array) ($line['unit_ids'] ?? []), 'is_numeric'))));
        $units = $named === [] ? collect() : StockUnit::query()->with('variant')->whereKey($named)->get();
        $variantId = is_numeric($line['variant_id'] ?? null) ? (int) $line['variant_id'] : $units->first()?->product_variant_id;
        foreach ($named as $unitId) {
            $unit = $units->firstWhere('id', $unitId);
            if ($unit === null || $unit->status !== StockUnit::IN_STOCK || in_array($unit->id, $taken, true)
                || $unit->product_variant_id === null || $unit->product_variant_id !== $variantId) {
                throw ValidationException::withMessages(['unit_ids' => __('Этой штуки нет в наличии у выбранного товара: :code',
                    ['code' => $unit?->code ?? '#'.$unitId])]);
            }
        }
        $variant = $variantId === null ? null : ProductVariant::query()->with('product')->find($variantId);
        if ($variant === null) {
            throw ValidationException::withMessages(['variant_id' => __('Выберите товар.')]);
        }
        $quantity = max(count($named), is_numeric($line['quantity'] ?? null) ? (int) $line['quantity'] : 1, 1);
        $more = $this->nextToLeave($variant, $quantity - count($named), [...$taken, ...$named]);
        if (count($named) + $more->count() < $quantity) {
            throw ValidationException::withMessages(['quantity' => __('В наличии :count шт.: :title',
                ['count' => count($named) + $more->count(), 'title' => $variant->product?->title ?? '#'.$variant->id])]);
        }

        return [...$units->all(), ...$more->all()];
    }

    /**
     * Items in stock moved into another configuration of their product in one step (decision of 2026-12-13): the
     * offer they are sold as changed - another condition, another price - and the items did not. Each keeps its
     * number, its purchase and its note; the configurations they left and the one they joined are counted again, so
     * each says what it has. An item that is no longer in stock stays where it is.
     *
     * @param  iterable<StockUnit>  $units
     * @return int how many moved
     */
    public function move(iterable $units, ProductVariant $to): int
    {
        $ids = [];
        foreach ($units as $unit) {
            $ids[] = (int) $unit->getKey();
        }
        $moved = 0;
        $this->quietly(function () use ($ids, $to, &$moved): void {
            // The books decide, not the objects in hand: another step may have taken an item meanwhile.
            $leaving = StockUnit::query()->whereKey($ids)->inStock()->where('product_variant_id', '!=', $to->getKey())->get();
            if ($leaving->isEmpty()) {
                return;
            }
            $from = ProductVariant::query()->whereKey($leaving->pluck('product_variant_id')->unique()->all())->get();
            $before = [$to->getKey() => $to->stockUnits()->inStock()->count()];
            foreach ($from as $variant) {
                $before[$variant->getKey()] = $variant->stockUnits()->inStock()->count();
            }
            foreach ($leaving as $unit) {
                // A unit's currency is its configuration's (`afterVariantSaved`).
                $unit->update(['product_variant_id' => $to->getKey(), 'currency' => $to->currency]);
            }
            foreach ($from as $variant) {
                $this->recount($variant, $before[$variant->getKey()]);
            }
            $this->recount($to, $before[$to->getKey()]);
            $moved = $leaving->count();
        });

        return $moved;
    }

    /** Puts a unit back: a sale that did not happen, a mistake in the books. */
    public function restore(StockUnit $unit): void
    {
        // A unit whose product was deleted has no shelf to return to.
        if ($unit->product_variant_id !== null) {
            $unit->update(['status' => StockUnit::IN_STOCK, 'sold_at' => null, 'sold_price' => null]);
        }
    }

    /**
     * Items that just came in are written down as they come: what they were bought for, when and
     * from whom goes into the rows this change added - the ones that were not there before it.
     * The same product comes in again and again (operator, 2026-11-11), each time at its own price.
     *
     * @param  list<int>  $knownUnitIds  the configuration's units before the change
     * @param  array<string, mixed>  $purchase
     */
    public function describeArrivals(ProductVariant $variant, array $knownUnitIds, array $purchase): int
    {
        return $this->describePurchase($variant->stockUnits()->inStock()->whereNotIn('id', $knownUnitIds)->get(), $purchase);
    }

    /**
     * Items that came in, written in one step (decision of 2026-12-12): as many units as came, each with what it was
     * bought for, when, from whom and by which paper. A purchase used to be a quantity raised and then every new
     * row filled in by hand - thirteen items, thirteen prices typed. Serial numbers, when known, go to the items in
     * the order given, one each.
     *
     * @param  array<string, mixed>  $purchase  purchase_price, purchased_at, supplier, purchase_document
     * @param  list<string>  $serialNumbers
     * @return Collection<int, StockUnit>
     */
    public function receive(ProductVariant $variant, int $count, array $purchase = [], array $serialNumbers = []): Collection
    {
        if ($count < 1) {
            throw ValidationException::withMessages(['quantity' => __('Пришла хотя бы одна штука.')]);
        }
        $before = $variant->stockUnits()->inStock()->count();
        if ($before + $count > self::MOST_UNITS) {
            throw ValidationException::withMessages(['quantity' => __('У одной конфигурации в наличии не больше :most шт.', ['most' => self::MOST_UNITS])]);
        }
        $details = [...self::purchase($purchase), ...self::nameOf($variant)];
        $units = new Collection;
        $serialNumbers = array_values($serialNumbers);
        $this->quietly(function () use ($variant, $count, $details, $units, $before, $serialNumbers): void {
            for ($unit = 0; $unit < $count; $unit++) {
                $units->push($variant->stockUnits()->create([...$details, 'serial_number' => self::text($serialNumbers[$unit] ?? null)]));
            }
            $this->recount($variant, $before);
        });

        return $units;
    }

    /**
     * What is known of a purchase, written to many units at once (decision of 2026-12-12): one price, day, supplier
     * and paper for all of them. Only what was given is written; what was left empty stays as each unit has it.
     *
     * @param  iterable<StockUnit>  $units
     * @param  array<string, mixed>  $purchase  purchase_price, purchased_at, supplier, purchase_document
     * @return int how many units were written
     */
    public function describePurchase(iterable $units, array $purchase): int
    {
        $details = self::purchase($purchase);
        if ($details === []) {
            return 0;
        }

        return DB::transaction(function () use ($units, $details): int {
            $written = 0;
            foreach ($units as $unit) {
                $unit->update($details);
                $written++;
            }

            return $written;
        });
    }

    /**
     * What the product form says about items in stock, written without the rest of the form (decision of 2026-12-12).
     * A sale started on the product's page writes past the open form, and what was typed into the rows and not saved
     * yet - a purchase price above all - went with the rows of the items that left: the sale had no purchase price
     * and no profit. Only the product's own items in stock are written; a row not saved yet is not an item of the
     * shop, and an item the form has no row for is left as it is.
     *
     * @param  array<int|string, array<string, mixed>>  $rows  the form's rows, of any of the product's configurations
     */
    public function describe(Product $product, array $rows): void
    {
        $rows = collect($rows)->filter(fn (mixed $row): bool => is_array($row) && is_numeric($row['id'] ?? null))->keyBy(fn (array $row): int => (int) $row['id']);
        if ($rows->isEmpty()) {
            return;
        }
        DB::transaction(fn () => StockUnit::query()->whereIn('product_variant_id', $product->variants()->select('id'))->inStock()
            ->whereKey($rows->keys()->all())->get()->each(fn (StockUnit $unit) => $unit->update(self::details($rows[$unit->id]))));
    }

    /** @return list<int> the product's units in stock, of all its configurations */
    public function inStockOf(Product $product): array
    {
        return StockUnit::query()->whereIn('product_variant_id', $product->variants()->select('id'))->inStock()
            ->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /** How many units of the product the books keep once it is deleted: all but the rows that only stood for the quantity. */
    public function keptAfter(Product $product): int
    {
        return StockUnit::query()->whereIn('product_variant_id', $product->variants()->select('id'))->get()
            ->reject(fn (StockUnit $unit): bool => $unit->status === StockUnit::IN_STOCK && $unit->isBlank())->count();
    }

    /** The product got another name: its units are called the same. */
    public function productRenamed(Product $product): void
    {
        StockUnit::query()->whereIn('product_variant_id', $product->variants()->select('id'))
            ->toBase()->update(['product_title' => $product->title]);
    }

    /**
     * Before configurations are deleted, with their product or alone. What the books know
     * stays, without the link: a unit sold or written off, and a unit in stock somebody
     * described - that one is written off, because the item left the catalog without a sale.
     * A unit that only stood for the quantity goes with the configuration.
     *
     * @param  list<int>  $variantIds
     */
    public function variantsLeaving(array $variantIds): void
    {
        if ($variantIds === []) {
            return;
        }
        $this->quietly(function () use ($variantIds): void {
            foreach (StockUnit::query()->whereIn('product_variant_id', $variantIds)->inStock()->get() as $unit) {
                $unit->isBlank() ? $unit->delete() : $unit->update(['status' => StockUnit::WRITTEN_OFF, 'write_off_reason' => __('Товар удалён из каталога')]);
            }
            StockUnit::query()->whereIn('product_variant_id', $variantIds)->toBase()->update(['product_variant_id' => null]);
        });
    }

    /** @param  array<int|string, array<string, mixed>>  $rows */
    private function applyRows(ProductVariant $variant, array $rows): void
    {
        $inStock = $variant->stockUnits()->inStock()->get()->keyBy('id');
        $kept = [];
        foreach ($rows as $row) {
            $details = self::details($row);
            $unit = $inStock->get((int) ($row['id'] ?? 0));
            if ($unit !== null) {
                $unit->update($details);
                $kept[] = $unit->id;
            } else {
                // The row was shown with its number already: the unit keeps that number.
                $unit = $variant->stockUnits()->make([...$details, ...self::nameOf($variant)]);
                $unit->forceFill(['code' => $this->givenAndFree($row['code'] ?? null)])->save();
                $kept[] = $unit->id;
            }
        }
        // A row the form no longer has: that unit left the stock.
        foreach ($inStock->except($kept) as $unit) {
            $this->leave($variant, $unit);
        }
    }

    /** As many units in stock as the quantity says. */
    private function matchQuantity(ProductVariant $variant): void
    {
        $wanted = max(0, min(self::MOST_UNITS, (int) $variant->quantity));
        $inStock = $variant->stockUnits()->inStock()->orderBy('id')->get();
        for ($missing = $wanted - $inStock->count(); $missing > 0; $missing--) {
            $variant->stockUnits()->create(self::nameOf($variant));
        }
        foreach ($this->nextToLeave($variant, $inStock->count() - $wanted) as $unit) {
            $this->leave($variant, $unit);
        }
    }

    /**
     * Every recount of a configuration ends here, whoever changed its stock - the form, a button, a sale, a write-off, a
     * purchase, the chat, a quantity typed by hand. Its quantity is its units in stock, and what the storefront says
     * about it follows them (decision of 2026-12-12): the site went on saying «в наличии» with nothing left, and «нет»
     * after a purchase. The word moves only when the number of units crosses zero in this one operation, so a word
     * set by hand against the stock stays until the next crossing.
     *
     * @param  int  $before  the units in stock before the operation
     * @param  bool  $saved  the operation is a save of the configuration itself: that save wrote the quantity, and a
     *                       word it wrote is a word chosen
     * @param  bool  $inserted  that save created the configuration
     */
    private function recount(ProductVariant $variant, int $before, bool $saved = false, bool $inserted = false): void
    {
        $after = $variant->stockUnits()->inStock()->count();
        // A configuration created without a word has the column's own, «уточнить».
        $said = $variant->stock_status ?? ProductVariant::UNKNOWN;
        $says = match (true) {
            // A new configuration's word was written with it; only «уточнить», nobody's word, gives way to its items.
            $inserted => $after > 0 && $said === ProductVariant::UNKNOWN ? ProductVariant::IN_STOCK : $said,
            // A word chosen in the very save that moved the items is respected.
            $saved && $variant->wasChanged('stock_status') => $said,
            // The last item gone. «Предзаказ» and «уточнить» were chosen for no item here and stay.
            $before > 0 && $after === 0 && $said === ProductVariant::IN_STOCK => ProductVariant::OUT_OF_STOCK,
            // Items there again: an item that arrived is in stock, whatever was said while there was none.
            $before === 0 && $after > 0 => ProductVariant::IN_STOCK,
            default => $said,
        };
        if (! $saved) {
            $variant->forceFill(['quantity' => $after, 'stock_status' => $says])->saveQuietly();
        } elseif ($says !== $variant->stock_status) {
            // Inside the save that is still under way: its caller keeps what that save changed (`wasChanged()`), and
            // its object - the one the product form is filled from again - reads the new word.
            $variant->newQuery()->whereKey($variant->getKey())->toBase()->update(['stock_status' => $says]);
            $variant->forceFill(['stock_status' => $says])->syncOriginalAttribute('stock_status');
        }
    }

    /**
     * The units that leave when nobody says which: the ones nobody described go first, the newest of
     * them first; then the oldest described ones. A quantity going down and a sale by the piece choose alike.
     *
     * @param  list<int>  $except
     * @return Collection<int, StockUnit>
     */
    public function nextToLeave(ProductVariant $variant, int $count, array $except = []): Collection
    {
        if ($count <= 0) {
            return new Collection;
        }
        $inStock = $variant->stockUnits()->inStock()->whereNotIn('id', $except)->orderBy('id')->get();

        return $inStock->filter->isBlank()->reverse()->concat($inStock->reject->isBlank())->take($count)->values();
    }

    /** Out of the stock and into the history: nothing the shop had is erased by a quantity. */
    private function leave(ProductVariant $variant, StockUnit $unit): void
    {
        $unit->update(['status' => StockUnit::SOLD, 'sold_at' => now(), 'sold_price' => $variant->price]);
    }

    /** The service's own writes do not come back to it as changes to react to. */
    private function quietly(callable $work): void
    {
        $was = $this->busy;
        $this->busy = true;
        try {
            DB::transaction($work);
        } finally {
            $this->busy = $was;
        }
    }

    /**
     * What a unit keeps of its product, so the books can read it once the product is gone.
     *
     * @return array{product_title: ?string, currency: ?string}
     */
    private static function nameOf(ProductVariant $variant): array
    {
        return ['product_title' => $variant->product?->title, 'currency' => $variant->currency];
    }

    /**
     * What was said of a purchase, cleaned: only what was really given.
     *
     * @param  array<string, mixed>  $purchase
     * @return array<string, mixed>
     */
    private static function purchase(array $purchase): array
    {
        $document = self::text($purchase['purchase_document'] ?? null);

        return array_filter([
            'purchase_price' => is_numeric($purchase['purchase_price'] ?? null) && (float) $purchase['purchase_price'] >= 0 ? $purchase['purchase_price'] : null,
            'purchased_at' => filled($purchase['purchased_at'] ?? null) ? $purchase['purchased_at'] : null,
            'supplier' => self::text($purchase['supplier'] ?? null),
            'purchase_document' => $document === null ? null : mb_substr($document, 0, 120),
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * What a row of the product form says about its item.
     *
     * @param  array<string, mixed>  $row
     * @return array{serial_number: ?string, supplier: ?string, note: ?string, purchase_price: mixed, purchased_at: mixed}
     */
    private static function details(array $row): array
    {
        return [
            'serial_number' => self::text($row['serial_number'] ?? null), 'supplier' => self::text($row['supplier'] ?? null),
            'note' => self::text($row['note'] ?? null),
            'purchase_price' => is_numeric($row['purchase_price'] ?? null) && (float) $row['purchase_price'] >= 0 ? $row['purchase_price'] : null,
            'purchased_at' => filled($row['purchased_at'] ?? null) ? $row['purchased_at'] : null,
        ];
    }

    /** The day something happened to an item: the one given, and now when none was given or it is still ahead. */
    private static function dayOf(mixed $day): Carbon
    {
        $day = filled($day) ? Carbon::parse($day) : now();

        // A day given without an hour is the whole day; today's is this moment, so the order of today's steps is kept.
        return $day->isFuture() || ($day->isToday() && $day->equalTo($day->copy()->startOfDay())) ? now() : $day;
    }

    private static function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }
}
