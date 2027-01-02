<?php

namespace App\Filament\Schemas;

use App\Filament\Resources\Products\ProductResource;
use App\Filament\Support\NoticeLines;
use App\Models\Product;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Two different ways out of the shop's window (operator's decision, 2026-11-11). Taken off sale, a product sleeps:
 * the storefront no longer shows it and nothing of it is lost, because the same product comes
 * in again. Deleting is for a card that was a mistake, and it says so before it happens.
 */
final class ProductSaleActions
{
    public static function takeOff(): Action
    {
        return Action::make('takeOffSale')
            ->label(__('Снять с продажи'))
            ->icon(Heroicon::OutlinedEyeSlash)
            ->color('gray')
            ->authorize(fn (Product $record): bool => ProductResource::canEdit($record))
            ->visible(fn (Product $record): bool => $record->isOnSale())
            ->action(function (Product $record, Action $action): void {
                $record->takeOffSale();
                $action->success();
            })
            ->successNotificationTitle(__('Товар снят с продажи: на сайте его нет, карточка сохранена'));
    }

    /** The product put back on sale, and the report of it: the page's button and the notice of units that came say the same. */
    public static function putBack(Product $product): Notification
    {
        $product->putBackOnSale();

        return Notification::make()->success()->title(__('Товар снова в продаже'))
            ->body(NoticeLines::body([self::waitsForUnits([$product->getKey()])]));
    }

    /**
     * Back on sale is not yet on the site while there are no units (decision of 2026-12-23): the report says so, or
     * null when none of the products waits for units alone.
     *
     * @param  list<int>  $productIds
     */
    public static function waitsForUnits(array $productIds): ?string
    {
        $waiting = Product::query()->whereIntegerInRaw('id', $productIds)->waitingForUnits()
            ->whereDoesntHave('variants', fn (Builder $variant): Builder => $variant->where('quantity', '>', 0))->count();

        return match (true) {
            $waiting === 0 => null,
            count($productIds) === 1 => __('Штук в наличии нет: на сайт он вернётся сам, когда они придут.'),
            default => __('Без штук в наличии: :count — на сайт вернутся сами, когда придут штуки.', ['count' => $waiting]),
        };
    }

    public static function delete(DeleteAction $action): DeleteAction
    {
        return $action
            ->modalHeading(__('Удалить товар навсегда?'))
            ->modalDescription(__('Удалятся карточка, конфигурации, характеристики и фото. Продажи останутся в учёте. Если такой товар может появиться снова, лучше снять его с продажи: карточка сохранится и не придётся искать заново.'))
            ->modalSubmitActionLabel(__('Удалить навсегда'));
    }

    /**
     * For a selection. A sold-out product needs none of this: it leaves the site and returns by itself (decision of
     * 2026-12-23). The other things done to a selection of products stand in the same menu.
     *
     * @param  list<BulkAction>  $more
     */
    public static function bulk(array $more = []): BulkActionGroup
    {
        return BulkActionGroup::make([
            BulkAction::make('takeOffSale')
                ->label(__('Снять с продажи'))
                ->icon(Heroicon::OutlinedEyeSlash)
                ->action(fn (Collection $records) => $records->each(fn (Product $product) => $product->takeOffSale()))
                ->deselectRecordsAfterCompletion()
                ->successNotificationTitle(__('Товары сняты с продажи: карточки сохранены')),
            BulkAction::make('putBackOnSale')
                ->label(__('Вернуть в продажу'))
                ->icon(Heroicon::OutlinedEye)
                ->action(function (Collection $records, BulkAction $action): void {
                    $records->each(fn (Product $product) => $product->putBackOnSale());
                    $action->successNotification(fn (Notification $notification): Notification => $notification
                        ->body(NoticeLines::body([self::waitsForUnits($records->modelKeys())])));
                })
                ->deselectRecordsAfterCompletion()
                ->successNotificationTitle(__('Товары снова в продаже')),
            ...$more,
        ]);
    }
}
