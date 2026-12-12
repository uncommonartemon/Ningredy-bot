<?php

namespace App\Filament\Schemas;

use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Callout;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;

/**
 * The mark «ждёт решения» (decision of 2026-12-12): a reminder the operator leaves for themselves on a product - a
 * count that did not match, a price to think over - with a line about what is to be decided. The product then
 * stands in a tab of its own in the list of products until the mark is taken off. One definition for the list's
 * row, a selection, the product's page and its plate; the storefront never reads the mark.
 */
final class ProductAttentionActions
{
    /**
     * Sets the mark with its note; on a product marked already the same window changes the note. The button is
     * named as the tab its product goes to: a longer name is cut in a row's menu.
     */
    public static function mark(): Action
    {
        return Action::make('markAttention')
            ->label(fn (Product $record): string => $record->attention_at === null ? __('Ждёт решения') : __('Изменить заметку'))
            ->icon(Heroicon::OutlinedFlag)
            ->color('gray')
            ->authorize(fn (Product $record): bool => ProductResource::canEdit($record))
            ->modalHeading(fn (Product $record): string => $record->attention_at === null ? __('Отметить: ждёт решения') : __('Изменить заметку'))
            ->modalDescription(__('Напоминание для себя: товар будет во вкладке «Ждут решения» списка товаров, пока отметку не снимут. На сайте этого не видно.'))
            ->modalWidth(Width::Large)
            ->schema([self::note()])
            ->fillForm(fn (Product $record): array => ['note' => $record->attention_note])
            ->modalSubmitActionLabel(fn (Product $record): string => $record->attention_at === null ? __('Отметить') : __('Сохранить'))
            ->action(function (Product $record, array $data, Action $action): void {
                $record->markForAttention($data['note'] ?? null);
                $action->success();
            })
            ->successNotificationTitle(__('Отмечено: товар ждёт решения'));
    }

    /** The decision is made. A note is what somebody counted or found out, so the window names it before it goes. */
    public static function clear(): Action
    {
        return Action::make('clearAttention')
            ->label(__('Снять отметку'))
            ->icon(Heroicon::OutlinedCheck)
            ->color('gray')
            ->authorize(fn (Product $record): bool => ProductResource::canEdit($record))
            ->visible(fn (Product $record): bool => $record->attention_at !== null)
            ->requiresConfirmation()
            ->modalHeading(__('Снять отметку?'))
            ->modalDescription(fn (Product $record): string => __('Товар уйдёт из «Ждут решения», заметка удалится: «:note»', ['note' => (string) $record->attention_note]))
            ->modalSubmitActionLabel(__('Снять отметку'))
            // Nothing to lose without a note: the mark goes at once.
            ->modalHidden(fn (Product $record): bool => blank($record->attention_note))
            ->action(function (Product $record, Action $action): void {
                $record->clearAttention();
                $action->success();
            })
            ->successNotificationTitle(__('Отметка снята'));
    }

    /**
     * For a selection: after a count, everything that did not match is marked at once.
     *
     * @return list<BulkAction>
     */
    public static function bulk(): array
    {
        return [
            BulkAction::make('markAttention')
                ->label(__('Ждут решения'))
                ->icon(Heroicon::OutlinedFlag)
                ->modalHeading(__('Отметить: ждут решения'))
                ->modalDescription(__('Одна заметка на все выбранные товары. У товара со своей заметкой останется своя.'))
                ->modalWidth(Width::Large)
                ->schema([self::note()])
                ->modalSubmitActionLabel(__('Отметить'))
                ->action(fn (Collection $records, array $data) => $records->each(fn (Product $product) => $product
                    ->markForAttention(filled($product->attention_note) ? $product->attention_note : ($data['note'] ?? null))))
                ->deselectRecordsAfterCompletion()
                ->successNotificationTitle(__('Отмечено: товары ждут решения')),
            BulkAction::make('clearAttention')
                ->label(__('Снять отметку'))
                ->icon(Heroicon::OutlinedCheck)
                ->requiresConfirmation()
                ->modalHeading(__('Снять отметку с выбранных товаров?'))
                ->modalDescription(__('Товары уйдут из «Ждут решения», их заметки удалятся.'))
                ->modalSubmitActionLabel(__('Снять отметку'))
                ->action(fn (Collection $records) => $records->each(fn (Product $product) => $product->clearAttention()))
                ->deselectRecordsAfterCompletion()
                ->successNotificationTitle(__('Отметка снята')),
        ];
    }

    /** The plate at the top of a marked product's page: since when it waits, for what, and the two ways on. */
    public static function plate(): Callout
    {
        return Callout::make(fn (?Product $record): string => self::since($record))
            ->description(fn (?Product $record): ?string => $record?->attention_note)
            ->warning()
            ->icon(Heroicon::OutlinedFlag)
            ->visible(fn (?Product $record): bool => $record?->attention_at !== null)
            // Named by itself: its two links are found whatever the language of the heading.
            ->key('attentionPlate')
            ->actions([self::mark(), self::clear()])
            ->columnSpanFull();
    }

    /** «Ждёт решения с 12.12.2026» - the line of the plate and of the list's row. */
    public static function since(?Product $product): string
    {
        return __('Ждёт решения с :date', ['date' => $product?->attention_at?->format('d.m.Y') ?? '']);
    }

    private static function note(): Textarea
    {
        return Textarea::make('note')
            ->label(__('Что решить'))
            ->placeholder(__('Например: по системе 4 шт., нашёл 2'))
            ->rows(3)
            ->maxLength(1000)
            ->autofocus();
    }
}
