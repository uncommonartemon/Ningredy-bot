<?php

namespace App\Filament\Resources;

use App\Filament\Support\FindsRowByNumber;
use Filament\Resources\Pages\ListRecords;

/** The list of a resource. Its search reads the number of a row the same way in every list (decision of 2026-12-30). */
abstract class NumberedList extends ListRecords
{
    use FindsRowByNumber;
}
