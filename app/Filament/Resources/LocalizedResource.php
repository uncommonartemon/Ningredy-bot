<?php

namespace App\Filament\Resources;

use App\Filament\Support\LocalizedName;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use UnitEnum;

abstract class LocalizedResource extends Resource
{
    /**
     * Lists that belong to this one and are opened from it by a button, not from the menu
     * (decision of 2026-12-02): the groups of characteristics from the characteristics, the
     * suppliers from the purchases. The menu keeps what is opened every day; a list a person
     * visits to set something up once is one press further.
     *
     * @var list<class-string<self>>
     */
    protected static array $holds = [];

    /** @return list<class-string<self>> */
    public static function holds(): array
    {
        return static::$holds;
    }

    /** The list this one is opened from, when there is one. */
    public static function holder(): ?string
    {
        foreach (Filament::getResources() as $resource) {
            if (is_subclass_of($resource, self::class) && in_array(static::class, $resource::holds(), true)) {
                return $resource;
            }
        }

        return null;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return parent::shouldRegisterNavigation() && static::holder() === null;
    }

    /** On the page of a held list the menu still shows where the person is: its holder stays lit. */
    public static function getNavigationItemActiveRoutePattern(): string|array
    {
        return [
            static::getRouteBaseName().'.*',
            ...array_map(fn (string $held): string => $held::getRouteBaseName().'.*', static::holds()),
        ];
    }

    /**
     * The way between a list and the lists it holds, for the top of either page: from the holder
     * a button to each held list, from a held list a button back.
     *
     * @return list<Action>
     */
    public static function neighbourActions(): array
    {
        $to = fn (string $resource): Action => Action::make('open_'.class_basename($resource))
            ->label($resource::getNavigationLabel())
            ->icon($resource::getNavigationIcon())
            ->color('gray')
            ->url($resource::getUrl());

        return array_map($to, array_values(array_filter([static::holder(), ...static::holds()])));
    }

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

    /** A category, a group or a characteristic is titled by its name in the interface language. */
    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        return LocalizedName::of($record) ?? parent::getRecordTitle($record);
    }
}
