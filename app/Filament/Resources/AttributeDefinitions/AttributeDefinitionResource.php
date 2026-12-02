<?php

namespace App\Filament\Resources\AttributeDefinitions;

use App\Filament\Resources\AttributeDefinitions\Pages\CreateAttributeDefinition;
use App\Filament\Resources\AttributeDefinitions\Pages\EditAttributeDefinition;
use App\Filament\Resources\AttributeDefinitions\Pages\ListAttributeDefinitions;
use App\Filament\Resources\AttributeDefinitions\Schemas\AttributeDefinitionForm;
use App\Filament\Resources\AttributeDefinitions\Tables\AttributeDefinitionsTable;
use App\Filament\Resources\AttributeGroups\AttributeGroupResource;
use App\Filament\Resources\LocalizedResource as Resource;
use App\Filament\Support\LocalizedName;
use App\Filament\Support\NameSearch;
use App\Models\AttributeDefinition;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class AttributeDefinitionResource extends Resource
{
    protected static ?string $model = AttributeDefinition::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedListBullet;

    // One word for one thing (decision of 2026-12-02): the menu said «Атрибуты», every form and button «характеристики».
    protected static ?string $navigationLabel = 'Характеристики';

    protected static ?string $modelLabel = 'характеристика';

    protected static ?string $pluralModelLabel = 'характеристики';

    protected static string|UnitEnum|null $navigationGroup = 'Каталог';

    protected static ?int $navigationSort = 3;

    /** Opened from this list by a button, not from the menu. */
    protected static array $holds = [AttributeGroupResource::class];

    protected static ?string $recordTitleAttribute = 'label';

    protected static ?int $globalSearchSort = 6;

    /** In the search above the page a characteristic is found as in its own list: by any of its names. */
    protected static function applyGlobalSearchAttributeConstraints(Builder $query, string $search): void
    {
        NameSearch::apply($query, $search, AttributeDefinitionsTable::names(...), ['group']);
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter([
            __('Ключ') => $record->key,
            __('catalog-groups.group') => LocalizedName::of($record->group),
        ], fn (?string $detail): bool => filled($detail));
    }

    public static function form(Schema $schema): Schema
    {
        return AttributeDefinitionForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AttributeDefinitionsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAttributeDefinitions::route('/'),
            'create' => CreateAttributeDefinition::route('/create'),
            'edit' => EditAttributeDefinition::route('/{record}/edit'),
        ];
    }
}
