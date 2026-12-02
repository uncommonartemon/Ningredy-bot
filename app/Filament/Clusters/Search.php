<?php

namespace App\Filament\Clusters;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

/** Where the bot looks for a product and its photographs: domains, recipes, brand catalogs, reference sites. */
class Search extends Section
{
    protected static ?string $slug = 'search';

    protected static ?string $navigationLabel = 'Поиск';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlass;

    protected static ?int $navigationSort = 6;
}
