<?php

namespace App\Filament\Resources\AttributeDefinitions\Tables;

use App\Filament\Schemas\RelatedCatalogForms;
use App\Filament\Support\CharacteristicDictionaryActions;
use App\Filament\Support\LocalizedName;
use App\Filament\Support\NameSearch;
use App\Models\AttributeDefinition;
use App\Models\AttributeGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class AttributeDefinitionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('group')->withCount('values'))
            // By every name a characteristic has: its key, its name in each language, its other names and its group.
            ->searchable()
            ->searchUsing(fn (Builder $query, string $search): Builder => NameSearch::apply($query, $search, self::names(...), ['group']))
            ->searchPlaceholder(__('Название на любом языке, ключ, группа'))
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('id')->label('#')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('key')->label(__('Ключ'))->sortable(),
                TextColumn::make('label')->label(__('Название'))->sortable()
                    ->formatStateUsing(fn (AttributeDefinition $record): string => (string) LocalizedName::of($record))
                    ->description(fn (AttributeDefinition $record): ?string => $record->aliases ? __('также: :names', ['names' => implode(', ', $record->aliases)]) : null),
                TextColumn::make('group.name')->label(__('catalog-groups.group'))->badge()->sortable()
                    ->formatStateUsing(LocalizedName::ofRelation('group'))->placeholder(__('catalog-groups.ungrouped')),
                TextColumn::make('data_type')->label(__('Тип'))->badge()
                    ->formatStateUsing(fn (string $state): string => RelatedCatalogForms::dataTypes()[$state] ?? $state),
                TextColumn::make('default_unit')->label(__('Единица'))->placeholder('—'),
                IconColumn::make('is_filterable')->label(__('Фильтр'))->boolean(),
                IconColumn::make('is_variant')->label('SKU')->boolean(),
                TextColumn::make('values_count')->label(__('Использований'))->badge()->sortable(),
                TextColumn::make('sort_order')->label(__('Порядок'))->sortable(),
                TextColumn::make('created_at')->label(__('Создан'))->dateTime('d.m.Y H:i')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('attribute_group_id')->label(__('catalog-groups.group'))->relationship('group', 'name')
                    ->getOptionLabelFromRecordUsing(fn (AttributeGroup $record): string => (string) LocalizedName::of($record))->searchable()->preload(),
                SelectFilter::make('data_type')->label(__('Тип'))->options(fn (): array => RelatedCatalogForms::dataTypes()),
            ])
            ->groups([Group::make('group.name')->label(__('catalog-groups.group'))->collapsible()
                ->getTitleFromRecordUsing(fn (AttributeDefinition $record): string => LocalizedName::of($record->group) ?? __('catalog-groups.ungrouped'))])
            ->recordActions([
                EditAction::make(),
                CharacteristicDictionaryActions::merge(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkAction::make('assignGroup')->label(__('catalog-groups.assign'))->icon('heroicon-o-rectangle-group')
                    ->schema([RelatedCatalogForms::attributeGroupSelect()->helperText(__('catalog-groups.bulk_help'))])
                    ->action(function (Collection $records, array $data): void {
                        DB::transaction(function () use ($records, $data): void {
                            foreach ($records as $record) {
                                $record->update(['attribute_group_id' => $data['attribute_group_id'] ?? null]);
                            }
                        });
                    })->deselectRecordsAfterCompletion(),
            ]);
    }

    /**
     * Every name a characteristic can be looked for by.
     *
     * @return list<string|null>
     */
    public static function names(AttributeDefinition $definition): array
    {
        return [
            $definition->key, $definition->label, ...NameSearch::translated($definition->aliases), ...NameSearch::translated($definition->translations),
            $definition->group?->name, ...NameSearch::translated($definition->group?->translations),
        ];
    }
}
