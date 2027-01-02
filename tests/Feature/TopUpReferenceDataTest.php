<?php

namespace Tests\Feature;

use App\Ai\Agents\ServerAssistantAgent;
use App\Console\Commands\TopUpReferenceDataCommand;
use App\Models\AttributeDefinition;
use App\Models\BrandCatalog;
use App\Models\Category;
use App\Models\ProductSourceDomain;
use App\Models\TelegramUpdate;
use Database\Seeders\BrandCatalogSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ProductSourceDomainHintSeeder;
use Database\Seeders\StarterCatalogSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\Console\Seeds\SeedCommand;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionFunction;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

/** An update tops up the reference data with one command, whichever script updates the installation. */
class TopUpReferenceDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_brings_what_is_missing_says_how_much_and_adds_nothing_the_second_time(): void
    {
        $this->missSeveralUpdates();

        [$exit, $told] = $this->topUp();

        $this->assertSame(0, $exit, $told);
        // The rows of the form have no id of their own: each is compared whole.
        $form = DB::table('attribute_definition_category')->where('category_id', Category::query()->where('slug', 'psu')->sole()->id)->count();
        $this->assertStringContainsString('attribute_definition_category +'.$form.';', $told);
        $this->assertTrue(BrandCatalog::query()->where('brand', 'Lenovo')->exists());
        $this->assertNotSame('', trim((string) ProductSourceDomain::query()->where('domain', 'bhphotovideo.com')->value('agent_hint')));
        $this->assertMatchesRegularExpression('/StarterCatalogSeeder\): записано: .*\bcategories \+1\b.*\n.*ProductSourceDomainHintSeeder\): записано: product_source_domains \+1\n'
            .'.*BrandCatalogSeeder\): записано: brand_catalogs \+\d+\n$/u', $told);

        $before = $this->everything();
        [$exit, $told] = $this->topUp();

        $this->assertSame(0, $exit, $told);
        $this->assertSame($before, $this->everything());
        $this->assertSame(3, substr_count($told, 'всё уже есть'), $told);
    }

    public function test_the_seeders_run_in_their_order_and_what_was_edited_stays(): void
    {
        $this->topUp();
        BrandCatalog::query()->where('brand', 'Lenovo')->update(['instructions' => 'operator text', 'enabled' => false]);
        ProductSourceDomain::query()->where('domain', 'bhphotovideo.com')->update(['agent_hint' => 'operator hint']);
        Category::query()->where('slug', 'laptops')->update(['name' => 'Operator name', 'is_active' => false]);
        $before = $this->everything();
        $ran = [];
        foreach ([StarterCatalogSeeder::class, ProductSourceDomainHintSeeder::class, BrandCatalogSeeder::class] as $seeder) {
            $this->app->beforeResolving($seeder, function () use (&$ran, $seeder): void {
                $ran[] = $seeder;
            });
        }

        $this->topUp();

        $this->assertSame([StarterCatalogSeeder::class, ProductSourceDomainHintSeeder::class, BrandCatalogSeeder::class], $ran);
        $this->assertSame(array_keys(TopUpReferenceDataCommand::SEEDERS), $ran);
        $this->assertSame($before, $this->everything());
    }

    public function test_a_seeder_that_fails_is_named_and_leaves_nothing_of_itself_behind(): void
    {
        $this->missSeveralUpdates();
        $this->app->bind(ProductSourceDomainHintSeeder::class, fn (): Seeder => new class extends Seeder
        {
            public function run(): void
            {
                DB::table('product_source_domains')->insert(['domain' => 'half.example']);
                throw new RuntimeException('the reason');
            }
        });

        [$exit, $told] = $this->topUp();

        $this->assertSame(1, $exit);
        $this->assertMatchesRegularExpression('/ProductSourceDomainHintSeeder\): не выполнено.*the reason/u', $told);
        $this->assertFalse(ProductSourceDomain::query()->where('domain', 'half.example')->exists());
        $this->assertTrue(Category::query()->where('slug', 'psu')->exists(), 'What ran before it stays: the command is repeated.');
        $this->assertSame(0, BrandCatalog::query()->count());
    }

    public function test_a_seeding_that_ends_with_an_error_code_is_a_failure_too(): void
    {
        SeedCommand::prohibit();
        try {
            [$exit, $told] = $this->topUp();
        } finally {
            SeedCommand::prohibit(false);
        }

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('StarterCatalogSeeder): не выполнено', $told);
    }

    /** What is told about the changes is a service to the reader: it neither stops the work nor hides that it could not look. */
    #[DataProvider('writesThatAreHardToRead')]
    public function test_the_account_of_changes_never_fails_a_top_up_and_never_denies_a_write(string $sql, string $expected): void
    {
        $this->topUp();
        BrandCatalog::query()->create(['brand' => 'Acme']);
        DB::statement('create table odd (id text)');
        $this->app->bind(BrandCatalogSeeder::class, fn (): Seeder => new class($sql) extends Seeder
        {
            public function __construct(private readonly string $sql) {}

            public function run(): void
            {
                str_starts_with($this->sql, 'PDO ') ? DB::connection()->getPdo()->exec(substr($this->sql, 4)) : DB::statement($this->sql);
            }
        });
        foreach ([['--dry-run' => true], []] as $options) {
            [$exit, $told] = $this->topUp($options);

            $this->assertSame(0, $exit, $told);
            $this->assertMatchesRegularExpression('/BrandCatalogSeeder\): '.($options === [] ? 'записано' : 'будет').$expected.'/u', $told);
            $this->assertSame($options === [], DB::table('brand_catalogs')->where('instructions', 'written')->exists() || DB::table('odd')->exists());
        }
    }

    /** @return array<string, array{string, string}> */
    public static function writesThatAreHardToRead(): array
    {
        return [
            'update or ignore' => ["update or ignore brand_catalogs set instructions = 'written' where brand = 'Acme'", ': brand_catalogs (изменится|изменено) 1'],
            'insert or replace' => ["insert or replace into brand_catalogs (brand, instructions, enabled) values ('New', 'written', 1)", ': brand_catalogs \\+1'],
            'a schema before the name' => ["insert into main.\"brand_catalogs\" (brand, instructions, enabled) values ('New', 'written', 1)", ': brand_catalogs \\+1'],
            'text that is not UTF-8' => ["insert into brand_catalogs (brand, instructions, enabled) values (cast(x'41ff42' as text), 'written', 1)", ': brand_catalogs \\+1'],
            'a statement that begins with a comment' => ["/* note */ update brand_catalogs set instructions = 'written' where brand = 'Acme'", ', но что именно, показать нельзя: '],
            'a statement past the connection' => ["PDO update brand_catalogs set instructions = 'written' where brand = 'Acme'", ', но что именно, показать нельзя: '],
        ];
    }

    public function test_a_table_that_cannot_be_read_for_the_account_does_not_undo_the_seeders_work(): void
    {
        $this->missSeveralUpdates();
        DB::connection()->beforeExecuting(function (string $sql): void {
            throw_if($sql === 'select * from "brand_catalogs"', new RuntimeException('no look'));
        });
        foreach ([['--dry-run' => true], []] as $options) {
            [$exit, $told] = $this->topUp($options);

            $this->assertSame(0, $exit, $told);
            $this->assertMatchesRegularExpression('/BrandCatalogSeeder\): (будет|записано), но что именно, показать нельзя: brand_catalogs: no look/u', $told);
            $this->assertSame($options === [], DB::table('brand_catalogs')->where('brand', 'Lenovo')->exists());
        }
    }

    public function test_a_table_that_cannot_be_read_after_the_write_does_not_undo_the_seeders_work_either(): void
    {
        $this->missSeveralUpdates();
        $reads = 0;
        DB::connection()->beforeExecuting(function (string $sql) use (&$reads): void {
            throw_if($sql === 'select * from "product_source_domains"' && ++$reads === 2, new RuntimeException('no second look'));
        });

        [$exit, $told] = $this->topUp();

        $this->assertSame(0, $exit, $told);
        $this->assertStringContainsString('ProductSourceDomainHintSeeder): записано, но что именно, показать нельзя: product_source_domains: no second look', $told);
        $this->assertTrue(ProductSourceDomain::query()->where('domain', 'bhphotovideo.com')->exists());
        // The seeder after it was looked at, and is not spoken of in the words of the one before.
        $this->assertMatchesRegularExpression('/BrandCatalogSeeder\): записано: brand_catalogs \+\d+\n$/u', $told);
    }

    public function test_what_the_listener_could_not_look_at_is_not_said_of_the_next_seeder(): void
    {
        $this->topUp();
        $this->app->bind(StarterCatalogSeeder::class, fn (): Seeder => new class extends Seeder
        {
            public function run(): void
            {
                DB::table('brands')->insert(['name' => 'Acme', 'slug' => 'acme']);
                DB::statement("/* note */ update brand_catalogs set instructions = 'written' where brand = 'HP'");
            }
        });

        [$exit, $told] = $this->topUp();

        $this->assertSame(0, $exit, $told);
        $this->assertStringContainsString('StarterCatalogSeeder): записано: brands +1; остальное показать нельзя: запрос не разобран.', $told);
        $this->assertSame(2, substr_count($told, 'всё уже есть'), $told);
    }

    public function test_a_dry_run_that_does_not_get_the_database_says_so_in_one_line(): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('beginTransaction')->andThrow(new RuntimeException('database is locked'));
        DB::partialMock()->shouldReceive('connection')->andReturn($connection);

        [$exit, $told] = $this->topUp(['--dry-run' => true]);

        $this->assertSame(1, $exit);
        $this->assertSame("Показать не удалось, ничего не записано. Причина: database is locked\n", $told);
    }

    public function test_the_dry_run_names_what_would_come_and_what_would_change_and_writes_nothing(): void
    {
        $this->missSeveralUpdates();
        // A row without a hint is there already: the seeder fills it, which a count of rows would not show.
        ProductSourceDomain::query()->create(['domain' => 'bhphotovideo.com']);
        $before = $this->everything();

        [$exit, $told] = $this->topUp(['--dry-run' => true]);

        $this->assertSame(0, $exit, $told);
        $this->assertSame($before, $this->everything());
        $this->assertStringContainsString('categories +1', $told);
        $this->assertStringContainsString('categories + Блоки питания', $told);
        $this->assertStringContainsString('product_source_domains изменится 1', $told);
        $this->assertStringContainsString('product_source_domains изменится: bhphotovideo.com', $told);
        $this->assertStringContainsString('brand_catalogs + Lenovo, HP', $told);
        $this->assertStringContainsString('ничего не записано', $told);
    }

    public function test_what_a_seeder_deletes_is_told_apart_from_what_it_changes(): void
    {
        $this->app->bind(BrandCatalogSeeder::class, fn (): Seeder => new class extends Seeder
        {
            public function run(): void
            {
                DB::table('brand_catalogs')->where('brand', 'Gone')->delete();
                DB::table('brand_catalogs')->where('brand', 'Kept')->update(['instructions' => 'new']);
            }
        });
        BrandCatalog::query()->create(['brand' => 'Gone']);
        BrandCatalog::query()->create(['brand' => 'Kept']);

        [, $told] = $this->topUp(['--dry-run' => true]);

        $this->assertStringContainsString('BrandCatalogSeeder): будет: brand_catalogs изменится 1, удалится 1', $told);
        $this->assertStringContainsString("  brand_catalogs изменится: Kept\n", $told);
        $this->assertStringContainsString("  brand_catalogs удалится: Gone\n", $told);
        $this->assertTrue(BrandCatalog::query()->where('brand', 'Gone')->exists());

        [, $told] = $this->topUp();

        $this->assertStringContainsString('BrandCatalogSeeder): записано: brand_catalogs изменено 1, удалено 1', $told);
    }

    /** A queue worker lives long: what a run listens to must not pile up on its connection. */
    public function test_a_second_run_in_one_process_adds_no_listener_and_reads_no_more(): void
    {
        $listeners = fn (): array => (new ReflectionProperty(Connection::class, 'beforeExecutingCallbacks'))->getValue(DB::connection());
        $before = count($listeners());
        $reads = $idle = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads, &$idle): void {
            $idle += $query->sql === 'select * from "brands"' ? 1 : 0;
            $reads += $query->sql === 'select * from "brand_catalogs"' ? 1 : 0;
        });
        foreach ([1, 2, 3] as $run) {
            BrandCatalog::query()->delete();
            $reads = 0;
            $this->assertSame(0, $this->topUp()[0]);
            $this->assertSame(2, $reads, 'Run '.$run.' reads the table once before the first write and once after.');
            DB::table('brands')->where('id', 0)->delete();
            $this->assertSame(0, $idle, 'Between the runs nobody looks at the tables somebody else writes to.');
        }

        $this->assertCount($before + 1, $listeners());
        $this->assertNull((new ReflectionFunction($listeners()[$before]))->getClosureThis(), 'The listener does not keep the command alive.');
    }

    public function test_a_first_installation_lacks_nothing_the_top_up_would_bring(): void
    {
        config(['services.admin.password' => 'test-password']);
        $this->seed(DatabaseSeeder::class);

        [$exit, $told] = $this->topUp(['--dry-run' => true]);

        $this->assertSame(0, $exit, $told);
        $this->assertSame(3, substr_count($told, 'всё уже есть'), $told);
    }

    /** The words the assistant, the skill and the memo give a person about what returns. */
    public function test_what_returns_with_the_next_update_and_what_does_not(): void
    {
        $this->topUp();
        $psu = Category::query()->where('slug', 'psu')->sole();
        $psu->update(['slug' => 'power', 'is_active' => false]);
        BrandCatalog::query()->where('brand', 'HP')->update(['brand' => 'HP Inc.', 'enabled' => false]);
        AttributeDefinition::query()->where('key', 'rpm')->delete();
        // A characteristic is known by its English name as well as by its key.
        DB::table('attribute_definitions')->where('key', 'tdp')->update(['key' => 'heat']);
        DB::table('attribute_definitions')->where('key', 'socket')->update(['key' => 'seat', 'translations' => json_encode(['en' => 'Seat'])]);
        ProductSourceDomain::query()->where('domain', 'bhphotovideo.com')->update(['agent_hint' => null]);
        $ssd = Category::query()->where('slug', 'ssd')->sole()->id;
        $form = fn () => DB::table('attribute_definition_category')->where('category_id', $ssd);
        $form()->delete();

        $this->topUp();

        $this->assertFalse($psu->fresh()->is_active);
        $this->assertTrue(Category::query()->where('slug', 'psu')->sole()->is_active);
        $this->assertFalse(BrandCatalog::query()->where('brand', 'HP Inc.')->sole()->enabled);
        $this->assertTrue(BrandCatalog::query()->where('brand', 'HP')->sole()->enabled);
        $this->assertTrue(AttributeDefinition::query()->where('key', 'rpm')->exists());
        $this->assertFalse(AttributeDefinition::query()->where('key', 'tdp')->exists());
        $this->assertTrue(AttributeDefinition::query()->where('key', 'socket')->exists());
        $this->assertNotNull(ProductSourceDomain::query()->where('domain', 'bhphotovideo.com')->value('agent_hint'));
        $this->assertSame(0, $form()->count());
    }

    public function test_the_assistant_knows_what_an_update_brings(): void
    {
        $instructions = preg_replace('/\s+/', ' ', (string) (new ServerAssistantAgent(new TelegramUpdate))->instructions());
        foreach (['Every update of the program adds the starter data the shop lacks', 'one whose identifying field was changed (categories.slug, brand_catalogs.brand, a characteristic\'s key together with its English name)',
            "A field taken out of an existing category's form does not come back", "A characteristic and a site's hint have no such switch"] as $said) {
            $this->assertStringContainsString($said, $instructions);
        }
    }

    /** An installation from before a kind of goods, the brands' catalogs and the hints existed. */
    private function missSeveralUpdates(): void
    {
        $kind = Category::query()->where('slug', 'psu')->sole();
        DB::table('attribute_definition_category')->where('category_id', $kind->id)->delete();
        DB::table('category_translations')->where('category_id', $kind->id)->delete();
        DB::table('categories')->where('id', $kind->id)->delete();
        DB::table('brand_catalogs')->delete();
        DB::table('product_source_domains')->delete();
    }

    /** @return array{int, string} */
    private function topUp(array $options = []): array
    {
        $exit = Artisan::call('catalog:top-up', $options);

        // Windows ends the lines of a console with \r\n.
        return [$exit, str_replace("\r\n", "\n", Artisan::output())];
    }

    /** @return array<string, string> every table => its rows */
    private function everything(): array
    {
        return collect(Schema::getTableListing(schemaQualified: false))->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->get()->toJson()])->all();
    }
}
