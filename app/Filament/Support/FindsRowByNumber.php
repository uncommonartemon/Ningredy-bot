<?php

namespace App\Filament\Support;

use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Models\BuyoutRequest;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\Sale;
use App\Models\StockUnit;
use App\Services\Catalog\RowNumber;
use App\Services\Catalog\UnitNumber;
use Closure;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The search of a list of the admin reads a number (decisions of 2026-12-23 and 2026-12-30). «#12» and «№12» are the row
 * with the number 12 of this list and nothing else; a list whose rows have no number answers with nothing. Bare digits
 * keep the usual search, the row that has the number stands first, and a line above the rows offers it alone. In a list
 * of the stock the letter of a unit, «u12», is that unit's row.
 *
 * A row that exists is never answered with «nothing found», nor with its neighbours alone: when a tab or a filter hides
 * it, the list says where it is and leads there - in place of the rows, or above those the digits found. A number no row
 * has is said in words as well. What a number is and which lists have one is `RowNumber`'s answer.
 */
trait FindsRowByNumber
{
    /** The row of this list the unit is, or is in; null when the list has none. */
    protected function rowOfUnit(StockUnit $unit): ?int
    {
        return null;
    }

    /** The tab that shows the unit; null for a list that is not about units. */
    protected function tabOfUnit(StockUnit $unit): ?string
    {
        return null;
    }

    /** Where the unit with the number is, when this list has no row «#12» and a person may have meant the unit; null: nothing to say. */
    protected function unitInstead(StockUnit $unit): ?string
    {
        return null;
    }

    public function table(Table $table): Table
    {
        $table = parent::table($table);
        // The list's own words, said when a number has nothing to say.
        $own = clone $table;
        $alone = fn (): ?StockUnit => $this->unitOfEmptyList();
        $beside = fn (): ?StockUnit => $this->unitHiddenBesideOthers();

        return $table
            ->description(fn (): mixed => match (true) {
                ($unit = $beside()) !== null => $this->whereUnitIs($unit).' · '.self::standing($unit),
                $this->rowHiddenBesideOthers() => $this->whereRowIs(),
                default => $own->getDescription(),
            })
            ->pushHeaderActions([
                $this->showUnitAction('showHiddenUnit', $beside)->link(),
                $this->showRowAction('showHiddenRow', fn (): bool => $this->rowHiddenBesideOthers()),
                Action::make('showOnlyRow')->link()->icon(Heroicon::OutlinedHashtag)
                    ->label(fn (): string => $this->numberWords()['only'])
                    ->visible(fn (): bool => $this->rowStandsFirst())
                    ->action(fn () => $this->searchForNumber($this->numberTyped()?->digits)),
            ])
            ->emptyStateHeading(fn (): mixed => $this->nothingFound() ?? $own->getEmptyStateHeading())
            ->emptyStateDescription(fn (): mixed => match (true) {
                ($unit = $alone()) !== null => $this->numberMissing() ? $this->unitInstead($unit) : self::standing($unit),
                $this->nothingFound() !== null => null,
                default => $own->getEmptyStateDescription(),
            })
            ->pushEmptyStateActions([
                $this->showUnitAction('showUnit', $alone),
                $this->showRowAction('showRow', fn (): bool => $alone() === null && $this->rowTyped() !== null),
            ]);
    }

    /** @param  Closure(): ?StockUnit  $found  the unit to lead to, when there is one */
    private function showUnitAction(string $name, Closure $found): Action
    {
        // «#12» typed where it is another thing's number: the unit is shown in its own list.
        $elsewhere = fn (StockUnit $unit): bool => $this->numberMissing() || $this->rowOfUnit($unit) === null;

        return Action::make($name)->icon(Heroicon::OutlinedArrowRight)
            ->label(fn (): string => ($unit = $found()) !== null && $elsewhere($unit)
                ? __('Открыть в «Единицах склада»') : __('Показать единицу'))
            ->visible(fn (): bool => $found() !== null)
            ->url(function () use ($found, $elsewhere): ?string {
                $unit = $found();

                return match (true) {
                    $unit === null => null,
                    $elsewhere($unit) => StockUnitResource::getGlobalSearchResultUrl($unit),
                    // An address of its own: the filters that may hide the unit are not in it.
                    default => static::getResource()::getUrl('index', ['tab' => $this->tabOfUnit($unit), 'search' => $unit->code]),
                };
            });
    }

    /** @param  Closure(): bool  $hidden  whether the row with the number is there to be shown */
    private function showRowAction(string $name, Closure $hidden): Action
    {
        return Action::make($name)->icon(Heroicon::OutlinedArrowRight)->link()->label(__('Показать'))->visible($hidden)
            ->action(function (): void {
                // Taking the filters off empties the search as well.
                $number = $this->numberTyped()?->digits;
                // The tab of all and no filter: whatever hid the row does not any more.
                if (array_key_exists('all', $this->getCachedTabs())) {
                    $this->activeTab = 'all';
                    $this->updatedActiveTab();
                }
                $this->removeTableFilters();
                $this->searchForNumber($number);
            });
    }

    /** The same number with its mark: the row alone. */
    private function searchForNumber(?int $number): void
    {
        $this->tableSearch = '#'.$number;
        $this->updatedTableSearch();
    }

    protected function applyGlobalSearchToTableQuery(Builder $query): Builder
    {
        $usual = fn (Builder $usual): Builder => parent::applyGlobalSearchToTableQuery($usual);
        if ($this->numberTyped()?->marked === true) {
            return RowNumber::only($query, $this->rowTyped());
        }
        $rows = $this->rowsNamed();

        return match (true) {
            $rows === [] => $usual($query),
            // Without a mark a number of a row is digits; with one it is the letter of a unit, and names it alone.
            $this->numberTyped() === null => RowNumber::only($query, $rows[0]),
            default => RowNumber::beside($query, $rows, $usual),
        };
    }

    protected function applySortingToTableQuery(Builder $query): Builder
    {
        return parent::applySortingToTableQuery(RowNumber::first($query, $this->rowsNamed()));
    }

    /** The number of a row typed into the search, or null when it is something else. */
    private function numberTyped(): ?RowNumber
    {
        return RowNumber::read($this->getTableSearch());
    }

    /** The row that has the number typed. Read anew each time, as the unit is: a row's action may have just changed it. */
    private function rowTyped(): ?int
    {
        return $this->numberTyped()?->keyIn(static::getResource()::getModel());
    }

    /** The unit whose number is typed into the search. */
    private function unitSearched(): ?StockUnit
    {
        return UnitNumber::read($this->getTableSearch())?->unit();
    }

    /**
     * The rows to show first: the one that has the number, then the one the unit with this number is in.
     *
     * @return list<int>
     */
    private function rowsNamed(): array
    {
        $unit = $this->numberTyped()?->marked === true ? null : $this->unitSearched();

        return array_values(array_unique(array_filter([$this->rowTyped(), $unit === null ? null : $this->rowOfUnit($unit)])));
    }

    /** «#12» was typed, and no row of this list has that number. */
    private function numberMissing(): bool
    {
        return $this->numberTyped()?->marked === true && $this->rowTyped() === null;
    }

    /** Whether the row with the number typed is a unit, which is spoken of in the words of the stock. */
    private function listsUnits(): bool
    {
        return static::getResource()::getModel() === StockUnit::class;
    }

    /** The unit an empty list speaks of: its own row that is hidden, one it has no row for, or the one «#12» may have meant. */
    private function unitOfEmptyList(): ?StockUnit
    {
        $unit = $this->unitSearched();

        return match (true) {
            $unit === null => null,
            $this->numberMissing() => $this->unitInstead($unit) === null ? null : $unit,
            // A row of this list has the number itself: it is what is spoken of.
            ! $this->listsUnits() && $this->rowTyped() !== null => null,
            default => $this->tabOfUnit($unit) === null ? null : $unit,
        };
    }

    /**
     * The unit bare digits name when the list shows others that have the same digits and not the unit itself. A list that
     * has no row for it - a sale of a unit not sold - says so only when it is empty: 642 is a price there as well.
     */
    private function unitHiddenBesideOthers(): ?StockUnit
    {
        $unit = $this->unitSearched();
        $row = $unit === null || $this->numberTyped()?->marked === true ? null : $this->rowOfUnit($unit);

        return $row !== null && $this->hiddenBesideOthers($row) ? $unit : null;
    }

    /** The same for the row that has the number, in a list of something other than units. */
    private function rowHiddenBesideOthers(): bool
    {
        $row = $this->listsUnits() ? null : $this->rowTyped();

        return $row !== null && $this->hiddenBesideOthers($row);
    }

    private function hiddenBesideOthers(int $row): bool
    {
        return $this->getAllTableRecordsCount() > 0 && ! $this->shows($row);
    }

    private function shows(int $row): bool
    {
        return $this->getFilteredTableQuery()->whereKey($row)->exists();
    }

    /** Bare digits, and the row that has this number is the first of those shown. */
    private function rowStandsFirst(): bool
    {
        return $this->numberTyped()?->marked === false && ($row = $this->rowTyped()) !== null && $this->shows($row);
    }

    /** What an empty list says of a number; null when none was typed, or bare digits that are no row's number. */
    private function nothingFound(): ?string
    {
        $unit = $this->unitOfEmptyList();

        return match (true) {
            $this->numberMissing() => $this->numberWords()['none'],
            $unit !== null => $this->whereUnitIs($unit),
            $this->rowTyped() !== null => $this->whereRowIs(),
            default => null,
        };
    }

    private static function standing(StockUnit $unit): string
    {
        return implode(' · ', array_filter([$unit->product_title, StockUnitResource::standingOf($unit)]));
    }

    private function whereUnitIs(StockUnit $unit): string
    {
        if ($this->rowOfUnit($unit) === null) {
            return __('Единица :code не продана', ['code' => $unit->code]);
        }
        $tab = $this->tabOfUnit($unit);

        return in_array($this->activeTab, [$tab, 'all'], true) ? __('Единицу :code скрывает фильтр', ['code' => $unit->code])
            : __('Единица :code — на вкладке «:tab»', ['code' => $unit->code, 'tab' => $this->getCachedTabs()[$tab]->getLabel()]);
    }

    private function whereRowIs(): string
    {
        $all = $this->getCachedTabs()['all'] ?? null;

        return $all === null || $this->activeTab === 'all' ? __(':row есть, но не проходит через фильтр', ['row' => $this->numberWords()['row']])
            : __(':row — на вкладке «:tab»', ['row' => $this->numberWords()['row'], 'tab' => $all->getLabel()]);
    }

    /** @return array{row: string, none: string, only: string} the row by its number, that there is none, and the offer to show it alone */
    private function numberWords(): array
    {
        $number = ['number' => $this->numberTyped()?->digits];
        $model = static::getResource()::getModel();
        if (RowNumber::columnOf($model) === null) {
            return ['row' => '', 'none' => __('В этом списке у строк нет номеров'), 'only' => ''];
        }

        return match ($model) {
            Product::class => ['row' => __('Товар №:number', $number), 'none' => __('Товара №:number нет', $number),
                'only' => __('Товар №:number — показать только его', $number)],
            ProductDraft::class => ['row' => __('Черновик №:number', $number), 'none' => __('Черновика №:number нет', $number),
                'only' => __('Черновик №:number — показать только его', $number)],
            StockUnit::class => ['row' => __('Единица №:number', $number), 'none' => __('Единицы №:number нет', $number),
                'only' => __('Единица №:number — показать только её', $number)],
            Sale::class => ['row' => __('Продажа №:number', $number), 'none' => __('Продажи №:number нет', $number),
                'only' => __('Продажа №:number — показать только её', $number)],
            BuyoutRequest::class => ['row' => __('Заявка №:number', $number), 'none' => __('Заявки №:number нет', $number),
                'only' => __('Заявка №:number — показать только её', $number)],
            default => ['row' => __('Запись №:number', $number), 'none' => __('Записи №:number нет', $number),
                'only' => __('Запись №:number — показать только её', $number)],
        };
    }
}
