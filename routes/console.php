<?php

use App\Models\BuyoutRequest;
use App\Models\Cart;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('queue:health-check')->everyTwoMinutes();
Schedule::command('bot:guard')->everyMinute()->withoutOverlapping(10);
Schedule::command('server:power-watch')->everyMinute()->withoutOverlapping(5);
Schedule::command('gallery:recover-stuck-drafts')->everyFifteenMinutes();
Schedule::command('catalog:card-highlights')->everyTenMinutes()->withoutOverlapping(10);
Schedule::command('catalog:translate-names')->everyFiveMinutes()->withoutOverlapping(10);
// A card whose translation failed or never ran: queued again, the same texts at most once in six hours.
Schedule::command('catalog:translate-missing --due')->everyTenMinutes()->withoutOverlapping(10);
// Carts nobody opened or changed for half a year, and empty ones after a week (decision of 2026-12-17).
Schedule::command('model:prune', ['--model' => [Cart::class]])->daily();
// Buyout requests that came to nothing, twelve months after their last change, with their pictures: the page's privacy
// text promises exactly this (decision of 2026-12-23).
Schedule::command('model:prune', ['--model' => [BuyoutRequest::class]])->daily();
// A counter that has run out stays in the cache table until the same visitor comes again. The page counts its forms by the
// visitor's address and says for how long, so what has run out is cleared away (decision of 2026-12-23).
Schedule::call(function (): void {
    $cache = config('cache.stores.database');
    DB::connection($cache['connection'])->table($cache['table'])->where('expiration', '<=', now()->timestamp)->delete();
})->name('cache:clear-expired')->hourly();
// Small copies of product photos that were deleted or replaced: they are drawn on first request and nothing else takes them
// away (decision of 2026-12-24).
Schedule::command('catalog:small-photos')->daily()->withoutOverlapping(60);
