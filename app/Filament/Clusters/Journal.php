<?php

namespace App\Filament\Clusters;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

/** What the bot received and did: Telegram, model runs and operations, attempts at sources. */
class Journal extends Section
{
    protected static ?string $slug = 'journal';

    protected static ?string $navigationLabel = 'Журнал';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?int $navigationSort = 7;
}
