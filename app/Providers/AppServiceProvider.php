<?php

namespace App\Providers;

use App\Http\Controllers\Buyout\BuyoutController;
use App\Services\Ai\AiSettings;
use App\Services\Ai\WebSearchTools;
use App\Services\Catalog\AttributeDictionary;
use App\Services\Catalog\Carts;
use App\Services\Catalog\CustomerPricing;
use App\Services\Catalog\ProductAttributeFilters;
use App\Services\Catalog\Sales;
use App\Services\Catalog\StockUnits;
use App\Services\Photos\SmallPhotos;
use App\Services\Playwright\BrowserRunner;
use App\Services\Playwright\PlaywrightRunner;
use App\Services\Products\BrowserProductImageTransferStore;
use App\Services\Products\ProductImageResolver;
use App\Services\Support\SqliteUnicode;
use App\Services\Support\VisitorNetwork;
use App\Services\Support\WorkerMemory;
use App\Services\Telegram\TelegramBotToken;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(BrowserRunner::class, PlaywrightRunner::class);
        // Gallery confirmation is intentionally kept in the resolver's browser
        // extractor while one product-search job runs. ProductImageStorage and
        // ProductImageCandidateDiscovery are separate object graphs, so a
        // transient resolver loses that provenance between discovery and the
        // downloader and applies the ordinary (higher) size threshold to a
        // structurally confirmed gallery. A scoped resolver is shared inside
        // one queue job and discarded before the next job.
        $this->app->scoped(ProductImageResolver::class);
        $this->app->scoped(BrowserProductImageTransferStore::class);
        // The visitor's group and its price list are read once per request.
        $this->app->scoped(CustomerPricing::class);
        // The browser's carts are read from its cookie once per request, and kept as the request changed them.
        $this->app->scoped(Carts::class);
        // One instance, so its own writes to units are not taken for changes to react to.
        $this->app->scoped(StockUnits::class);
        $this->app->scoped(Sales::class);
        // The admin's filters form asks for the same category's characteristics many times while drawn.
        $this->app->scoped(ProductAttributeFilters::class);
        // Every path that names a characteristic reads the dictionary; once per request, again after a change.
        $this->app->scoped(AttributeDictionary::class);
        // A photo shown twice on a page is asked for its colour profile once.
        $this->app->scoped(SmallPhotos::class);
        // A request whose Google search fell back to OpenAI's own search stays there for the whole job.
        $this->app->scoped(WebSearchTools::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Before the first query: SQLite learns to compare Cyrillic and accented letters without their
        // case (App\Services\Support\SqliteUnicode), for every connection opened from here on.
        Event::listen(ConnectionEstablished::class, fn (ConnectionEstablished $event) => SqliteUnicode::attach($event->connection));
        foreach (DB::getConnections() as $connection) {
            SqliteUnicode::attach($connection);
        }

        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            Http::globalOptions([
                'curl' => [
                    CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA,
                ],
            ]);
        }

        $this->applyStoredSecrets();

        // The build's addresses are written exactly as the build writes them itself (laravel-vite-plugin: ASSET_URL, else the
        // root of the site). Vite asks by the literal address whether a stylesheet is on the page already: with the host in
        // front it did not know its own and attached it once more, after the styles that were to come later.
        Vite::createAssetPathsUsing(fn (string $path): string => rtrim((string) config('app.asset_url'), '/').'/'.$path);

        // Every limit counts a visitor by VisitorNetwork, never by the bare address: with IPv6 one line has any number of them.
        RateLimiter::for('suggest', fn (Request $request): Limit => Limit::perMinute(120)->by('suggest|'.VisitorNetwork::of($request)));

        // The cart's answers (decision of 2026-12-17), counted apart from every other limit: reading is cheap and
        // follows the visitor around the shop, a change writes.
        RateLimiter::for('cart', fn (Request $request): Limit => $request->isMethodSafe()
            ? Limit::perMinute(240)->by('cart-read|'.VisitorNetwork::of($request))
            : Limit::perMinute(120)->by('cart-write|'.VisitorNetwork::of($request)));

        // The buyout form (decision of 2026-12-23): every send counts, a refused one too - a person corrects a form a few
        // times, a machine does not stop.
        RateLimiter::for('buyout', fn (Request $request): array => [
            Limit::perMinute(6)->by('buyout-minute|'.VisitorNetwork::of($request))->response(BuyoutController::limited(...)),
            Limit::perDay(40)->by('buyout-day|'.VisitorNetwork::of($request))->response(BuyoutController::limited(...)),
        ]);

        // The page of a request opens by a key in its address (decision of 2026-12-24): every opening counts, a right key or not,
        // so that keys are not tried in bulk. Answers have a smaller count of their own.
        RateLimiter::for('buyout-link', fn (Request $request): array => $request->isMethodSafe()
            ? [Limit::perMinute(30)->by('buyout-link-minute|'.VisitorNetwork::of($request)), Limit::perDay(400)->by('buyout-link-day|'.VisitorNetwork::of($request))]
            : [Limit::perMinute(8)->by('buyout-answer-minute|'.VisitorNetwork::of($request)), Limit::perDay(60)->by('buyout-answer-day|'.VisitorNetwork::of($request))]);

        // Queue workers only run boot() once per process (see the comment on
        // applyStoredSecrets below) - a fresh, random value here is
        // therefore stable for the lifetime of one worker process and
        // changes only when the worker is actually restarted. This lets
        // ProcessTelegramMessage tell "conversation continued from before
        // this worker last (re)started" apart from "still the same run",
        // so a fresh server start never carries forward stale AI
        // conversation memory (a draft_id mentioned hours ago, etc.) into
        // an unrelated new message.
        config(['app.boot_id' => (string) Str::uuid()]);

        // Every queued job may decode photos (a search, the photo menu, storing a product):
        // one memory limit for all of them, not only for the job that stores photos.
        Queue::before(fn () => WorkerMemory::raise((string) config('product-images.worker_memory_limit', '1024M')));
    }

    /**
     * What is saved in Filament overrides .env: the OpenAI key (AiSettingsPage)
     * and the Telegram bot token (TelegramSettings). Queue workers only run
     * boot() once per process, so both pages restart the queue after a change
     * to pick it up promptly.
     */
    private function applyStoredSecrets(): void
    {
        try {
            if (! Schema::hasTable('app_settings')) {
                return;
            }

            $key = $this->app->make(AiSettings::class)->openAiApiKey();

            if ($key !== null) {
                config(['ai.providers.openai.key' => $key]);
            }

            $this->app->make(TelegramBotToken::class)->apply();
        } catch (Throwable) {
            // Database not reachable yet (e.g. during initial setup) - keep the .env values.
        }
    }
}
