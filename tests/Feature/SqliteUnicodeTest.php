<?php

namespace Tests\Feature;

use App\Filament\Resources\AttributeDefinitions\Pages\ListAttributeDefinitions;
use App\Models\AttributeDefinition;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Support\SqliteUnicode;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-02: the database compares text the way a person reads it. SQLite's own
 * LIKE and LOWER know only the Latin A-Z, so a search typed without the capital letter, or
 * without Czech diacritics, found nothing, in every search of the app at once.
 */
class SqliteUnicodeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A pattern with «%» inside is looked for piece by piece: on a text of megabytes it neither
     * gives up nor takes long, and an escape sign at the end of a pattern matches nothing, as in SQLite.
     */
    public function test_long_texts_and_the_edges_of_a_pattern(): void
    {
        $like = fn (string $value, string $pattern, ?string $escape = null): bool => (bool) ($escape === null
            ? DB::selectOne('select ? like ? as found', [$value, $pattern])
            : DB::selectOne('select ? like ? escape ? as found', [$value, $pattern, $escape]))->found;
        $long = str_repeat('{"step":"открыта страница","note":"Paměť 16 GB","status":"ok"},', 40000);

        $started = microtime(true);
        $this->assertTrue($like('{"status":"x","note":"y","mark":"FINAL"},'.$long, '%status%note%final%'));
        $this->assertFalse($like($long, '%status%note%zzz%'));
        $this->assertTrue($like($long.'ŘADIČ', '%paměť%radic'));
        $this->assertFalse($like(str_repeat('a', 2_000_000), '%a%b%'));
        $this->assertLessThan(5.0, microtime(true) - $started);

        $this->assertFalse($like('abc!', 'abc!', '!'));
        $this->assertTrue($like('abc!', 'abc!!', '!'));
        $this->assertFalse($like('abc', ''));
        $this->assertTrue($like('', ''));
    }

    public function test_like_ignores_the_case_of_any_letter_and_the_diacritics_of_latin_ones(): void
    {
        $like = fn (string $value, string $pattern): bool => (bool) DB::selectOne('select ? like ? as found', [$value, $pattern])->found;

        // Cyrillic, with the capital and without.
        $this->assertTrue($like('Процессор', '%процессор%'));
        $this->assertTrue($like('оперативная память', '%ПАМЯТЬ'));
        // Czech as a buyer types it: without the diacritics, or with them against a plain record.
        $this->assertTrue($like('Paměť RAM', '%pamet%'));
        $this->assertTrue($like('Pamet RAM', 'paměť%'));
        $this->assertTrue($like('Úložiště', 'uloziste'));
        // The same letter written as a letter and its mark apart, and in the middle of a long text.
        $this->assertTrue($like('Paměť', '%pamet%'));
        $this->assertTrue($like(str_repeat('Úložiště kód 512 ', 2000).'ŘADIČ'.str_repeat(' konec', 2000), '%radic%'));
        // «ё» is typed as «е»; «й» and «ї» are letters of their own.
        $this->assertTrue($like('Пётр', '%петр%'));
        $this->assertFalse($like('Майка', '%маика%'));
        $this->assertFalse($like('Київ', '%киів%'));
        // Latin text and codes behave as before.
        $this->assertTrue($like('ThinkPad T14', '%thinkpad%'));
        $this->assertFalse($like('ThinkPad T14', '%thinkpad t15%'));
    }

    public function test_wildcards_and_escape_mean_what_they_mean_in_sqlite(): void
    {
        $like = fn (string $value, string $pattern, ?string $escape = null): bool => (bool) ($escape === null
            ? DB::selectOne('select ? like ? as found', [$value, $pattern])
            : DB::selectOne('select ? like ? escape ? as found', [$value, $pattern, $escape]))->found;

        $this->assertTrue($like('Память 16 ГБ', 'пам_ть%гб'));
        $this->assertFalse($like('Память 16 ГБ', 'пам_ть'));
        $this->assertTrue($like('ab', 'a%b'));
        $this->assertTrue($like('anything', '%'));
        // Without ESCAPE a backslash is a backslash; with it the next sign is taken as written.
        $this->assertTrue($like('100% хлопок', '%100\%%', '\\'));
        $this->assertFalse($like('1000 хлопок', '%100\%%', '\\'));
        $this->assertTrue($like('PM9A1_512', '%9a1!_512', '!'));
        $this->assertFalse($like('PM9A1x512', '%9a1!_512', '!'));
        $this->assertTrue($like('a\\b', 'a\\b'));
        // Nothing is compared with a missing value.
        $this->assertNull(DB::selectOne('select null like ? as found', ['%a%'])->found);
        // A number is compared as the text it is written with.
        $this->assertTrue((bool) DB::selectOne('select 512 like ? as found', ['%51%'])->found);
    }

    /** Decision of 2026-12-22: SQLite names REGEXP and leaves it out; the search of products asks it, as MySQL has it. */
    public function test_an_expression_finds_a_text_by_what_it_says_itself(): void
    {
        $regexp = fn (mixed $value, ?string $expression): ?int => DB::selectOne('select ? regexp ? as found', [$value, $expression])->found;

        $this->assertSame(1, $regexp('Оперативная ПАМЯТЬ', '(?i)память'));
        $this->assertSame(0, $regexp('Оперативная ПАМЯТЬ', 'память'));
        $this->assertSame(1, $regexp('DDR4-3200 / 16 GB', '(?<![0-9])16\\s?GB'));
        $this->assertSame(0, $regexp('DDR4-3200 / 116 GB', '(?<![0-9])16\\s?GB'));
        // A number is read as its text, nothing is compared with a missing value, a broken expression finds nothing.
        $this->assertSame(1, $regexp(512, '^51'));
        $this->assertNull($regexp(null, 'a'));
        $this->assertNull($regexp('a', null));
        $this->assertSame(0, @$regexp('a', '(a'));
    }

    public function test_lower_and_upper_change_the_case_of_any_letter(): void
    {
        $this->assertSame('пётр novák', DB::selectOne('select lower(?) as text', ['Пётр NOVÁK'])->text);
        $this->assertSame('ПЁТР NOVÁK', DB::selectOne('select upper(?) as text', ['Пётр Novák'])->text);
        $this->assertNull(DB::selectOne('select lower(null) as text')->text);
        $this->assertSame(16, DB::selectOne('select lower(16) as text')->text);
    }

    public function test_text_is_folded_the_same_way_outside_the_database(): void
    {
        $this->assertSame('pamet петр їжак', SqliteUnicode::fold('Paměť Пётр Їжак'));
        $this->assertSame('thinkpad', SqliteUnicode::fold('ThinkPad'));
        // What is not text is left alone, only its Latin letters lowered.
        $this->assertSame("a\xff", SqliteUnicode::fold("A\xff"));
    }

    /** What a person meets: a list of the admin finds a Russian name typed in small letters. */
    public function test_a_search_in_the_admin_finds_a_name_typed_without_its_capital(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        $processor = AttributeDefinition::query()->create(['key' => 'test_cpu_line', 'label' => 'Линейка Процессора', 'data_type' => 'text']);
        $other = AttributeDefinition::query()->create(['key' => 'test_lid', 'label' => 'Крышка', 'data_type' => 'text']);

        Livewire::test(ListAttributeDefinitions::class)->searchTable('процессора')
            ->assertCanSeeTableRecords([$processor])->assertCanNotSeeTableRecords([$other]);

        // A supplier found by a lowered name is the same supplier, not a second one.
        Supplier::query()->create(['name' => 'Пётр']);
        $this->assertSame(1, Supplier::query()->whereRaw('LOWER(name) = ?', ['пётр'])->count());
    }
}
