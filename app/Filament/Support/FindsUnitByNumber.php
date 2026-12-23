<?php

namespace App\Filament\Support;

use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Models\StockUnit;
use App\Services\Catalog\UnitNumber;
use Closure;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * A list of the stock whose search takes a unit's number in any of its forms (decision of 2026-12-23): the units, the
 * purchases, the sales. A number with its mark answers with that row alone; bare digits keep the usual search and put
 * the row first. A unit that exists is never answered with «nothing found», nor with its neighbours alone: when a tab or
 * a filter hides it, the list says where it is and leads there - in place of the rows, or above those the digits found.
 */
trait FindsUnitByNumber
{
    /** The row of this list the unit is, or is in; null when the list has none. */
    abstract protected function rowOfUnit(StockUnit $unit): ?int;

    /** The tab that shows the unit. */
    abstract protected function tabOfUnit(StockUnit $unit): string;

    public function table(Table $table): Table
    {
        $missing = fn (): ?StockUnit => $this->unitSearched();
        $beside = fn (): ?StockUnit => $this->unitHiddenBesideOthers();

        return parent::table($table)
            ->description(fn (): ?string => ($unit = $beside()) === null ? null
                : $this->whereUnitIs($unit).' · '.implode(' · ', array_filter([$unit->product_title, StockUnitResource::standingOf($unit)])))
            ->headerActions([$this->showUnitAction('showHiddenUnit', $beside)->link()])
            ->emptyStateHeading(fn (): ?string => ($unit = $missing()) === null ? null : $this->whereUnitIs($unit))
            ->emptyStateDescription(fn (): ?string => ($unit = $missing()) === null ? null
                : implode(' · ', array_filter([$unit->product_title, StockUnitResource::standingOf($unit)])))
            ->emptyStateActions([$this->showUnitAction('showUnit', $missing)]);
    }

    /** @param  Closure(): ?StockUnit  $found  the unit to lead to, when there is one */
    private function showUnitAction(string $name, Closure $found): Action
    {
        return Action::make($name)->icon(Heroicon::OutlinedArrowRight)
            ->label(fn (): string => ($unit = $found()) !== null && $this->rowOfUnit($unit) === null
                ? __('Открыть в «Единицах склада»') : __('Показать единицу'))
            ->visible(fn (): bool => $found() !== null)
            ->url(function () use ($found): ?string {
                $unit = $found();

                return match (true) {
                    $unit === null => null,
                    $this->rowOfUnit($unit) === null => StockUnitResource::getGlobalSearchResultUrl($unit),
                    // An address of its own: the filters that may hide the unit are not in it.
                    default => static::getResource()::getUrl('index', ['tab' => $this->tabOfUnit($unit), 'search' => $unit->code]),
                };
            });
    }

    protected function applyGlobalSearchToTableQuery(Builder $query): Builder
    {
        $row = ($unit = $this->unitSearched()) === null ? null : $this->rowOfUnit($unit);

        return $row === null ? parent::applyGlobalSearchToTableQuery($query)
            : UnitNumber::read($this->getTableSearch())->narrow($query, $row, fn (Builder $usual): Builder => parent::applyGlobalSearchToTableQuery($usual));
    }

    protected function applySortingToTableQuery(Builder $query): Builder
    {
        $row = ($unit = $this->unitSearched()) === null ? null : $this->rowOfUnit($unit);

        return parent::applySortingToTableQuery($row === null ? $query : UnitNumber::first($query, $row));
    }

    /** The unit whose number is typed into the search. Read anew each time: a row's action may have just changed it. */
    private function unitSearched(): ?StockUnit
    {
        return UnitNumber::read($this->getTableSearch())?->unit();
    }

    /**
     * The unit bare digits name when the list shows others that have the same digits and not the unit itself. A list that
     * has no row for it - a sale of a unit not sold - says so only when it is empty: 642 is a price there as well.
     */
    private function unitHiddenBesideOthers(): ?StockUnit
    {
        $unit = $this->unitSearched();
        $row = $unit === null ? null : $this->rowOfUnit($unit);

        return $row === null || $this->getAllTableRecordsCount() === 0 || $this->getFilteredTableQuery()->whereKey($row)->exists() ? null : $unit;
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
}
