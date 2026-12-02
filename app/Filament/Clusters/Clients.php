<?php

namespace App\Filament\Clusters;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

/** Who buys at a price of their own: the customers and their groups. */
class Clients extends Section
{
    protected static ?string $slug = 'clients';

    protected static ?string $navigationLabel = 'Клиенты';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?int $navigationSort = 4;
}
