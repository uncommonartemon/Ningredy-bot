<?php

namespace App\Services\Catalog;

use App\Models\Sale;
use App\Models\StockUnit;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The shop's books as a file (decision of 2026-12-22): a row for every item the shop had, or for every item of every sale.
 * «Скачать CSV» of the admin and the chat give one and the same file, so it is written here and nowhere else. A period and,
 * for items, a state narrow it; the admin's buttons ask for neither. The headings are the books' own English words whatever
 * language is read: a table or a program made for the file finds the same columns every time.
 */
final class BooksFile
{
    public const string SALES = 'sales';

    public const string STOCK_UNITS = 'stock_units';

    public const array BOOKS = [self::SALES, self::STOCK_UNITS];

    private const array HEADINGS = [
        self::SALES => ['sale', 'sold_at', 'buyer', 'buyer_contact', 'payment', 'document', 'unit', 'product', 'serial_number',
            'purchase_price', 'sold_price', 'profit', 'currency', 'note'],
        self::STOCK_UNITS => ['code', 'product', 'sku', 'serial_number', 'status', 'purchase_price', 'purchased_at', 'supplier',
            'purchase_document', 'sold_price', 'sold_at', 'currency', 'note', 'entered_at', 'written_off_at', 'write_off_reason'],
    ];

    /**
     * @param  CarbonInterface|null  $from  the first day of the period, whole
     * @param  CarbonInterface|null  $until  its last day, whole
     * @param  string|null  $status  one of `StockUnit::STATUSES`, for the items only: a sale has no state
     */
    public function __construct(
        public readonly string $book,
        public readonly ?CarbonInterface $from = null,
        public readonly ?CarbonInterface $until = null,
        public readonly ?string $status = null,
    ) {}

    /**
     * What a period is asked by: the day that happened which the rows tell of. A sale and a sold item have the day of the
     * sale, a written off one the day it left, any other the day it came.
     *
     * @return 'sold'|'written_off'|'came'
     */
    public function event(): string
    {
        return match (true) {
            $this->book === self::SALES || $this->status === StockUnit::SOLD => 'sold',
            $this->status === StockUnit::WRITTEN_OFF => 'written_off',
            default => 'came',
        };
    }

    /** The file's name says what is in it: a file of a period is not taken for the whole book. */
    public function name(): string
    {
        $days = [$this->from?->format('Y-m-d'), $this->until?->format('Y-m-d')];
        $period = match (true) {
            $days === [null, null] => now()->format('Y-m-d'),
            $days[0] === null => 'until-'.$days[1],
            $days[1] === null => 'from-'.$days[0],
            default => implode('_', $days),
        };

        return str_replace('_', '-', implode('-', array_filter([$this->book, $this->status]))).'-'.$period.'.csv';
    }

    /** How many rows the file would hold, the headings aside. */
    public function rows(): int
    {
        return $this->book === self::SALES ? StockUnit::query()->whereIn('sale_id', $this->sales()->select('id'))->count() : $this->items()->count();
    }

    /**
     * @param  resource  $out
     * @return int how many rows were written, the headings aside
     */
    public function write($out): int
    {
        // As Excel opens it: the mark it knows UTF-8 by, and semicolons, which it splits by where a comma is the decimal point.
        fwrite($out, "\xEF\xBB\xBF");
        self::line($out, self::HEADINGS[$this->book]);
        $written = 0;
        foreach ($this->book === self::SALES ? $this->saleRows() : $this->itemRows() as $row) {
            self::line($out, $row);
            $written++;
        }

        return $written;
    }

    public function download(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $out = fopen('php://output', 'w');
            $this->write($out);
            fclose($out);
        }, $this->name(), ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return iterable<list<string|null>> */
    private function itemRows(): iterable
    {
        foreach ($this->items()->with('variant')->lazyById(500) as $unit) {
            yield [$unit->code, $unit->product_title, $unit->variant?->sku, $unit->serial_number,
                $unit->status, self::money($unit->purchase_price), $unit->purchased_at?->toDateString(), $unit->supplier,
                $unit->purchase_document, self::money($unit->sold_price), $unit->sold_at?->format('Y-m-d H:i'),
                $unit->variant?->currency ?? $unit->currency, $unit->note, $unit->created_at?->toDateString(),
                $unit->written_off_at?->format('Y-m-d H:i'), $unit->write_off_reason];
        }
    }

    /** @return iterable<list<string|null>> */
    private function saleRows(): iterable
    {
        foreach ($this->sales()->with('units')->lazyById(200) as $sale) {
            foreach ($sale->units as $unit) {
                yield [$sale->code, $sale->sold_at?->format('Y-m-d H:i'), $sale->buyer_name, $sale->buyer_contact,
                    $sale->payment_method, $sale->document, $unit->code, $unit->product_title, $unit->serial_number,
                    self::money($unit->purchase_price), self::money($unit->sold_price),
                    $unit->purchase_price === null || $unit->sold_price === null ? null
                        : self::money((float) $unit->sold_price - (float) $unit->purchase_price),
                    $sale->currency ?? $unit->currency, $sale->note];
            }
        }
    }

    /** @return Builder<StockUnit> */
    private function items(): Builder
    {
        return $this->within(StockUnit::query()->when($this->status !== null, fn (Builder $query): Builder => $query->where('status', $this->status)));
    }

    /** @return Builder<Sale> */
    private function sales(): Builder
    {
        return $this->within(Sale::query());
    }

    /** The rows whose day is in the period, both its days whole; without a period all of them. */
    private function within(Builder $query): Builder
    {
        $day = match ($this->event()) {
            'sold' => 'sold_at', 'written_off' => 'written_off_at', 'came' => StockUnit::CAME_ON,
        };

        return $query
            ->when($this->from !== null, fn (Builder $query): Builder => $query->whereRaw($day.' >= ?', [$this->from->copy()->startOfDay()->toDateTimeString()]))
            ->when($this->until !== null, fn (Builder $query): Builder => $query->whereRaw($day.' < ?', [$this->until->copy()->addDay()->startOfDay()->toDateTimeString()]));
    }

    /** A sum as a table that splits by semicolons reads one: with a decimal comma (decision of 2026-12-30). */
    private static function money(string|float|null $sum): ?string
    {
        return $sum === null ? null : number_format((float) $sum, 2, ',', '');
    }

    /**
     * Names and notes come from outside the shop too: a buyer signs up under any name, a title is read from a page. A cell that a
     * table would work out as a formula gets an apostrophe in front and stays text (OWASP, «CSV Injection»); a phone and a sum
     * below zero have nothing in them to work out. A quote inside a cell is doubled, always: a table knows no other sign for it,
     * so with PHP's own backslash a note could end its cell early and begin the next one.
     *
     * @param  resource  $out
     * @param  list<string|null>  $cells
     */
    private static function line($out, array $cells): void
    {
        fputcsv($out, preg_replace('~^(?=[=@\t\r\n]|[+-](?![\d\s()+.,/-]*$))~', "'", $cells), ';', '"', '');
    }
}
