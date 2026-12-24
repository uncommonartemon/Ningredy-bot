<?php

namespace App\Services\Support;

use App\Filament\Support\DraftSearchResult;
use App\Models\AiRun;
use App\Models\Category;
use App\Models\ImageRenditionRule;
use App\Models\ImageRenditionRuleOutcome;
use App\Models\ProductDraft;
use App\Models\ProductGalleryRecipe;
use App\Models\ProductMedia;
use App\Models\ProductSourceAttempt;
use App\Models\TelegramUpdate;
use App\Services\BotHealth;
use App\Services\ProductSearch\Codes\CodeDatabases;
use App\Services\ProductSearch\SearchJournal;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PDO;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Everything a developer needs to see what this installation's bot did, in one
 * file the operator can send: the searches of the last days with their outcome
 * and step-by-step story, the raw journal, the AI calls with what the models answered, the cards and their photos,
 * what the bot learned about sites, the error log and the shape of the
 * settings. Secrets never leave the machine (operator, 2026-10-29: the bot is
 * handed to a person; what goes wrong there has to reach the developer).
 */
final class DiagnosticReport
{
    /** Cut inside input/output objects of the journal: pages' texts are not what a report is for. */
    private const STRING_LIMIT = 4000;

    private const LOG_TAIL_BYTES = 2_097_152;

    /** Enough to see the newest cards; the whole file still has to fit what Telegram accepts. */
    private const PHOTOS_IN_REPORT = 60;

    private const PHOTO_EDGE = 800;

    /** Settings that are nobody's business outside this machine; the rest is what the bot was told to do. */
    private const PRIVATE_SETTING = '/key|token|secret|password|username|login|proxy|allowed_user/i';

    /**
     * How many searches one report carries. A search is an update with journal steps or a
     * card; a button press, a command or a chat message is not one and does not count.
     */
    public const SEARCHES_IN_REPORT = 80;

    /**
     * The journal steps and model answers the searches may carry, in characters before
     * compression. JSON packs about ten to one, so this stays well inside the 47 MB a
     * Telegram document allows next to the photos.
     */
    private const SEARCH_TEXT_BUDGET = 150_000_000;

    /**
     * @param  int  $maxSearches  the most searches the report carries, newest first
     * @param  bool  $withDatabase  also a consistent copy of the database with its secrets blanked
     * @param  string|null  $connection  the connection to copy; the application's by default
     * @return string the absolute path of the zip that was written
     */
    public function build(int $days = 7, int $maxSearches = self::SEARCHES_IN_REPORT, bool $withDatabase = false, ?string $connection = null): string
    {
        $days = max(1, $days);
        $snapshot = null;
        [$updates, $coverage] = $this->updatesInReport($days, max(1, $maxSearches));
        $ids = $updates->pluck('id')->all();

        $directory = storage_path('app/reports');
        File::ensureDirectoryExists($directory);
        $path = $directory.'/ningredy-report-'.now()->format('Ymd-His').'.zip';
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Could not create the report archive at {$path}.");
        }
        try {
            $zip->addFromString('summary.txt', $this->summary($days, $updates, $coverage));
            foreach ($updates as $update) {
                $zip->addFromString("requests/{$update->id}.txt", $this->request($update));
            }
            $zip->addFromString('journal.jsonl', $this->rows(
                ProductSourceAttempt::query()->whereIn('telegram_update_id', $ids)->orderBy('id'),
                ['id', 'telegram_update_id', 'product_draft_id', 'created_at', 'actor', 'phase', 'action', 'status', 'decision',
                    'domain', 'product_url', 'message', 'input', 'output'],
            ));
            $zip->addFromString('ai_runs.jsonl', $this->rows(
                AiRun::query()->whereIn('telegram_update_id', $ids)->orderBy('id'),
                ['id', 'telegram_update_id', 'provider', 'model', 'status', 'activity', 'usage', 'error', 'response', 'started_at', 'completed_at'],
            ));
            $zip->addFromString('drafts.jsonl', $this->drafts($ids));
            $this->addPhotos($zip, $updates);
            $zip->addFromString('settings.json', $this->settings());
            $zip->addFromString('learned/rendition_rules.json', $this->redact($this->json([
                'rules' => ImageRenditionRule::query()->orderBy('position')->orderBy('id')->get()->toArray(),
                'outcomes' => ImageRenditionRuleOutcome::query()->orderBy('image_rendition_rule_id')->get()->toArray(),
            ])));
            $zip->addFromString('learned/recipes.json', $this->redact($this->json(
                ProductGalleryRecipe::query()->orderBy('domain')->get()->map(fn (ProductGalleryRecipe $recipe): array => $recipe->toArray())->all(),
            )));
            foreach ($this->logs() as $name => $tail) {
                $zip->addFromString("logs/{$name}", $tail);
            }
            $zip->addFromString('env.redacted.txt', $this->envShape());
            if ($withDatabase) {
                $snapshot = $this->databaseSnapshot($connection);
                $zip->addFile($snapshot, 'database.sqlite');
            }
        } finally {
            $zip->close();
            if ($snapshot !== null) {
                @unlink($snapshot);
            }
        }

        return $path;
    }

    /**
     * A consistent copy of the database with its secrets blanked: the developer's
     * own tools run against it as against a live one (operator, 2026-10-29: "бд
     * просто подойдёт?"). Keys, tokens and proxy addresses stay on the machine.
     */
    private function databaseSnapshot(?string $connection = null): string
    {
        $path = storage_path('app/reports/snapshot-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sqlite');
        $source = DB::connection($connection);
        if ($source->transactionLevel() > 0) {
            // SQLite refuses VACUUM inside a transaction (a test's, or a caller's):
            // the copy is then written table by table through PHP.
            $this->copyThroughPhp($source, $path);
        } else {
            $source->statement('VACUUM INTO ?', [$path]);
        }
        $copy = new PDO('sqlite:'.$path);
        // What is blanked is overwritten in the file too, not only let go of.
        $copy->exec('PRAGMA secure_delete = ON');
        $hasSettings = $copy->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'app_settings'")?->fetchColumn();
        if ($hasSettings) {
            $copy->exec("UPDATE app_settings SET value = '' WHERE key LIKE 'ai.keys.%' OR key LIKE '%token%' OR key LIKE '%secret%'"
                ." OR key LIKE '%password%' OR key LIKE '%api_key%' OR key LIKE '%proxy%' OR key LIKE '%username%'");
        }
        // Strangers who offered something from the buyout page gave their contact for that offer only (decision of 2026-12-23).
        if ($copy->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'buyout_requests'")?->fetchColumn()) {
            $copy->exec("UPDATE buyout_requests SET name = '', phone = NULL, email = NULL, city = NULL, description = NULL, note = NULL");
            $columns = $copy->query("PRAGMA table_info('buyout_requests')")->fetchAll(PDO::FETCH_COLUMN, 1);
            // The key of a seller's page opens it to whoever has it, and what the two wrote to each other is theirs.
            foreach (array_intersect(['link_key', 'link_hash', 'seller_message', 'seller_reason'], $columns) as $private) {
                $copy->exec("UPDATE buyout_requests SET {$private} = NULL");
            }
            // The line of parameters is free text like the description; the marks beside it are not. An older copy has no such column.
            if (in_array('details', $columns, true)) {
                $copy->exec("UPDATE buyout_requests SET details = CASE WHEN json_valid(details) THEN json_remove(details, '$.specs') END");
            }
        }
        $copy = null;

        return $path;
    }

    /** Schema and rows, table by table: the slow road, for a copy taken inside a transaction. */
    private function copyThroughPhp(Connection $source, string $path): void
    {
        $copy = new PDO('sqlite:'.$path);
        $copy->exec('PRAGMA journal_mode = OFF');
        foreach ($source->select("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND sql IS NOT NULL") as $table) {
            $copy->exec((string) $table->sql);
            $columns = array_map(fn (object $column): string => (string) $column->name, $source->select("PRAGMA table_info('{$table->name}')"));
            if ($columns === []) {
                continue;
            }
            $insert = $copy->prepare('INSERT INTO "'.$table->name.'" ('.implode(', ', array_map(fn (string $column): string => '"'.$column.'"', $columns)).')'
                .' VALUES ('.implode(', ', array_fill(0, count($columns), '?')).')');
            $copy->beginTransaction();
            foreach ($source->table($table->name)->cursor() as $row) {
                $insert->execute(array_map(fn (string $column): mixed => $row->{$column} ?? null, $columns));
            }
            $copy->commit();
        }
        foreach ($source->select("SELECT sql FROM sqlite_master WHERE type = 'index' AND sql IS NOT NULL") as $index) {
            try {
                $copy->exec((string) $index->sql);
            } catch (Throwable) {
                // An index the copy cannot rebuild is not data.
            }
        }
        $copy = null;
    }

    /**
     * The updates the report carries: the newest searches of the window up to the limit
     * and the text budget, and every update (presses, commands, chat) from the oldest of
     * them on, so a card's buttons stay next to its search. A limit on updates was spent
     * by presses: 80 updates, 52 of them presses, turned seven days into one (live report
     * 2026-11-27: 24 searches of 60).
     *
     * @return array{0: Collection<int, TelegramUpdate>, 1: array{searches: int, in_window: int, cut_by: ?string}}
     */
    private function updatesInReport(int $days, int $maxSearches): array
    {
        $since = now()->subDays($days);
        $searchIds = TelegramUpdate::query()->where('created_at', '>=', $since)
            ->where(fn (Builder $query) => $query
                ->whereExists(fn ($steps) => $steps->selectRaw('1')->from('product_source_attempts')->whereColumn('product_source_attempts.telegram_update_id', 'telegram_updates.id'))
                ->orWhereExists(fn ($drafts) => $drafts->selectRaw('1')->from('product_drafts')->whereColumn('product_drafts.telegram_update_id', 'telegram_updates.id')))
            ->orderByDesc('id')->pluck('id')->all();
        $taken = [];
        $cutBy = null;
        $text = 0;
        foreach ($searchIds as $id) {
            if (count($taken) >= $maxSearches) {
                $cutBy = 'searches';
                break;
            }
            $size = (int) ProductSourceAttempt::query()->where('telegram_update_id', $id)
                ->sum(DB::raw("length(coalesce(message, '')) + length(coalesce(input, '')) + length(coalesce(output, ''))"))
                + (int) AiRun::query()->where('telegram_update_id', $id)
                    ->sum(DB::raw("length(coalesce(response, '')) + length(coalesce(activity, '')) + length(coalesce(error, ''))"));
            if ($taken !== [] && $text + $size > self::SEARCH_TEXT_BUDGET) {
                $cutBy = 'size';
                break;
            }
            $taken[] = $id;
            $text += $size;
        }
        $query = TelegramUpdate::query()->where('created_at', '>=', $since);
        $updates = $taken === []
            // No search in the window: what the chat did is all there is to see.
            ? $query->orderByDesc('id')->limit(self::SEARCHES_IN_REPORT)->get()
            : $query->where('id', '>=', min($taken))->orderByDesc('id')->get();

        return [$updates->sortBy('id')->values(), ['searches' => count($taken), 'in_window' => count($searchIds), 'cut_by' => $cutBy]];
    }

    /**
     * @param  Collection<int, TelegramUpdate>  $updates
     * @param  array{searches: int, in_window: int, cut_by: ?string}  $coverage
     */
    private function summary(int $days, Collection $updates, array $coverage): string
    {
        $from = $updates->first()?->created_at?->toDateTimeString() ?? '-';
        $lines = [
            'Ningredy diagnostic report',
            'generated: '.now()->toDateTimeString().' ('.config('app.timezone').')',
            'version: '.$this->version(),
            'php: '.PHP_VERSION.' · os: '.PHP_OS_FAMILY.' · laravel: '.app()->version(),
            "window: last {$days} days · searches: {$coverage['searches']} of {$coverage['in_window']}"
                .' · updates: '.$updates->count().' (presses, commands and chat included) · from '.$from
                .match ($coverage['cut_by']) {
                    'searches' => ' · older searches left out: the report carries the newest '.$coverage['searches'],
                    'size' => ' · older searches left out: their journal would not fit the file',
                    default => '',
                },
            'services: icecat '.(CodeDatabases::enabled('icecat') ? 'on' : 'off').' (login '.(CodeDatabases::icecatUsernameSource() ?? 'none')
                .', last answer '.(CodeDatabases::lastIcecatAnswer() ?? '-').') · upcitemdb '.(CodeDatabases::enabled('upcitemdb') ? 'on' : 'off'),
            'active categories: '.Category::query()->where('is_active', true)->count(),
            '',
            'health:',
            ...$this->health(),
            '',
        ];
        try {
            Artisan::call('search:stats', ['--days' => $days]);
            $lines[] = trim(Artisan::output());
        } catch (Throwable $exception) {
            $lines[] = 'search:stats failed: '.$exception->getMessage();
        }

        return $this->redact(implode("\n", $lines)."\n");
    }

    /**
     * The checks of the admin's «Состояние» page: a machine whose bot says little is usually
     * told apart here (live 2026-11-01: a second bot with no categories, and every search dead).
     *
     * @return list<string>
     */
    private function health(): array
    {
        try {
            return array_map(fn (array $check): string => "  [{$check['state']}] {$check['label']}: {$check['detail']}", app(BotHealth::class)->checks());
        } catch (Throwable $exception) {
            return ['  the checks failed: '.$exception->getMessage()];
        }
    }

    /** What this machine's bot was told to do: its non-secret settings and its categories. */
    private function settings(): string
    {
        return $this->redact($this->json([
            'app_settings' => DB::table('app_settings')->orderBy('key')->pluck('value', 'key')
                ->reject(fn (mixed $value, string $key): bool => preg_match(self::PRIVATE_SETTING, $key) === 1)->all(),
            'categories' => Category::query()->orderBy('id')->get()->map(fn (Category $category): array => $category->only([
                'id', 'parent_id', 'slug', 'is_active', 'photo_identity', 'photo_identity_hint', 'gallery_search_strategy',
                'minimum_verified_images', 'product_search_hint',
            ]))->all(),
        ]));
    }

    /**
     * The photos of the newest cards, small. Whether a frame shows the right part can only be
     * seen, never read from its address (live #420: a drive labelled MDD on a Toshiba card).
     *
     * @param  Collection<int, TelegramUpdate>  $updates
     */
    private function addPhotos(ZipArchive $zip, Collection $updates): void
    {
        $left = self::PHOTOS_IN_REPORT;
        foreach ($updates->sortByDesc('id') as $update) {
            foreach (ProductDraft::query()->where('telegram_update_id', $update->id)->orderBy('id')->get() as $draft) {
                foreach ($this->cardPhotos($draft) as $number => $photo) {
                    if ($left < 1) {
                        return;
                    }
                    $small = $this->smallPhoto($photo['disk'], $photo['path']);
                    if ($small !== null) {
                        $zip->addFromString("photos/request-{$update->id}/draft-{$draft->id}-".($number + 1).'.jpg', $small);
                        $left--;
                    }
                }
            }
        }
    }

    /**
     * An approved draft's files have moved to its product.
     *
     * @return list<array{disk: string, path: string}>
     */
    private function cardPhotos(ProductDraft $draft): array
    {
        $media = $draft->media()->orderByDesc('is_primary')->orderBy('sort_order')->get(['disk', 'path']);
        if ($media->isEmpty() && DraftSearchResult::photosInProduct($draft)) {
            $media = ProductMedia::query()->where('product_id', $draft->approved_product_id)->where('type', 'image')
                ->orderByDesc('is_primary')->orderBy('sort_order')->get(['disk', 'path']);
        }
        if ($media->isEmpty() && is_array($draft->image_urls) && $draft->image_urls !== []) {
            $media = ProductMedia::query()->whereIn('source_url', $draft->image_urls)->orderBy('sort_order')->get(['disk', 'path']);
        }

        return $media->filter(fn (mixed $photo): bool => filled($photo->path))
            ->map(fn (mixed $photo): array => ['disk' => (string) ($photo->disk ?: 'public'), 'path' => (string) $photo->path])->values()->all();
    }

    private function smallPhoto(string $disk, string $path): ?string
    {
        try {
            $image = ImageDecoder::fromString((string) Storage::disk($disk)->get($path));
            if ($image === false) {
                return null;
            }
            $edge = max(imagesx($image), imagesy($image));
            if ($edge > self::PHOTO_EDGE) {
                $image = imagescale($image, (int) round(imagesx($image) * self::PHOTO_EDGE / $edge));
            }
            ob_start();
            imagejpeg($image, null, 75);

            return (string) ob_get_clean();
        } catch (Throwable) {
            return null;
        }
    }

    private function request(TelegramUpdate $update): string
    {
        $draft = ProductDraft::query()->where('telegram_update_id', $update->id)->latest('id')->first();
        $lines = [
            "#{$update->id} · ".($update->text !== null && trim((string) $update->text) !== '' ? trim((string) $update->text) : '(voice or photo)'),
            'status: '.$update->status.' · created: '.$update->created_at?->toDateTimeString().' · processed: '.($update->processed_at?->toDateTimeString() ?? '-'),
        ];
        if ($draft !== null) {
            $lines[] = "draft #{$draft->id}: ".trim((string) $draft->title).' · status '.$draft->status
                .' · gallery '.($draft->gallery_status ?? '-').' · stop '.($draft->gallery_search_stop_reason ?? '-')
                .' · photos '.DraftSearchResult::photos($draft)
                .(DraftSearchResult::photosInProduct($draft) ? ' (moved to product #'.$draft->approved_product_id.' on approval)' : '');
        }
        $lines[] = '';

        return $this->redact(implode("\n", [...$lines, ...SearchJournal::timeline($update->id, 2000)])."\n");
    }

    /** @param  list<string>  $fields */
    private function rows(Builder $query, array $fields): string
    {
        $out = '';
        foreach ($query->cursor() as $row) {
            $values = [];
            foreach ($fields as $field) {
                $values[$field] = $this->trim($row->{$field});
            }
            $out .= $this->json($values, pretty: false)."\n";
        }

        return $this->redact($out);
    }

    /** @param  list<int>  $ids */
    private function drafts(array $ids): string
    {
        $out = '';
        foreach (ProductDraft::query()->whereIn('telegram_update_id', $ids)->orderBy('id')->cursor() as $draft) {
            // Approval moves the draft's photos to the product; the draft then holds none.
            $inProduct = DraftSearchResult::photosInProduct($draft);
            $out .= $this->json([
                'id' => $draft->id, 'telegram_update_id' => $draft->telegram_update_id, 'title' => $draft->title,
                'brand' => $draft->brand, 'model' => $draft->model, 'color' => $draft->color, 'status' => $draft->status,
                'gallery_status' => $draft->gallery_status, 'gallery_search_stop_reason' => $draft->gallery_search_stop_reason,
                'primary_source_url' => $draft->primary_source_url,
                'photos_in' => $inProduct ? 'product #'.$draft->approved_product_id : 'draft',
                'photos' => ($inProduct
                    ? ProductMedia::query()->where('product_id', $draft->approved_product_id)->where('type', 'image')->orderBy('sort_order')
                    : $draft->media())->get(['source_url', 'width', 'height', 'verification_status'])->toArray(),
                'created_at' => $draft->created_at, 'updated_at' => $draft->updated_at,
            ], pretty: false)."\n";
        }

        return $this->redact($out);
    }

    /** @return array<string, string> file name => the end of the file, newest two logs */
    private function logs(): array
    {
        $directory = storage_path('logs');
        if (! is_dir($directory)) {
            return [];
        }
        $files = collect(File::files($directory))
            ->filter(fn ($file): bool => str_ends_with($file->getFilename(), '.log'))
            ->sortByDesc(fn ($file): int => $file->getMTime())->take(2);
        $logs = [];
        foreach ($files as $file) {
            $size = $file->getSize();
            $handle = fopen($file->getPathname(), 'rb');
            if ($handle === false) {
                continue;
            }
            if ($size > self::LOG_TAIL_BYTES) {
                fseek($handle, -self::LOG_TAIL_BYTES, SEEK_END);
            }
            $logs[$file->getFilename()] = $this->redact(($size > self::LOG_TAIL_BYTES ? '[... first '.($size - self::LOG_TAIL_BYTES)." bytes left out]\n" : '')
                .(string) stream_get_contents($handle));
            fclose($handle);
        }

        return $logs;
    }

    /** Which settings are set and how long they are - never what they are. */
    private function envShape(): string
    {
        $lines = ['# keys of .env with the length of each value; values stay on the machine'];
        foreach (preg_split('/\R/', (string) @file_get_contents(base_path('.env'))) ?: [] as $line) {
            if (preg_match('/^\s*([A-Z0-9_]+)\s*=(.*)$/', $line, $match) !== 1) {
                continue;
            }
            $value = trim($match[2], " \t\"'");
            $lines[] = $match[1].'='.($value === '' ? '' : '<set, '.mb_strlen($value).' chars>');
        }

        return implode("\n", $lines)."\n";
    }

    /** The commit the code runs at, read from .git without running git. */
    private function version(): string
    {
        $head = trim((string) @file_get_contents(base_path('.git/HEAD')));
        if (str_starts_with($head, 'ref: ')) {
            $ref = trim((string) @file_get_contents(base_path('.git/'.substr($head, 5))));
            if ($ref === '' && preg_match('/^'.preg_quote(substr($head, 5), '/').' |(?<=\s)'.preg_quote(substr($head, 5), '/').'$/m',
                (string) @file_get_contents(base_path('.git/packed-refs')), $match) !== 1) {
                return 'unknown ('.$head.')';
            }
            if ($ref === '') {
                foreach (preg_split('/\R/', (string) @file_get_contents(base_path('.git/packed-refs'))) ?: [] as $line) {
                    if (str_ends_with($line, ' '.substr($head, 5))) {
                        $ref = substr($line, 0, 40);
                    }
                }
            }

            return ($ref !== '' ? substr($ref, 0, 12) : 'unknown').' ('.substr($head, 5).')';
        }

        return $head !== '' ? substr($head, 0, 12) : 'unknown';
    }

    private function trim(mixed $value): mixed
    {
        if (is_string($value)) {
            return mb_strlen($value) > self::STRING_LIMIT ? mb_substr($value, 0, self::STRING_LIMIT).'…[cut]' : $value;
        }
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->trim($item), $value);
        }

        return $value;
    }

    private function json(mixed $value, bool $pretty = true): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            | JSON_PARTIAL_OUTPUT_ON_ERROR | ($pretty ? JSON_PRETTY_PRINT : 0));
    }

    /** @var list<string>|null */
    private ?array $secrets = null;

    /**
     * Every secret this installation holds: the Telegram token, the Icecat account,
     * the provider keys of config/ai.php and the keys entered in the admin panel.
     *
     * @return list<string>
     */
    private function secrets(): array
    {
        if ($this->secrets !== null) {
            return $this->secrets;
        }
        $values = [config('services.telegram.bot_token'), config('services.icecat.username'), CodeDatabases::icecatUsername()];
        foreach ((array) config('ai.providers', []) as $provider) {
            $values[] = is_array($provider) ? ($provider['key'] ?? null) : null;
        }
        try {
            $values = [...$values, ...DB::table('app_settings')->where('key', 'like', 'ai.keys.%')->pluck('value')->all()];
        } catch (Throwable) {
            // Before the settings table exists the file settings are all there is.
        }

        return $this->secrets = array_values(array_unique(array_filter($values,
            fn (mixed $value): bool => is_string($value) && mb_strlen($value) >= 8)));
    }

    /** Tokens and keys the text may carry, whatever wrote them there. */
    private function redact(string $text): string
    {
        foreach ($this->secrets() as $secret) {
            $text = str_replace($secret, '[redacted]', $text);
        }

        // A key holds a long random run; «sk-hynix-bc501-512gb-…» in a shop's address does not,
        // and blanking those hid every SK hynix page from the report (225 marks in one report).
        return (string) preg_replace(['/\b\d{6,}:[A-Za-z0-9_-]{30,}/', '/\bsk-(?:[A-Za-z0-9_]+-)*[A-Za-z0-9_]{20,}[A-Za-z0-9_-]*/'], '[redacted]', $text);
    }
}
