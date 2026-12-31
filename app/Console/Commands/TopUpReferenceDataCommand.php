<?php

namespace App\Console\Commands;

use Database\Seeders\BrandCatalogSeeder;
use Database\Seeders\ProductSourceDomainHintSeeder;
use Database\Seeders\StarterCatalogSeeder;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * The one place that says which reference data an update brings to an installation that already works (decision of
 * 2026-12-31): the updaters call this command and name no seeder themselves. Each seeder only adds what is missing, so
 * the command can be repeated. Each runs in a transaction of its own: one that fails leaves nothing of itself behind.
 * --dry-run runs the same seeders, tells what they wrote and takes all of it back.
 */
class TopUpReferenceDataCommand extends Command
{
    protected $signature = 'catalog:top-up {--dry-run : Only show what would be added; nothing is written}';

    protected $description = 'Add the reference data an update brings and this installation lacks';

    /** Seeder => what it holds, in the order they run. */
    public const array SEEDERS = [
        StarterCatalogSeeder::class => 'Категории и характеристики',
        ProductSourceDomainHintSeeder::class => 'Подсказки по сайтам',
        BrandCatalogSeeder::class => 'Каталоги брендов',
    ];

    /** @var WeakMap<Connection, object{before: array<string, array<int|string, string>>|null, unseen: string|null}>|null what is watched on each connection */
    private static ?WeakMap $watched = null;

    public function handle(): int
    {
        $connection = DB::connection();
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun) {
            return $this->topUp($connection, false);
        }
        try {
            $connection->beginTransaction();
        } catch (Throwable $exception) {
            $this->error('Показать не удалось, ничего не записано. Причина: '.$exception->getMessage());

            return self::FAILURE;
        }
        try {
            return $this->topUp($connection, true);
        } finally {
            $connection->rollBack();
            $this->line('Это только показ: ничего не записано.');
        }
    }

    private function topUp(Connection $connection, bool $dryRun): int
    {
        foreach (self::SEEDERS as $seeder => $title) {
            $title .= ' ('.class_basename($seeder).')';
            try {
                $changes = $connection->transaction(fn (): array => $this->changesOf($connection, $seeder));
            } catch (Throwable $exception) {
                $this->error($title.': не выполнено, от этой части ничего не записано. Причина: '.$exception->getMessage());

                return self::FAILURE;
            }
            $this->tell($title, $changes, $dryRun);
        }

        return self::SUCCESS;
    }

    /**
     * Runs one seeder and compares the tables it wrote to with what they held. What cannot be read or compared is said
     * in `unseen` and never undoes the seeder's work.
     *
     * @return array{tables: array<string, array{added: list<string>, changed: list<string>, removed: list<string>}>, unseen: string|null}
     */
    private function changesOf(Connection $connection, string $seeder): array
    {
        $watch = $this->watch($connection);
        $writes = $this->writesSoFar($connection);
        $watch->unseen = null;
        $watch->before = [];
        try {
            if ($this->callSilently('db:seed', ['--class' => $seeder, '--force' => true]) !== self::SUCCESS) {
                throw new RuntimeException('db:seed завершился с ошибкой.');
            }
            $written = $watch->before;
        } finally {
            $watch->before = null;
        }
        $unseen = $watch->unseen;
        if ($written === [] && $unseen === null && $this->writesSoFar($connection) !== $writes) {
            $unseen = 'запись прошла мимо наблюдения.';
        }
        $tables = [];
        foreach ($written as $table => $before) {
            try {
                $after = self::rows($connection, $table);
            } catch (Throwable $exception) {
                $unseen ??= $table.': '.$exception->getMessage();

                continue;
            }
            $rows = [
                'added' => array_values(array_diff_key($after, $before)),
                'changed' => array_values(array_diff_assoc(array_intersect_key($before, $after), $after)),
                'removed' => array_values(array_diff_key($before, $after)),
            ];
            if (array_filter($rows) !== []) {
                $tables[$table] = $rows;
            }
        }

        return ['tables' => $tables, 'unseen' => $unseen];
    }

    /** Rows SQLite has written on this connection, whoever asked for it; another database does not count them. */
    private function writesSoFar(Connection $connection): ?int
    {
        return $connection->getDriverName() === 'sqlite' ? (int) $connection->scalar('select total_changes()') : null;
    }

    /**
     * The first write to a table is preceded by a look at its rows: no list of tables to keep in step with the seeders.
     * A connection keeps its listeners for as long as it lives, so it gets one, which knows this small object and not
     * the command. `before` is table => its rows before the seeder wrote there, null while no seeder runs; `unseen` is
     * why a write could not be looked at.
     */
    private function watch(Connection $connection): object
    {
        self::$watched ??= new WeakMap;
        if (isset(self::$watched[$connection])) {
            return self::$watched[$connection];
        }
        $watch = (object) ['before' => null, 'unseen' => null];
        $connection->beforeExecuting(static function (string $sql, array $bindings, Connection $connection) use ($watch): void {
            if ($watch->before === null) {
                return;
            }
            $write = '/^\s*(?:(?:insert(?:\s+or\s+\w+|\s+ignore)?|replace)\s+into|update(?:\s+or\s+\w+)?|delete\s+from)\s+(?:["`]?\w+["`]?\s*\.\s*)?["`]?(\w+)/i';
            if (preg_match($write, $sql, $match) !== 1) {
                if (preg_match('/^\s*(?:with\b|--|\/\*).*\b(?:insert|replace|update|delete)\b/is', $sql) === 1) {
                    $watch->unseen ??= 'запрос не разобран.';
                }

                return;
            }
            if (isset($watch->before[$match[1]])) {
                return;
            }
            try {
                $watch->before[$match[1]] = self::rows($connection, $match[1]);
            } catch (Throwable $exception) {
                $watch->unseen ??= $match[1].': '.$exception->getMessage();
            }
        });

        return self::$watched[$connection] = $watch;
    }

    /**
     * Serialized and not JSON: text that is not valid UTF-8 has to be compared as well.
     *
     * @return array<int|string, string> the row's id, or the row itself where the table has none => the row
     */
    private static function rows(Connection $connection, string $table): array
    {
        return $connection->table($table)->get()->mapWithKeys(function (object $row): array {
            $whole = serialize((array) $row);

            return [$row->id ?? $whole => $whole];
        })->all();
    }

    /** @param  array{tables: array<string, array{added: list<string>, changed: list<string>, removed: list<string>}>, unseen: string|null}  $changes */
    private function tell(string $title, array $changes, bool $dryRun): void
    {
        $words = $dryRun ? ['added' => '+', 'changed' => 'изменится ', 'removed' => 'удалится '] : ['added' => '+', 'changed' => 'изменено ', 'removed' => 'удалено '];
        $parts = [];
        foreach ($changes['tables'] as $table => $rows) {
            $kinds = array_keys(array_filter($rows));
            $parts[] = $table.' '.implode(', ', array_map(fn (string $kind): string => $words[$kind].count($rows[$kind]), $kinds));
        }
        $done = $dryRun ? 'будет' : 'записано';
        $this->line($title.': '.match (true) {
            $changes['unseen'] !== null => $done.($parts === [] ? ', но что именно, показать нельзя: ' : ': '.implode('; ', $parts).'; остальное показать нельзя: ').$changes['unseen'],
            $parts === [] => 'всё уже есть',
            default => $done.': '.implode('; ', $parts),
        });
        foreach ($dryRun ? $changes['tables'] : [] as $table => $rows) {
            foreach (['added' => '+', 'changed' => 'изменится:', 'removed' => 'удалится:'] as $kind => $mark) {
                $names = array_filter(array_map($this->nameOf(...), $rows[$kind]));
                if ($names !== []) {
                    $this->line('  '.$table.' '.$mark.' '.implode(', ', $names));
                }
            }
        }
    }

    /** What a person knows the row by; a row that only joins two others has no name. */
    private function nameOf(string $row): ?string
    {
        $row = unserialize($row, ['allowed_classes' => false]);
        $name = $row['label'] ?? $row['name'] ?? $row['brand'] ?? $row['domain'] ?? null;

        return $name === null ? null : mb_scrub((string) $name);
    }
}
