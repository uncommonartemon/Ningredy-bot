<?php

namespace App\Filament\Resources\BuyoutRequests\Pages;

use App\Filament\Resources\BuyoutRequests\BuyoutRequestResource;
use App\Models\BuyoutRequest;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListBuyoutRequests extends ListRecords
{
    protected static string $resource = BuyoutRequestResource::class;

    public function getSubheading(): ?string
    {
        return __('Техника, которую люди предлагают магазину со страницы выкупа.');
    }

    public function getTabs(): array
    {
        $counts = BuyoutRequest::query()->toBase()->selectRaw('status, count(*) as requests')->groupBy('status')->pluck('requests', 'status');
        $tab = fn (string $label, string $status): Tab => Tab::make($label)->badge((int) ($counts[$status] ?? 0))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', $status));

        return [
            'new' => $tab(__('Новые'), BuyoutRequest::NEW),
            'offered' => $tab(__('Цена предложена'), BuyoutRequest::OFFERED),
            'bought' => $tab(__('Выкуплено'), BuyoutRequest::BOUGHT),
            'declined' => $tab(__('Отказ'), BuyoutRequest::DECLINED),
            'all' => Tab::make(__('Все'))->badge((int) $counts->sum()),
        ];
    }
}
