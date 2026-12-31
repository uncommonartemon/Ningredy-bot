<?php

namespace App\Filament\Resources;

use App\Filament\Support\LocalizedName;
use App\Services\Catalog\RowNumber;
use Filament\Resources\Resource;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use UnitEnum;

abstract class LocalizedResource extends Resource
{
    public static function getNavigationLabel(): string
    {
        return __(parent::getNavigationLabel());
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        $group = parent::getNavigationGroup();

        return is_string($group) ? __($group) : $group;
    }

    /** «Единицы склада», not «Единицы Склада»: the first letter only, as the language writes a title. */
    public static function getTitleCaseModelLabel(): string
    {
        return Str::ucfirst(static::getModelLabel());
    }

    public static function getTitleCasePluralModelLabel(): string
    {
        return Str::ucfirst(static::getPluralModelLabel());
    }

    public static function getModelLabel(): string
    {
        return __(parent::getModelLabel());
    }

    public static function getPluralModelLabel(): string
    {
        return __(parent::getPluralModelLabel());
    }

    /** In the search above the page a kind of record shows a short list: the right one is among the first, or the words are too few. */
    public static function getGlobalSearchResultsLimit(): int
    {
        return 8;
    }

    /**
     * In the search above every page a number means what it means in the kind's own list (decision of 2026-12-30): «#12» and
     * «№12» are the one row with that number, a kind without numbers has none, and bare digits put the row first.
     */
    protected static function applyGlobalSearchAttributeConstraints(Builder $query, string $search): void
    {
        RowNumber::search($query, $search, fn (Builder $usual) => static::applyGlobalSearchWords($usual, $search));
    }

    /** The kind's own search by words. */
    protected static function applyGlobalSearchWords(Builder $query, string $search): void
    {
        parent::applyGlobalSearchAttributeConstraints($query, $search);
    }

    /** A category, a group or a characteristic is titled by its name in the interface language. */
    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        return LocalizedName::of($record) ?? parent::getRecordTitle($record);
    }
}
