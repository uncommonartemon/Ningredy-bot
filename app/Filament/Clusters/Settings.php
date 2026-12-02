<?php

namespace App\Filament\Clusters;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

/** How the installation is set up, and the two service pages for its data. */
class Settings extends Section
{
    protected static ?string $slug = 'settings';

    protected static ?string $navigationLabel = 'Настройки';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 8;
}
