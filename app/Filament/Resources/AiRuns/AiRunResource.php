<?php

namespace App\Filament\Resources\AiRuns;

use App\Filament\Clusters\Journal;
use App\Filament\Resources\AiRuns\Pages\ListAiRuns;
use App\Filament\Resources\AiRuns\Pages\ViewAiRun;
use App\Filament\Resources\AiRuns\Schemas\AiRunInfolist;
use App\Filament\Resources\AiRuns\Tables\AiRunsTable;
use App\Filament\Resources\LocalizedResource as Resource;
use App\Models\AiRun;
use Filament\Schemas\Schema;
use Filament\Tables\Table;

class AiRunResource extends Resource
{
    protected static ?string $model = AiRun::class;

    protected static ?string $navigationLabel = 'AI-запуски';

    protected static ?string $modelLabel = 'запуск AI';

    protected static ?string $pluralModelLabel = 'запуски AI';

    protected static ?string $cluster = Journal::class;

    protected static ?int $navigationSort = 2;

    public static function infolist(Schema $schema): Schema
    {
        return AiRunInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AiRunsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAiRuns::route('/'),
            'view' => ViewAiRun::route('/{record}'),
        ];
    }
}
