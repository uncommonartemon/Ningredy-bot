<?php

namespace App\Filament\Clusters;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

/** What a card is made of: categories, brands, characteristics and their groups. */
class Catalog extends Section
{
    protected static ?string $slug = 'catalog';

    protected static ?string $navigationLabel = 'Каталог';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static ?int $navigationSort = 5;
}
