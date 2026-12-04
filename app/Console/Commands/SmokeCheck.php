<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Models\ProductGalleryRecipe;
use App\Services\Ai\AiSettings;
use App\Services\Playwright\BrowserScreen;
use App\Services\Products\BrowserProductGalleryExtractor;
use App\Services\Products\ProductImageResolver;
use App\Services\Support\ImageDecoder;
use App\Services\Vision\VisionCallContext;
use App\Services\Vision\VisionImagePreparer;
use App\Services\Vision\VisionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * What the test suite cannot see.
 *
 * Every bug found on 2026-09-04 - a missing media type that answered 400 on
 * every training round, a shared browser that hung each extraction, a recipe
 * field dropped between PHP and the browser - passed the whole suite. The suite
 * proves the code agrees with itself: the browser is a mock, the provider is a
 * fake, the queue never runs. This command proves the opposite, by doing the
 * real thing once: a real Chromium against a real shop, a real download, a real
 * (small) call to the provider with a real image attached.
 *
 * Nothing here is hardcoded to a shop. The target is the recipe the bot is
 * actually best at, read from the database, so the check follows the catalog
 * rather than a URL frozen into the source.
 */
class SmokeCheck extends Command
{
    protected $signature = 'bot:smoke
        {--url= : Product page to exercise (default: the most successful active recipe)}
        {--skip-ai : Skip the paid provider call}
        {--skip-browser : Skip everything that needs Chromium}
        {--machine : Only the checks about this machine - no shop, no provider, no network beyond the queue}';

    protected $description = 'Exercise the real browser, download and AI paths once, and report honestly';

    /** @var array<int, array{name: string, ok: bool, detail: string}> */
    private array $results = [];

    public function handle(
        BrowserProductGalleryExtractor $browser,
        ProductImageResolver $resolver,
        AiSettings $settings,
    ): int {
        $recipe = $this->targetRecipe();
        $url = (string) ($this->option('url') ?: $this->urlFor($recipe));

        // A machine that has never run the bot has no recipe to borrow a
        // target from, and that is exactly when this command matters most: it
        // is the last step of an install, answering "can this box run it at
        // all". Everything that needs a shop reports as skipped instead of
        // dragging the whole run down with it.
        //
        // In machine mode no page is opened at all, so naming one is worse than
        // saying nothing: the launcher printed a shop's address on every start
        // and read as a URL frozen into the code. It is not - it is whichever
        // recipe this catalog has had the most success with.
        if ($this->option('machine')) {
            $this->components->info('Проверяю только этот компьютер: сайты и AI не затрагиваются.');
        } else {
            $this->components->info($url === ''
                ? 'No trained recipe yet - checking the machine only. Pass --url to exercise a real page.'
                : 'Target: '.$url.' (лучший обученный рецепт из базы, не зашитый адрес)');
        }

        $this->environmentChecks();

        // The launcher runs this before starting anything, and a shop being
        // down must never be the reason the bot refuses to start. --machine
        // asks only about this computer.
        if ($this->option('machine')) {
            return $this->report();
        }

        if ($url !== '') {
            $this->check('https certificate chain', function () use ($url): string {
                $response = Http::timeout(30)->withOptions(['allow_redirects' => true])->get($url);

                // Verification is on by default; the point of the check is that
                // a real TLS handshake completes at all. A shop answering 403
                // has still proved the chain - the refusal came from the server.
                return 'HTTP '.$response->status().($response->status() === 403 ? ' (shop refused us, TLS fine)' : '');
            });
        }

        $images = [];

        if (! $this->option('skip-browser')) {
            // Launching is its own question, and on a fresh machine it is the
            // one that fails: node missing, Chromium never downloaded, the
            // script unable to write its transfer directory. about:blank asks
            // it without needing a shop to be reachable or trained.
            $this->check('chromium launches', function () use ($browser, $url): string {
                $started = microtime(true);
                $result = $browser->scout($url ?: 'about:blank');

                if (! is_array($result) || ! array_key_exists('scout', $result)) {
                    throw new \RuntimeException('The browser process returned nothing usable.');
                }

                return 'the browser process answered in '.round(microtime(true) - $started, 1).'s';
            });

            if ($url === '') {
                $this->skip('a real page is read', 'no trained recipe and no --url');
            } else {
                $this->check('a real page is read', function () use ($browser, $url): string {
                    $scout = $browser->scout($url);
                    $title = (string) data_get($scout, 'scout.title', '');
                    $candidates = count((array) data_get($scout, 'scout.image_candidates', []));

                    if ($title === '' && $candidates === 0) {
                        throw new \RuntimeException('The browser returned nothing: no title and no image candidates.');
                    }

                    return $candidates.' image candidates, title "'.mb_substr($title, 0, 60).'"';
                });
            }

            if (! $recipe || ! is_array($recipe->recipe) || $recipe->recipe === []) {
                $this->skip('a stored recipe still collects photographs', 'nothing trained yet');
            }

            if ($recipe && is_array($recipe->recipe) && $recipe->recipe !== []) {
                $this->check('a stored recipe still collects photographs', function () use ($browser, $recipe, $url, &$images): string {
                    $result = $browser->executeRecipe($url, $this->withAbsentGateProbe($recipe->recipe));
                    $images = array_values(array_filter(
                        (array) ($result['images'] ?? []),
                        fn (mixed $image): bool => is_string($image) && $image !== '',
                    ));
                    $trace = (array) ($result['action_trace'] ?? []);
                    $probeSkipped = collect($trace)->contains(
                        fn (mixed $step): bool => is_array($step) && ($step['optional_absent'] ?? false) === true,
                    );

                    if ($images === []) {
                        throw new \RuntimeException('The recipe executed and collected no images.');
                    }

                    // The probe is an if_present step whose selector cannot
                    // match anything. Seeing it reported absent - rather than
                    // failing the run - is the only proof outside a unit test
                    // that the conditional field survived PHP, survived the JS
                    // normaliser and was understood by the runner.
                    if (! $probeSkipped) {
                        throw new \RuntimeException(
                            'The if_present probe was not reported absent: the conditional step is being dropped '
                            .'somewhere between validation and the browser.',
                        );
                    }

                    return count($images).' images, if_present probe skipped as it should be';
                });
            }
        }

        $downloaded = null;

        if ($images === []) {
            $this->skip('an image downloads and decodes', 'no image to download');
        }

        if ($images !== []) {
            $this->check('an image downloads and decodes', function () use ($resolver, $images, $url, &$downloaded): string {
                $failure = null;
                $downloaded = $resolver->download($images[0], refererUrl: $url, failureReason: $failure);

                if ($downloaded === null) {
                    throw new \RuntimeException('Download failed: '.($failure ?: 'no reason given'));
                }

                return ($downloaded['width'] ?? 0).'x'.($downloaded['height'] ?? 0)
                    .', '.number_format((int) strlen((string) ($downloaded['bytes'] ?? '')) / 1024, 0).' KB';
            });
        }

        if (! $this->option('skip-ai')) {
            $this->check('the provider answers', function () use ($settings, $downloaded): string {
                $provider = $settings->providerFor('product_image_vision');
                $model = $settings->modelFor('product_image_vision');
                $attachments = [];

                if (is_string($downloaded['bytes'] ?? null)) {
                    // The exact shape that answered 400 on every training round
                    // when its media type was missing. A synthetic pixel would
                    // not prove the encoding path; a real downloaded frame does.
                    $attachments[] = app(VisionImagePreparer::class)->fromBytes($downloaded['bytes'], 'frame-1', 'auto');
                }

                app(VisionService::class)->checkTextLanguage(
                    json_encode([
                        'frames' => count($attachments),
                        'question' => 'Smoke check. Answer with an empty foreign_text_frames list unless a frame '
                            .'genuinely carries prominent non-English text.',
                    ], JSON_UNESCAPED_UNICODE) ?: '{}',
                    $attachments,
                    new VisionCallContext(timeoutSeconds: 90, useSearchBudget: false, provider: $provider, model: $model),
                );

                return $provider.'/'.$model.', '.count($attachments).' attachment(s), structured answer received';
            });
        }

        return $this->report();
    }

    /**
     * Everything that has to be true before the bot can do anything at all.
     * These are the questions a fresh machine fails, and failing them in a
     * search log at two in the morning is a much worse way to find out.
     */
    private function environmentChecks(): void
    {
        $this->check('php has the extensions the pipeline uses', function (): string {
            // gd decodes and measures every downloaded photograph, curl carries
            // every request, fileinfo names the media type an attachment needs.
            $missing = collect(['curl', 'gd', 'mbstring', 'fileinfo', 'openssl'])
                ->reject(fn (string $extension): bool => extension_loaded($extension));

            if ($missing->isNotEmpty()) {
                throw new \RuntimeException('Missing PHP extension(s): '.$missing->implode(', '));
            }

            return 'curl, gd, mbstring, fileinfo, openssl';
        });

        $this->check('php reads AVIF photographs', function (): string {
            // Shops serve AVIF, and a PHP whose GD was built without it loses every such
            // photograph without a word: the size is read, the decode returns false.
            $reader = ImageDecoder::avifReader();

            if ($reader === null) {
                throw new \RuntimeException('This PHP cannot decode AVIF: its GD has no AVIF support and ImageMagick is absent. Install the imagick extension (Ubuntu: php-imagick), then restart php-fpm and the workers.');
            }

            return $reader === 'gd' ? 'gd decodes AVIF itself' : 'gd cannot, ImageMagick decodes AVIF for it';
        });

        $this->check('the settings the bot cannot start without are set', function (): string {
            $required = [
                // Saved in Settings → Telegram it is already in this config (AppServiceProvider).
                'TELEGRAM_BOT_TOKEN (env or Settings → Telegram)' => config('services.telegram.bot_token'),
                'TELEGRAM_WEBHOOK_SECRET' => config('services.telegram.webhook_secret'),
                'APP_KEY' => config('app.key'),
            ];
            $missing = collect($required)
                ->filter(fn (mixed $value): bool => ! is_string($value) || trim($value) === '')
                ->keys();

            // The AI key may live in Filament instead of the environment, so an
            // empty env var is not by itself wrong - only both being empty is.
            if (! $this->aiKeyIsConfigured()) {
                $missing->push('OPENAI_API_KEY (env or Filament)');
            }

            if ($missing->isNotEmpty()) {
                throw new \RuntimeException('Not configured: '.$missing->implode(', '));
            }

            $allowed = count((array) config('services.telegram.allowed_user_ids', []));

            return 'token, webhook secret, app key, AI key'
                .($allowed === 0 ? ' - note: no allowed Telegram user ids, the bot will answer nobody' : '');
        });

        $this->check('the database is reachable and fully migrated', function (): string {
            DB::connection()->getPdo();
            $pending = collect(app('migrator')->getMigrationFiles(app('migrator')->paths() ?: [database_path('migrations')]))
                ->keys()
                ->diff(app('migrator')->getRepository()->getRan());

            if ($pending->isNotEmpty()) {
                throw new \RuntimeException($pending->count().' migration(s) have not been run. Run: php artisan migrate');
            }

            return DB::connection()->getDriverName().', no pending migrations';
        });

        $this->check('the queue is wired and nothing is stuck in it', function (): string {
            $connection = (string) config('queue.default');
            $size = Queue::connection($connection)->size('assistant');

            // A backlog is not a failure by itself - it is only a failure if
            // nothing is draining it, which is what an old job at the head of
            // the queue means. This is the shape of "they forgot to start the
            // worker", the single most common way a handover looks broken.
            //
            // Both remedies are named, because which one applies depends on
            // something this check cannot see. If the bot is meant to be
            // running, the worker is missing. If it is not - the window was
            // closed and this is the wreckage of that run - the job is not
            // waiting for anything and wants clearing. The launcher takes the
            // second path itself before it ever gets here.
            if ($connection === 'database') {
                $oldest = DB::table('jobs')->where('queue', 'assistant')->min('created_at');

                if ($oldest !== null && (time() - (int) $oldest) > 600) {
                    throw new \RuntimeException(
                        'The oldest job on the assistant queue has been waiting over 10 minutes. '
                        .'If the bot is running, its worker is not: php artisan queue:work --queue=assistant,default. '
                        .'If it is not running, this is left over from the last run: php artisan bot:clear-stale',
                    );
                }
            }

            return $connection.' driver, '.$size.' job(s) waiting on the assistant queue';
        });

        $this->check('the browser stack is installed', function (): string {
            $node = trim((string) shell_exec('node --version 2>&1'));

            if (! str_starts_with($node, 'v')) {
                throw new \RuntimeException('node is not on PATH: '.($node ?: 'no output').'. Install Node, then run: npm ci');
            }

            if (! is_file(base_path('node_modules/playwright-core/package.json'))) {
                throw new \RuntimeException('playwright-core is missing. Run: npm ci');
            }

            $writable = collect([storage_path('framework'), storage_path('app'), storage_path('logs')])
                ->reject(fn (string $path): bool => is_dir($path) && is_writable($path));

            if ($writable->isNotEmpty()) {
                throw new \RuntimeException('Not writable: '.$writable->implode(', '));
            }

            return 'node '.$node.', playwright-core present, storage writable';
        });

        $this->check('the browser has a screen for its window', function (): string {
            // Hidden or visible is the AI settings' choice, passed to every launch whatever
            // .env says. A visible window on a Linux server needs the virtual screen of
            // ningredy-display.service; without it every launch fails, and the checks above
            // do not notice, because none of them starts the browser.
            $screen = BrowserScreen::for(
                app(AiSettings::class)->browserHeadless(),
                PHP_OS_FAMILY,
                (string) getenv('DISPLAY'),
            );

            if (! $screen->ready) {
                throw new \RuntimeException($screen->explanation);
            }

            return $screen->explanation;
        });
    }

    private function aiKeyIsConfigured(): bool
    {
        if (is_string(config('ai.providers.openai.key')) && trim((string) config('ai.providers.openai.key')) !== '') {
            return true;
        }

        try {
            return AppSetting::query()->where('key', 'like', '%openai%')->exists();
        } catch (Throwable) {
            return false;
        }
    }

    private function skip(string $name, string $why): void
    {
        $this->results[] = ['name' => $name, 'ok' => true, 'detail' => 'skipped: '.$why];
        $this->components->twoColumnDetail('<fg=yellow>SKIP</> '.$name, '<fg=gray>'.$why.'</>');
    }

    private function check(string $name, callable $probe): void
    {
        $started = microtime(true);

        try {
            $detail = (string) $probe();
            $this->results[] = ['name' => $name, 'ok' => true, 'detail' => $detail];
            $this->components->twoColumnDetail(
                '<fg=green>PASS</> '.$name,
                $detail.' <fg=gray>('.round(microtime(true) - $started, 1).'s)</>',
            );
        } catch (Throwable $exception) {
            $this->results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
            $this->components->twoColumnDetail(
                '<fg=red>FAIL</> '.$name,
                mb_substr($exception->getMessage(), 0, 160).' <fg=gray>('.round(microtime(true) - $started, 1).'s)</>',
            );
        }
    }

    private function report(): int
    {
        $failed = collect($this->results)->reject(fn (array $result): bool => $result['ok']);
        $this->newLine();

        $skipped = collect($this->results)->filter(fn (array $result): bool => str_starts_with($result['detail'], 'skipped: '));

        if ($failed->isEmpty()) {
            $ran = count($this->results) - $skipped->count();
            $this->components->info($ran.' checks passed'
                .($skipped->isEmpty() ? '.' : ', '.$skipped->count().' skipped - this run did not prove everything.'));

            return self::SUCCESS;
        }

        $this->components->error($failed->count().' of '.count($this->results).' checks failed.');

        foreach ($failed as $result) {
            $this->line('  <fg=red>'.$result['name'].'</>: '.$result['detail']);
        }

        return self::FAILURE;
    }

    /**
     * An if_present step whose selector cannot match anything on any page. It
     * must be reported absent and must not fail the recipe.
     *
     * @param  array<string, mixed>  $recipe
     * @return array<string, mixed>
     */
    private function withAbsentGateProbe(array $recipe): array
    {
        $actions = is_array($recipe['actions'] ?? null) ? $recipe['actions'] : [];
        array_unshift($actions, [
            'kind' => 'click',
            'when' => 'if_present',
            'selector' => '.ningredy-smoke-check-gate-that-cannot-exist',
            'index' => 0,
            'limit' => 1,
            'wait_after_ms' => 50,
            'after_each_selector' => null,
            'after_each_limit' => null,
            'after_each_wait_after_ms' => null,
            'purpose' => 'smoke check: a gate that is never up',
        ]);
        $recipe['actions'] = $actions;

        return $recipe;
    }

    private function targetRecipe(): ?ProductGalleryRecipe
    {
        return ProductGalleryRecipe::query()
            ->where('status', 'active')
            ->where('source_blocked', false)
            ->where('success_count', '>', 0)
            ->whereNotNull('sample_path')
            ->orderByDesc('success_count')
            ->orderByDesc('last_success_at')
            ->first();
    }

    private function urlFor(?ProductGalleryRecipe $recipe): string
    {
        if (! $recipe || ! is_string($recipe->sample_path) || $recipe->sample_path === '') {
            return '';
        }

        return 'https://'.$recipe->domain.'/'.ltrim($recipe->sample_path, '/');
    }
}
