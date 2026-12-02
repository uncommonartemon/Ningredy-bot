<?php

namespace App\Filament\Clusters;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

/** What the shop has and what it paid: the units, the purchases, the books, the suppliers. */
class Stock extends Section
{
    protected static ?string $slug = 'stock';

    protected static ?string $navigationLabel = 'Склад';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?int $navigationSort = 3;
}
