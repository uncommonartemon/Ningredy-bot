<?php

namespace App\Filament\Support;

use App\Services\Catalog\SiteChange;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

/**
 * The line a report of a sale, a write-off, a purchase or a typed quantity gets when it took a product off the site or
 * brought it back (decision of 2026-12-23). One product is not named, the report is about it; of several, each is.
 */
final class SiteNotice
{
    /** More titles than this do not fit a notification: the rest are counted. */
    private const int NAMED = 3;

    /** @return list<string> */
    public static function lines(SiteChange $change): array
    {
        ['left' => $left, 'back' => $back] = $change->now();
        if ($change->aboutOne()) {
            return array_values(array_filter([
                $left === [] ? null : __('Товар ушёл с сайта: нет в наличии.'),
                $back === [] ? null : __('Товар снова на сайте.'),
            ]));
        }

        return array_values(array_filter([
            $left === [] ? null : __('Ушли с сайта, нет в наличии: :products.', ['products' => self::named($left)]),
            $back === [] ? null : __('Снова на сайте: :products.', ['products' => self::named($back)]),
        ]));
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

        return $lines === [] ? $notification : $notification->body(NoticeLines::body($lines));
    }

    /** @param  array<int, string>  $titles */
    private static function named(array $titles): string
    {
        $rest = count($titles) - self::NAMED;

        return implode(', ', array_slice($titles, 0, self::NAMED)).($rest > 0 ? ' '.__('и ещё :count', ['count' => $rest]) : '');
    }
}
