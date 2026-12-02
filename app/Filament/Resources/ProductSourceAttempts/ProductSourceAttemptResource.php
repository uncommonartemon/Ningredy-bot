<?php

namespace App\Filament\Resources\ProductSourceAttempts;

use App\Filament\Clusters\Journal;
use App\Filament\Resources\LocalizedResource as Resource;
use App\Filament\Resources\ProductSourceAttempts\Pages\ListProductSourceAttempts;
use App\Filament\Resources\ProductSourceAttempts\Pages\ViewProductSourceAttempt;
use App\Filament\Resources\ProductSourceAttempts\Schemas\ProductSourceAttemptInfolist;
use App\Filament\Resources\ProductSourceAttempts\Tables\ProductSourceAttemptsTable;
use App\Models\ProductSourceAttempt;
use Filament\Schemas\Schema;
use Filament\Tables\Table;

class ProductSourceAttemptResource extends Resource
{
    protected static ?string $model = ProductSourceAttempt::class;

    protected static ?string $navigationLabel = 'Попытки источников';

    protected static ?string $modelLabel = 'попытка источника';

    protected static ?string $pluralModelLabel = 'попытки источников';

    protected static ?string $cluster = Journal::class;

    protected static ?int $navigationSort = 4;

    public static function infolist(Schema $schema): Schema
    {
        return ProductSourceAttemptInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ProductSourceAttemptsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProductSourceAttempts::route('/'),
            'view' => ViewProductSourceAttempt::route('/{record}'),
        ];
    }
}
