<?php

namespace App\Filament\Support;

use App\Models\Product;
use App\Services\Catalog\SiteChange;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

/**
 * The line a report of a sale, a write-off, a purchase or a typed quantity gets when it took a product off the site or
 * brought it back (decision of 2026-12-23), or when units came to a product taken off sale, with the button that puts it
 * back (decision of 2026-12-30). One product is not named, the report is about it; of several, each is.
 */
final class SiteNotice
{
    /** More titles than this do not fit a notification: the rest are counted. */
    private const int NAMED = 3;

    /** What the button of a notice tells the page (`PutsBackOnSale`). */
    public const string PUT_BACK = 'put-back-on-sale';

    /** @return list<string> */
    public static function lines(SiteChange $change): array
    {
        ['left' => $left, 'back' => $back, 'asleep' => $asleep] = $change->now();
        if ($change->aboutOne()) {
            return array_values(array_filter([
                $left === [] ? null : __('Товар ушёл с сайта: нет в наличии.'),
                $back === [] ? null : __('Товар снова на сайте.'),
                $asleep === [] ? null : __('Товар снят с продажи: на сайте его нет.'),
            ]));
        }

        return array_values(array_filter([
            $left === [] ? null : __('Ушли с сайта, нет в наличии: :products.', ['products' => self::named($left)]),
            $back === [] ? null : __('Снова на сайте: :products.', ['products' => self::named($back)]),
            $asleep === [] ? null : __('Сняты с продажи, на сайте их нет: :products.', ['products' => self::named($asleep)]),
        ]));
    }

    /**
     * Said in the window of an action that adds units, before it runs: they do not wake a product taken off sale, so the
     * site is not promised (decision of 2026-12-30). Null when all the products are on sale.
     *
     * @param  iterable<?Product>  $products  whose units they are
     */
    public static function offSale(iterable $products): ?string
    {
        $products = collect($products)->filter()->unique('id');
        $asleep = $products->reject(fn (Product $product): bool => $product->isOnSale());

        return match (true) {
            $asleep->isEmpty() => null,
            $products->count() === 1 => __('Товар снят с продажи: на сайте штуки не появятся, пока его не вернут в продажу.'),
            default => __('Сняты с продажи, на сайте их штуки не появятся: :products.', ['products' => self::named($asleep->pluck('title', 'id')->all())]),
        };
    }

    /**
     * For an action that reports with Filament's own notification: the line is added to it.
     *
     * @template TAction of Action
     *
     * @param  TAction  $action
     * @param  Closure  $watch  gives the `SiteChange`, asked before the action runs; it takes what an action's closure takes
     * @return TAction
     */
    public static function on(Action $action, Closure $watch): Action
    {
        $change = null;

        return $action
            ->before(function (Action $action) use ($watch, &$change): void {
                $change = $action->evaluate($watch);
            })
            ->successNotification(function (Notification $notification) use (&$change): Notification {
                return $change === null ? $notification : self::onto($notification, $change);
            });
    }

    public static function onto(Notification $notification, SiteChange $change): Notification
    {
        $lines = self::lines($change);

        return $lines === [] ? $notification : $notification->body(NoticeLines::body($lines))->actions(self::actions($change));
    }

    /**
     * «Вернуть в продажу» for the one product that got units while off sale. A notification runs no code of its own: the
     * button tells the page it stands on, and the page does it (`PutsBackOnSale`). Several products are put back in their list.
     *
     * @return list<Action>
     */
    public static function actions(SiteChange $change): array
    {
        $asleep = array_keys($change->now()['asleep']);

        return count($asleep) !== 1 ? [] : [Action::make('putBackOnSale')->label(__('Вернуть в продажу'))
            ->dispatch(self::PUT_BACK, ['product' => $asleep[0]])->close()];
    }

    /** @param  array<int, string>  $titles */
    private static function named(array $titles): string
    {
        $rest = count($titles) - self::NAMED;

        return implode(', ', array_slice($titles, 0, self::NAMED)).($rest > 0 ? ' '.__('и ещё :count', ['count' => $rest]) : '');
    }
}
