<?php

namespace App\Filament\Resources\AiOperations;

use App\Filament\Clusters\Journal;
use App\Filament\Resources\AiOperations\Pages\ListAiOperations;
use App\Filament\Resources\AiOperations\Pages\ViewAiOperation;
use App\Filament\Resources\AiOperations\Schemas\AiOperationInfolist;
use App\Filament\Resources\AiOperations\Tables\AiOperationsTable;
use App\Filament\Resources\LocalizedResource as Resource;
use App\Models\AiOperation;
use Filament\Schemas\Schema;
use Filament\Tables\Table;

class AiOperationResource extends Resource
{
    protected static ?string $model = AiOperation::class;

    protected static ?string $navigationLabel = 'AI-операции';

    protected static ?string $modelLabel = 'AI-операция';

    protected static ?string $pluralModelLabel = 'AI-операции';

    protected static ?string $cluster = Journal::class;

    protected static ?int $navigationSort = 3;

    public static function infolist(Schema $schema): Schema
    {
        return AiOperationInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AiOperationsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAiOperations::route('/'),
            'view' => ViewAiOperation::route('/{record}'),
        ];
    }
}
