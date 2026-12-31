<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\ProductDrafts\ProductDraftResource;
use App\Filament\Support\DraftSearchResult;
use App\Filament\Support\FindsRowByNumber;
use App\Models\ProductDraft;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class RecentSearchesWidget extends TableWidget
{
    // The search reads the number of a draft as the list of drafts does (decision of 2026-12-30).
    use FindsRowByNumber {
        table as private readingNumbers;
    }

    protected static ?string $heading = 'Последние карточки';

    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $this->readingNumbers($table
            ->heading(__('Последние карточки'))
            ->description(__('Созданные черновики. Запросы, завершившиеся до создания карточки, доступны в журнале Telegram.'))
            ->query(DraftSearchResult::withSummary(ProductDraft::query())->with('aiRun'))
            // Not in the query itself: a row named by its number stands above this order.
            ->defaultSort('id', 'desc')
            ->columns([
                // What a draft is found by stands in its row, as in the list of drafts.
                TextColumn::make('id')->label('#')->sortable(),
                TextColumn::make('title')->label(__('Запрос'))->searchable()->wrap()->limit(50),
                DraftSearchResult::column(),
                TextColumn::make('gallery_status')
                    ->label(__('Галерея'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'complete' => __('Полная'),
                        'partial' => __('Частичная'),
                        'missing' => __('Не найдена'),
                        default => __('Ожидание'),
                    })
                    ->color(fn (?string $state): string => match ($state) {
                        'complete' => 'success',
                        'partial' => 'warning',
                        'missing' => 'danger',
                        default => 'gray',
                    }),
                DraftSearchResult::photosColumn(),
                TextColumn::make('primary_source_url')
                    ->label(__('Источник'))
                    ->formatStateUsing(fn (?string $state): string => $state ? (parse_url($state, PHP_URL_HOST) ?: $state) : '—'),
                TextColumn::make('cost')
                    ->label(__('Стоимость'))
                    ->state(fn (ProductDraft $record): ?string => self::cost($record))
                    ->placeholder('—'),
                TextColumn::make('created_at')->label(__('Время'))->since()->sortable(),
            ])
            ->recordActions([
                ViewAction::make()
                    ->url(fn (ProductDraft $record): string => ProductDraftResource::getUrl('view', ['record' => $record])),
            ]));
    }

    /** Whose rows these are: the reader of numbers asks. */
    protected static function getResource(): string
    {
        return ProductDraftResource::class;
    }

    /** @return array<string, never> a widget has no tabs a row could be behind */
    protected function getCachedTabs(): array
    {
        return [];
    }

    private static function cost(ProductDraft $record): ?string
    {
        $usage = $record->aiRun?->usage;

        if (! is_array($usage)) {
            return null;
        }

        $cost = $usage['cost_usd'] ?? $usage['total_cost_usd'] ?? null;
        $tokens = $usage['total_tokens'] ?? $usage['tokens'] ?? null;

        if ($cost === null && $tokens === null) {
            return null;
        }

        return trim(
            ($tokens !== null ? $tokens.__(' ток.') : '').
            ($cost !== null ? ' (~$'.number_format((float) $cost, 3).')' : '')
        );
    }
}
