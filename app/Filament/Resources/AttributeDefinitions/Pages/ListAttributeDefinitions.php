<?php

namespace App\Filament\Resources\AttributeDefinitions\Pages;

use App\Filament\Concerns\InteractsWithCatalogCleanup;
use App\Filament\Resources\AttributeDefinitions\AttributeDefinitionResource;
use App\Filament\Support\CharacteristicDictionaryActions;
use App\Models\AttributeDefinition;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListAttributeDefinitions extends ListRecords
{
    use InteractsWithCatalogCleanup;

    protected static string $resource = AttributeDefinitionResource::class;

    /** The dictionary by what is to be done with it: what the site filters by, what waits for a group, what nothing uses. */
    public function getTabs(): array
    {
        $count = fn (?callable $narrow = null): int => ($narrow ?? fn (Builder $query) => $query)(AttributeDefinition::query())->count();
        $ungrouped = fn (Builder $query): Builder => $query->whereNull('attribute_group_id');
        $unused = fn (Builder $query): Builder => $query->whereDoesntHave('values');

        return [
            'all' => Tab::make(__('Все'))->badge($count()),
            'filters' => Tab::make(__('В фильтрах'))->badge($count(fn (Builder $query): Builder => $query->where('is_filterable', true)))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('is_filterable', true)),
            'ungrouped' => Tab::make(__('Без группы'))->badge($count($ungrouped))->badgeColor('warning')->modifyQueryUsing($ungrouped),
            'unused' => Tab::make(__('Не используются'))->badge($count($unused))->badgeColor('gray')->modifyQueryUsing($unused),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make(), ...AttributeDefinitionResource::neighbourActions(), CharacteristicDictionaryActions::review(), $this->catalogCleanupAction('attributes')];
    }
}
