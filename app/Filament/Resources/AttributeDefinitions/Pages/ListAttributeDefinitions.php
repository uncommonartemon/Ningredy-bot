<?php

namespace App\Filament\Resources\AttributeDefinitions\Pages;

use App\Filament\Concerns\InteractsWithCatalogCleanup;
use App\Filament\Resources\AttributeDefinitions\AttributeDefinitionResource;
use App\Filament\Resources\NumberedList as ListRecords;
use App\Filament\Support\CharacteristicDictionaryActions;
use App\Filament\Support\ValuesPassActions;
use App\Models\AttributeDefinition;
use App\Services\Catalog\ValuesPass;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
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

    /** The windows that take the place of «Свести значения» as the pass goes on (`ValuesPassActions`). */
    public function valuesRunningAction(): Action
    {
        return ValuesPassActions::running();
    }

    public function valuesFoundAction(): Action
    {
        return ValuesPassActions::found();
    }

    /** Asked by the open window of a running pass every few seconds: once the pass is over, the window shows what came of it. */
    public function valuesPassMoved(): void
    {
        if ($this->getMountedAction()?->getName() === 'valuesRunning' && app(ValuesPass::class)->running() === null) {
            $this->replaceMountedAction('fileValues');
        }
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make(), CharacteristicDictionaryActions::review(), ValuesPassActions::button(), $this->catalogCleanupAction('attributes')];
    }
}
