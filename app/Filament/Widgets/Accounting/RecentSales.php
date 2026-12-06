<?php

namespace App\Filament\Widgets\Accounting;

use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Schemas\SaleAction;
use App\Models\Sale;
use Filament\Support\Enums\FontFamily;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** The last deals: what went, to whom, for how much, and what it earned. */
class RecentSales extends TableWidget
{
    // Shown on the «Учёт» page only, not on the main dashboard.
    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Последние продажи'))
            ->description(__('Дописать покупателя, исправить цену или отменить продажу можно в «Продажах».'))
            ->query(Sale::query()->withMoney()->with('units')->latest('sold_at')->latest('id'))
            ->paginated([10, 25])->defaultPaginationPageOption(10)
            ->columns([
                TextColumn::make('sold_at')->label(__('Дата'))->date('d.m.Y'),
                TextColumn::make('code')->label(__('Номер'))->fontFamily(FontFamily::Mono)
                    ->url(fn (Sale $record): string => SaleResource::getUrl('index', ['search' => $record->code])),
                TextColumn::make('contents')->label(__('Что продано'))->state(fn (Sale $record): array => $record->contents())
                    ->listWithLineBreaks()->limitList(2)->wrap(),
                TextColumn::make('buyer_name')->label(__('Покупатель'))->placeholder('—'),
                TextColumn::make('payment_method')->label(__('Оплата'))->placeholder('—')
                    ->formatStateUsing(fn (?string $state): ?string => SaleAction::payments()[$state] ?? $state),
                TextColumn::make('total')->label(__('Сумма'))->numeric(decimalPlaces: 2)->alignEnd(),
                TextColumn::make('profit')->label(__('Прибыль'))->numeric(decimalPlaces: 2)->alignEnd()->placeholder('—')
                    ->color(fn (mixed $state): string => $state === null ? 'gray' : ((float) $state >= 0 ? 'success' : 'danger')),
            ]);
    }
}
