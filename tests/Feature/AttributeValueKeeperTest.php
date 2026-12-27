<?php

namespace Tests\Feature;

use App\Ai\Agents\AttributeValueKeeperAgent;
use App\Jobs\FileCharacteristicValues;
use App\Models\AiRun;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\AttributeValueKeeper;
use App\Services\Catalog\CategoryStandard;
use App\Services\Products\CatalogTextTranslator;
use App\Services\Products\ProductDraftWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/**
 * Decision of 2026-12-02: one spelling per value of a characteristic within a category. Cards
 * are written by whoever researched them, so the memory filter offered «8 GB» and «8GB»,
 * «DDR4» and «DDR4 SDRAM» as separate values. The keeper of values joins the spellings that
 * differ in spaces and case by itself and puts the rest to a model, which may only name a
 * value the category already holds.
 */
class AttributeValueKeeperTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_spellings_that_differ_in_spaces_case_and_signs_are_joined_without_a_model(): void
    {
        AttributeValueKeeperAgent::fake(fn () => throw new RuntimeException('must not be asked'))->preventStrayPrompts();
        $this->ramAsText();
        $spaced = [$this->module(['ram' => '8 GB']), $this->module(['ram' => '8 GB'])];
        $glued = $this->module(['ram' => '8GB']);
        $kit = $this->module(['ram' => '32 GB (2 × 16 GB)']);
        $latin = $this->module(['ram' => '32GB (2 x 16GB)']);
        $other = $this->module(['ram' => '16 GB']);
        // The same spellings on another shelf are that shelf's business.
        $laptop = $this->product('laptops', ['ram' => '8GB']);
        $keeper = app(AttributeValueKeeper::class);

        // Asked only to show: the changes are named and nothing is written.
        $shown = $keeper->fileCategory($this->category('ram'), false, false);
        $this->assertEqualsCanonicalizing([['8GB', '8 GB', 'spelling'], ['32GB (2 x 16GB)', '32 GB (2 x 16GB)', 'spelling']],
            array_map(fn (array $change): array => [$change['from'], $change['to'], $change['by']], $shown));
        $this->assertSame('8GB', $this->value($glued, 'ram')->value);

        $keeper->fileCategory($this->category('ram'), false, true);

        $this->assertSame(['8 GB', '8 gb'], [$this->value($glued, 'ram')->value, $this->value($glued, 'ram')->normalized_value]);
        // Of two spellings carried equally the fuller one stays, and each card keeps its own note (decision of 2026-12-27).
        $this->assertSame('32 GB (2 x 16GB)', $this->value($latin, 'ram')->value);
        $this->assertSame('32 GB (2 × 16 GB)', $this->value($kit, 'ram')->value);
        $this->assertSame('16 GB', $this->value($other, 'ram')->value);
        $this->assertSame('8 GB', $this->value($spaced[0], 'ram')->value);
        $this->assertSame('8GB', $this->value($laptop, 'ram')->value);
        $this->assertSame(0, AiRun::query()->count());
        // A second look finds nothing left to join.
        $this->assertSame([], $keeper->fileCategory($this->category('ram'), false, true));
    }

    public function test_the_model_joins_spellings_of_one_fact_and_may_only_name_a_value_the_category_holds(): void
    {
        $prompts = [];
        AttributeValueKeeperAgent::fake(function (string $prompt) use (&$prompts): array {
            $prompts[] = $prompt;

            return ['verdicts' => [
                ['key' => 'memory_type', 'value' => 'DDR4 SDRAM', 'write_as' => 'DDR4', 'reason' => 'The same generation.'],
                ['key' => 'memory_type', 'value' => 'DDR4', 'write_as' => 'DDR4', 'reason' => 'Itself.'],
                // A spelling nobody wrote is no cell: the value stays as it is.
                ['key' => 'memory_type', 'value' => 'DDR5', 'write_as' => 'DDR 5', 'reason' => 'Invented.'],
                ['key' => 'memory_type', 'value' => 'DDR-T', 'write_as' => 'DDR-T', 'reason' => 'Another technology.'],
                // A value that was not asked about, and a characteristic that was not either.
                ['key' => 'memory_type', 'value' => 'DDR3', 'write_as' => 'DDR4', 'reason' => 'Not a candidate.'],
                ['key' => 'voltage', 'value' => '1.2 V', 'write_as' => 'DDR4', 'reason' => 'Not asked.'],
                // Every «No …» of the characteristic is the one cell «No» (decision of 2026-12-14).
                ['key' => 'buffered', 'value' => 'No', 'write_as' => 'Unbuffered', 'reason' => 'The same answer.'],
                ['key' => 'buffered', 'value' => 'Unbuffered', 'write_as' => 'Unbuffered', 'reason' => 'Itself.'],
            ]];
        })->preventStrayPrompts();
        app(CategoryStandard::class)->syncForm($this->category('ram'), [
            ['attribute_definition_id' => $this->definition('memory_type')->id, 'example' => 'DDR4 / DDR5', 'is_required' => true],
        ]);
        $plain = [$this->module(['memory_type' => 'DDR4', 'buffered' => 'Unbuffered']), $this->module(['memory_type' => 'DDR4', 'buffered' => 'Unbuffered'])];
        $this->value($plain[0], 'memory_type')->update(['translations' => ['cs' => 'DDR4 (cs)', 'uk' => 'DDR4 (uk)']]);
        $long = $this->module(['memory_type' => 'DDR4 SDRAM', 'buffered' => 'No (unbuffered)']);
        $this->value($long, 'memory_type')->update(['translations' => ['cs' => 'DDR4 SDRAM (cs)']]);
        $this->value($long, 'buffered')->update(['translations' => ['cs' => 'Ne']]);
        $fifth = $this->module(['memory_type' => 'DDR5', 'buffered' => 'Unbuffered']);
        $rare = $this->module(['memory_type' => 'DDR-T']);

        $changes = app(AttributeValueKeeper::class)->fileCategory($this->category('ram'), true, true);

        $this->assertEqualsCanonicalizing([['memory_type', 'DDR4 SDRAM', 'DDR4', 'model'], ['buffered', 'No (unbuffered)', 'Unbuffered', 'model']],
            array_map(fn (array $change): array => [$change['key'], $change['from'], $change['to'], $change['by']], $changes));
        $moved = $this->value($long, 'memory_type');
        $this->assertSame(['DDR4', 'ddr4'], [$moved->value, $moved->normalized_value]);
        // The cell's own translations come along; a cell without any leaves the value to the translator.
        $this->assertSame(['cs' => 'DDR4 (cs)', 'uk' => 'DDR4 (uk)'], $moved->translations);
        $this->assertNull($this->value($long, 'buffered')->translations);
        $this->assertSame('DDR5', $this->value($fifth, 'memory_type')->value);
        $this->assertSame('DDR-T', $this->value($rare, 'memory_type')->value);

        // One request for the category: every characteristic with its cells, the example of its form, the candidates.
        $this->assertCount(1, $prompts);
        $request = json_decode($prompts[0], true);
        $type = collect($request['characteristics'])->firstWhere('key', 'memory_type');
        $this->assertSame('DDR4 / DDR5', $type['example']);
        $this->assertSame(['value' => 'DDR4', 'products' => 2], $type['cells'][0]);
        $this->assertEqualsCanonicalizing(['DDR4', 'DDR4 SDRAM', 'DDR5', 'DDR-T'], $type['candidates']);
        $this->assertSame('completed', AiRun::query()->get()->firstWhere(fn (AiRun $run): bool => ($run->activity['stage'] ?? null) === 'attribute_values')?->status);
    }

    public function test_answers_that_go_round_in_a_circle_leave_the_most_carried_spelling(): void
    {
        AttributeValueKeeperAgent::fake(fn (): array => ['verdicts' => [
            ['key' => 'module_type', 'value' => 'RDIMM', 'write_as' => 'Registered DIMM', 'reason' => 'Same.'],
            ['key' => 'module_type', 'value' => 'Registered DIMM', 'write_as' => 'RDIMM', 'reason' => 'Same.'],
            ['key' => 'module_type', 'value' => 'Reg. DIMM', 'write_as' => 'Registered DIMM', 'reason' => 'Same.'],
        ]])->preventStrayPrompts();
        $short = [$this->module(['module_type' => 'RDIMM']), $this->module(['module_type' => 'RDIMM'])];
        $long = $this->module(['module_type' => 'Registered DIMM (RDIMM)']);
        $other = $this->module(['module_type' => 'Reg. DIMM']);

        app(AttributeValueKeeper::class)->fileCategory($this->category('ram'), true, true);

        // A note that is the spelling joined to has nothing left to say: «Registered DIMM (RDIMM)» is «RDIMM».
        foreach ([...$short, $long, $other] as $module) {
            $this->assertSame('RDIMM', $this->value($module, 'module_type')->value);
        }
    }

    public function test_a_product_just_written_is_asked_about_only_for_values_no_other_product_carries(): void
    {
        $prompts = [];
        AttributeValueKeeperAgent::fake(function (string $prompt) use (&$prompts): array {
            $prompts[] = $prompt;

            return ['verdicts' => [['key' => 'memory_type', 'value' => 'DDR4 SDRAM', 'write_as' => 'DDR4', 'reason' => 'The same generation.']]];
        })->preventStrayPrompts();
        $this->module(['memory_type' => 'DDR4', 'ram' => '8 GB', 'data_rate' => '2666 MT/s', 'buffered' => 'Unbuffered']);
        $this->module(['memory_type' => 'DDR5', 'ram' => '16 GB', 'data_rate' => '4800 MT/s', 'buffered' => 'No (unbuffered)']);
        Queue::fake([FileCharacteristicValues::class]);
        $new = $this->module(['memory_type' => 'DDR4 SDRAM', 'ram' => '8GB', 'data_rate' => '3200 MT/s', 'buffered' => 'Unbuffered']);

        (new FileCharacteristicValues($new->id))->handle(app(AttributeValueKeeper::class), app(CatalogTextTranslator::class));

        $this->assertSame('DDR4', $this->value($new, 'memory_type')->value);
        // A number is one row however it is written (decision of 2026-12-17): its card keeps its spelling and nobody is
        // asked about it; a number the shelf has not met is simply new.
        $this->assertSame(['8GB', '8 gb'], [$this->value($new, 'ram')->value, $this->value($new, 'ram')->normalized_value]);
        $this->assertSame('3200 MT/s', $this->value($new, 'data_rate')->value);
        $this->assertCount(1, $prompts);
        $request = json_decode($prompts[0], true);
        // Asked about the new product's own value only: what other products carry is their own business.
        $this->assertSame(['memory_type'], array_column($request['characteristics'], 'key'));
        $this->assertSame(['DDR4 SDRAM'], $request['characteristics'][0]['candidates']);

        // A product whose every value is a cell already costs nothing.
        $known = $this->module(['memory_type' => 'DDR5', 'ram' => '16 GB', 'buffered' => 'Unbuffered']);
        (new FileCharacteristicValues($known->id))->handle(app(AttributeValueKeeper::class), app(CatalogTextTranslator::class));
        $this->assertCount(1, $prompts);
    }

    public function test_a_model_that_does_not_answer_leaves_the_values_as_they_were_written(): void
    {
        AttributeValueKeeperAgent::fake(fn () => throw new RuntimeException('provider down'))->preventStrayPrompts();
        $this->ramAsText();
        $this->module(['memory_type' => 'DDR4', 'ram' => '8 GB']);
        $this->module(['memory_type' => 'DDR5', 'ram' => '16 GB']);
        $new = $this->module(['memory_type' => 'DDR4 SDRAM', 'ram' => '8GB']);

        (new FileCharacteristicValues($new->id))->handle(app(AttributeValueKeeper::class), app(CatalogTextTranslator::class));

        $this->assertSame('DDR4 SDRAM', $this->value($new, 'memory_type')->value);
        // What needs no model is done all the same.
        $this->assertSame('8 GB', $this->value($new, 'ram')->value);
        $this->assertSame('failed', AiRun::query()->latest('id')->value('status'));
        // Asked by hand, the command names the failure instead of reporting a clean shelf.
        $this->artisan('catalog:file-values', ['--model' => true])->assertFailed();
    }

    public function test_the_command_only_shows_until_told_to_write_and_asks_no_model_until_told_to(): void
    {
        AttributeValueKeeperAgent::fake(fn () => throw new RuntimeException('must not be asked'))->preventStrayPrompts();
        $this->ramAsText();
        $this->module(['ram' => '8 GB']);
        $glued = $this->module(['ram' => '8GB']);
        $this->module(['ram' => '8 GB', 'memory_type' => 'DDR4']);
        $this->module(['memory_type' => 'DDR4 SDRAM']);

        $this->artisan('catalog:file-values')->expectsOutputToContain('Можно свести написаний: 1')->assertSuccessful();
        $this->assertSame('8GB', $this->value($glued, 'ram')->value);

        $this->artisan('catalog:file-values', ['--apply' => true, '--category' => ['ram']])->expectsOutputToContain('Сведено написаний: 1')->assertSuccessful();
        $this->assertSame('8 GB', $this->value($glued, 'ram')->value);
        $this->assertSame(0, AiRun::query()->count());
    }

    /**
     * Decision of 2026-12-17: a number is read as a number. Every spelling of one number is one row of
     * the filter by itself, named by the number and its unit, so there is nothing to join and nothing
     * to ask: a join would put one card's note on another. What is no number is filed as before.
     */
    public function test_a_number_is_never_put_to_the_model_nor_joined(): void
    {
        $prompts = [];
        AttributeValueKeeperAgent::fake(function (string $prompt) use (&$prompts): array {
            $prompts[] = $prompt;

            return ['verdicts' => [
                ['key' => 'ram', 'value' => '16 GB', 'write_as' => '8 GB', 'reason' => 'Not a candidate.'],
                ['key' => 'ram', 'value' => 'Eight gigabytes', 'write_as' => '8 GB', 'reason' => 'The same amount.'],
            ]];
        })->preventStrayPrompts();
        $noted = [$this->module(['ram' => '8 GB DDR4 (1 × 8 GB)']), $this->module(['ram' => '8 GB DDR4 (1 × 8 GB)'])];
        $this->value($noted[0], 'ram')->update(['translations' => ['cs' => '8 GB DDR4 (1 × 8 GB) (cs)']]);
        $glued = $this->module(['ram' => '8GB']);
        $more = $this->module(['ram' => '16 GB']);
        $kits = [$this->module(['ram' => '2 × 8 GB']), $this->module(['ram' => '2x8 GB'])];
        $words = $this->module(['ram' => 'Eight gigabytes']);

        $changes = app(AttributeValueKeeper::class)->fileCategory($this->category('ram'), true, true);

        $ram = collect(json_decode($prompts[0], true)['characteristics'])->firstWhere('key', 'ram');
        // The model sees a number's row as the number, never as the spelling most of its cards carry.
        $this->assertSame([['value' => '8 GB', 'products' => 3], ['value' => '2 × 8 GB', 'products' => 2], ['value' => '16 GB', 'products' => 1],
            ['value' => 'Eight gigabytes', 'products' => 1]], $ram['cells']);
        $this->assertEqualsCanonicalizing(['2 × 8 GB', 'Eight gigabytes'], $ram['candidates']);
        $this->assertEqualsCanonicalizing([['2x8 GB', '2 × 8 GB', 'spelling'], ['Eight gigabytes', '8 GB (Eight gigabytes)', 'model']],
            array_map(fn (array $change): array => [$change['from'], $change['to'], $change['by']], $changes));
        // Every card keeps its number as written, its note and its translations.
        $this->assertSame(['8GB', '8 gb'], [$this->value($glued, 'ram')->value, $this->value($glued, 'ram')->normalized_value]);
        $this->assertSame(['8 GB DDR4 (1 × 8 GB)', ['cs' => '8 GB DDR4 (1 × 8 GB) (cs)']],
            [$this->value($noted[0], 'ram')->value, $this->value($noted[0], 'ram')->translations]);
        $this->assertSame('16 GB', $this->value($more, 'ram')->value);
        // A value that is no number joins with its own words as the note (decision of 2026-12-27): no other card's note comes along.
        $joined = $this->value($words, 'ram');
        $this->assertSame(['8 GB (Eight gigabytes)', '8 gb', 8.0, null], [$joined->value, $joined->normalized_value, (float) $joined->numeric_value, $joined->translations]);
        $this->assertSame('2 × 8 GB', $this->value($kits[1], 'ram')->value);
    }

    public function test_a_card_added_to_is_handed_to_the_keeper_of_values(): void
    {
        Queue::fake([FileCharacteristicValues::class]);
        $module = $this->module(['ram' => '8 GB']);

        app(ProductDraftWorkflow::class)->addSpecifications($module, [['key' => 'memory_type', 'name' => 'Memory type', 'value' => 'DDR4 SDRAM']]);

        Queue::assertPushed(FileCharacteristicValues::class, fn (FileCharacteristicValues $job): bool => $job->productId === $module->id);
    }

    /**
     * Decision of 2026-12-14: «Да» and «Нет» are not text. Every answer of a characteristic is one
     * cell, whatever note its card carries, and the model sees the cell as the answer itself: the
     * spelling most cards happen to carry would name it after one card's note.
     */
    public function test_a_yes_no_cell_is_shown_to_the_model_as_the_bare_answer_and_what_joins_it_keeps_its_words(): void
    {
        $prompts = [];
        AttributeValueKeeperAgent::fake(function (string $prompt) use (&$prompts): array {
            $prompts[] = $prompt;

            return ['verdicts' => [
                ['key' => 'xmp_support', 'value' => 'XMP 3.0', 'write_as' => 'Yes', 'reason' => 'Names the profile it supports.'],
                ['key' => 'xmp_support', 'value' => 'Yes', 'write_as' => 'Yes', 'reason' => 'Itself.'],
                ['key' => 'ecc_memory', 'value' => 'Non-ECC', 'write_as' => 'No', 'reason' => 'Says ECC is not there.'],
            ]];
        })->preventStrayPrompts();
        $noted = [$this->module(['xmp_support' => 'Yes, XMP 3.0', 'ecc_memory' => 'No']), $this->module(['xmp_support' => 'Yes, XMP 3.0', 'ecc_memory' => 'No (non-ECC)'])];
        $bare = $this->module(['xmp_support' => 'Yes', 'ecc_memory' => 'Yes, ECC']);
        $named = $this->module(['xmp_support' => 'XMP 3.0', 'ecc_memory' => 'Non-ECC']);
        $this->value($named, 'xmp_support')->update(['translations' => ['cs' => 'XMP 3.0', 'uk' => 'XMP 3.0 (uk)']]);
        $none = $this->module(['xmp_support' => 'No']);

        $changes = app(AttributeValueKeeper::class)->fileCategory($this->category('ram'), true, true);

        $request = json_decode($prompts[0], true);
        $xmp = collect($request['characteristics'])->firstWhere('key', 'xmp_support');
        $this->assertSame([['value' => 'Yes', 'products' => 3], ['value' => 'XMP 3.0', 'products' => 1], ['value' => 'No', 'products' => 1]], $xmp['cells']);
        $this->assertEqualsCanonicalizing(['Yes', 'XMP 3.0', 'No'], $xmp['candidates']);

        // Into an answer nothing is lost: the row keeps its own words as the note, in every language it had.
        $joined = $this->value($named, 'xmp_support');
        $this->assertSame(['Yes (XMP 3.0)', 'yes', true], [$joined->value, $joined->normalized_value, $joined->boolean_value]);
        $this->assertSame(['cs' => 'Ano (XMP 3.0)', 'uk' => 'Так (XMP 3.0 (uk))'], $joined->translations);
        // A row that had no translation gets none: the translator writes it, never another card's note.
        $non = $this->value($named, 'ecc_memory');
        $this->assertSame(['No (Non-ECC)', 'no', null], [$non->value, $non->normalized_value, $non->translations]);
        // The answers already there are as their cards wrote them.
        $this->assertSame('Yes, XMP 3.0', $this->value($noted[0], 'xmp_support')->value);
        $this->assertSame('Yes', $this->value($bare, 'xmp_support')->value);
        $this->assertSame('No', $this->value($none, 'xmp_support')->value);
        $this->assertEqualsCanonicalizing([['xmp_support', 'XMP 3.0', 'Yes (XMP 3.0)'], ['ecc_memory', 'Non-ECC', 'No (Non-ECC)']],
            array_map(fn (array $change): array => [$change['key'], $change['from'], $change['to']], $changes));
    }

    /**
     * Decision of 2026-12-14: a yes/no cell is all the answers of a characteristic, each with its
     * card's note. When the model says the answer is a word of the form, only the rows that say no
     * more than that word go; a note that says something else is a fact of its card and stays.
     */
    public function test_out_of_a_yes_no_cell_goes_only_what_repeats_the_cell_it_goes_to(): void
    {
        AttributeValueKeeperAgent::fake(fn (): array => ['verdicts' => [
            ['key' => 'buffered', 'value' => 'No', 'write_as' => 'Unbuffered', 'reason' => 'Not buffered is unbuffered.'],
            ['key' => 'ecc_memory', 'value' => 'Yes', 'write_as' => 'ECC', 'reason' => 'The example writes ECC.'],
        ]])->preventStrayPrompts();
        $plain = [$this->module(['buffered' => 'Unbuffered']), $this->module(['buffered' => 'Unbuffered'])];
        $repeating = collect(['No', 'No (unbuffered)', 'No — unbuffered', 'No (Unbuffered)'])
            ->map(fn (string $value): Product => $this->module(['buffered' => $value]));
        $registered = $this->module(['buffered' => 'Registered (buffered)']);
        $word = [$this->module(['ecc_memory' => 'ECC']), $this->module(['ecc_memory' => 'ECC'])];
        $yes = $this->module(['ecc_memory' => 'Yes, ECC']);
        $support = $this->module(['ecc_memory' => 'Yes, requires motherboard support']);
        $registeredEcc = $this->module(['ecc_memory' => 'Yes, registered ECC']);
        $this->value($word[0], 'ecc_memory')->update(['translations' => ['cs' => 'ECC (cs)']]);

        $changes = app(AttributeValueKeeper::class)->fileCategory($this->category('ram'), true, true);

        foreach ($repeating as $module) {
            $this->assertSame(['Unbuffered', 'unbuffered', null], [$this->value($module, 'buffered')->value,
                $this->value($module, 'buffered')->normalized_value, $this->value($module, 'buffered')->boolean_value]);
        }
        $this->assertSame('Registered (buffered)', $this->value($registered, 'buffered')->value);
        // The cell's own spelling and translation come along, as with any spelling of a cell.
        $this->assertSame(['ECC', ['cs' => 'ECC (cs)']], [$this->value($yes, 'ecc_memory')->value, $this->value($yes, 'ecc_memory')->translations]);
        // A note that says more than the word is a fact of its card: it stays where it is.
        $this->assertSame(['Yes, requires motherboard support', 'yes'], [$this->value($support, 'ecc_memory')->value, $this->value($support, 'ecc_memory')->normalized_value]);
        $this->assertSame('Yes, registered ECC', $this->value($registeredEcc, 'ecc_memory')->value);
        // Each spelling that moved is named as it was written.
        $this->assertEqualsCanonicalizing([['No', 'Unbuffered', 1], ['No (unbuffered)', 'Unbuffered', 1], ['No — unbuffered', 'Unbuffered', 1],
            ['No (Unbuffered)', 'Unbuffered', 1], ['Yes, ECC', 'ECC', 1]],
            array_map(fn (array $change): array => [$change['from'], $change['to'], $change['rows']], $changes));
    }

    public function test_yes_and_no_are_never_joined_whatever_the_model_answers(): void
    {
        AttributeValueKeeperAgent::fake(fn (): array => ['verdicts' => [
            ['key' => 'rgb_lighting', 'value' => 'No', 'write_as' => 'Yes', 'reason' => 'Wrong.'],
            ['key' => 'rgb_lighting', 'value' => 'Yes', 'write_as' => 'No', 'reason' => 'Wrong again.'],
        ]])->preventStrayPrompts();
        $lit = [$this->module(['rgb_lighting' => 'Yes — ARGB light bar']), $this->module(['rgb_lighting' => 'Yes'])];
        $dark = $this->module(['rgb_lighting' => 'No']);

        $this->assertSame([], app(AttributeValueKeeper::class)->fileCategory($this->category('ram'), true, true));

        $this->assertSame(['Yes — ARGB light bar', 'Yes', 'No'], [$this->value($lit[0], 'rgb_lighting')->value,
            $this->value($lit[1], 'rgb_lighting')->value, $this->value($dark, 'rgb_lighting')->value]);
    }

    public function test_texts_that_differ_only_in_their_notes_are_one_cell_shown_without_them_and_nothing_is_asked_about_it(): void
    {
        AttributeValueKeeperAgent::fake(fn () => throw new RuntimeException('must not be asked'))->preventStrayPrompts();
        $this->module(['module_type' => 'RDIMM']);
        $noted = $this->module(['module_type' => 'RDIMM (registered DIMM)']);

        $this->assertSame([], app(AttributeValueKeeper::class)->fileCategory($this->category('ram'), true, true));
        $this->assertSame([], app(AttributeValueKeeper::class)->fileProduct($noted));

        $this->assertSame('RDIMM (registered DIMM)', $this->value($noted, 'module_type')->value);
        $this->assertSame(0, AiRun::query()->count());
    }

    public function test_a_text_that_takes_another_spelling_keeps_the_note_of_its_own_card(): void
    {
        $prompts = [];
        AttributeValueKeeperAgent::fake(function (string $prompt) use (&$prompts): array {
            $prompts[] = $prompt;

            return ['verdicts' => [['key' => 'voltage', 'value' => '1.35 volts DC', 'write_as' => '1.35 V', 'reason' => 'Same.']]];
        })->preventStrayPrompts();
        $plain = $this->module(['voltage' => '1.35 V']);
        $this->value($plain, 'voltage')->update(['translations' => ['cs' => '1,35 V', 'uk' => '1,35 В']]);
        $this->module(['voltage' => '1.35 V (EXPO profile)']);
        $words = $this->module(['voltage' => '1.35 volts DC (XMP profile)']);
        $this->value($words, 'voltage')->update(['translations' => ['cs' => '1,35 voltu DC (profil XMP)']]);
        $keeper = app(AttributeValueKeeper::class);

        $shown = $keeper->fileCategory($this->category('ram'), true, false);

        $asked = collect(json_decode($prompts[0], true)['characteristics'])->firstWhere('key', 'voltage');
        $this->assertSame([['value' => '1.35 V', 'products' => 2], ['value' => '1.35 volts DC', 'products' => 1]], $asked['cells']);
        $this->assertSame([['1.35 volts DC (XMP profile)', '1.35 V (XMP profile)']], array_map(fn (array $change): array => [$change['from'], $change['to']], $shown));
        // What was shown is what is written, with its note in the language both sides have.
        $this->assertCount(1, $keeper->joinShown($this->category('ram'), $shown));
        $joined = $this->value($words, 'voltage');
        $this->assertSame(['1.35 V (XMP profile)', '1.35 v', ['cs' => '1,35 V (profil XMP)']], [$joined->value, $joined->normalized_value, $joined->translations]);
    }

    public function test_a_text_joined_to_a_number_keeps_its_words_as_the_note(): void
    {
        AttributeValueKeeperAgent::fake(fn (): array => ['verdicts' => [
            ['key' => 'data_rate', 'value' => 'DDR4-3200 / PC4-25600', 'write_as' => '3200 MT/s', 'reason' => 'One speed.']]])->preventStrayPrompts();
        $this->module(['data_rate' => '3200 MHz']);
        $words = $this->module(['data_rate' => 'DDR4-3200 / PC4-25600']);
        $this->value($words, 'data_rate')->update(['translations' => ['cs' => 'DDR4-3200 nebo PC4-25600']]);

        $changes = app(AttributeValueKeeper::class)->fileCategory($this->category('ram'), true, true);

        $this->assertSame([['DDR4-3200 / PC4-25600', '3200 MT/s (DDR4-3200 / PC4-25600)']], array_map(fn (array $change): array => [$change['from'], $change['to']], $changes));
        $joined = $this->value($words, 'data_rate');
        $this->assertSame(['3200 MT/s (DDR4-3200 / PC4-25600)', '3200 mt/s', '3200.0000', 'MT/s', ['cs' => '3200 MT/s (DDR4-3200 nebo PC4-25600)']],
            [$joined->value, $joined->normalized_value, $joined->numeric_value, $joined->unit, $joined->translations]);
        // The list of corrections does the same, and leaves the words out when it says they only repeat the number.
        $more = [$this->module(['data_rate' => 'PC4-25600']), $this->module(['data_rate' => 'DDR4-3200'])];
        $join = fn (string $from, bool $note): array => app(AttributeValueKeeper::class)->join($this->category('ram'), $this->definition('data_rate'), $from, '3200 MT/s', $note);
        $this->assertSame('3200 MT/s (PC4-25600)', $join('PC4-25600', true)['to']);
        $join('DDR4-3200', false);
        $this->assertSame(['3200 MT/s (PC4-25600)', '3200 MT/s'], array_map(fn (Product $module): string => $this->value($module, 'data_rate')->value, $more));
    }

    public function test_a_value_of_a_number_characteristic_that_is_no_number_is_a_cell_with_its_note_and_never_loses_it_to_a_join(): void
    {
        $noted = '6000 MHz (XMP; base 4800 MHz)';
        $prompts = [];
        AttributeValueKeeperAgent::fake(function (string $prompt) use (&$prompts, $noted): array {
            $prompts[] = $prompt;

            return ['verdicts' => [['key' => 'data_rate', 'value' => $noted, 'write_as' => 'Up to the board', 'reason' => 'Same.']]];
        })->preventStrayPrompts();
        $this->module(['data_rate' => 'Up to the board']);
        $this->module(['data_rate' => 'Up to the board']);
        $module = $this->module(['data_rate' => $noted]);

        $this->assertSame([], app(AttributeValueKeeper::class)->fileCategory($this->category('ram'), true, true));

        $this->assertContains(['value' => $noted, 'products' => 1], collect(json_decode($prompts[0], true)['characteristics'])->firstWhere('key', 'data_rate')['cells']);
        $this->assertSame([$noted, mb_strtolower($noted)], [$this->value($module, 'data_rate')->value, $this->value($module, 'data_rate')->normalized_value]);
    }

    public function test_the_keepers_instruction_calls_a_repeated_notation_one_fact_and_leaves_the_note_to_the_card(): void
    {
        $instructions = (string) (new AttributeValueKeeperAgent)->instructions();

        $this->assertStringNotContainsString('tells more than the other', $instructions);
        $this->assertStringContainsString('"DDR4-3200", "PC4-25600" and "3200 MT/s" are one speed', $instructions);
        $this->assertStringContainsString('A note in round brackets after a value', $instructions);
    }

    public function test_what_two_spellings_have_in_common(): void
    {
        $tight = AttributeValueKeeper::tight(...);

        $this->assertSame($tight('8 GB'), $tight('8gb'));
        $this->assertSame($tight('32 GB (2 × 16 GB)'), $tight('32GB (2 x 16GB)'));
        $this->assertSame($tight('2 × 16 GB'), $tight('2*16 GB'));
        $this->assertSame($tight('2 × 16 GB'), $tight('2 х 16 GB'));
        $this->assertSame($tight('SO-DIMM'), $tight('so–dimm'));
        // A letter inside a name is not a multiplication sign, and a number is a number.
        $this->assertNotSame($tight('RTX 4060'), $tight('RT× 4060'));
        $this->assertSame('1rx8', $tight('1Rx8'));
        $this->assertNotSame($tight('8 GB'), $tight('16 GB'));
        $this->assertNotSame($tight('260'), $tight('260-pin'));
    }

    private function module(array $values): Product
    {
        return $this->product('ram', $values);
    }

    /** @param  array<string, string>  $values  key => value, written on the product */
    private function product(string $category, array $values): Product
    {
        $number = ++$this->sequence;
        $product = Product::query()->create(['title' => 'Value fixture '.$number, 'category_id' => $this->category($category)->id,
            'product_type' => $category === 'laptops' ? 'laptop' : 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);
        $product->variants()->create(['condition' => 'new', 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock',
            'is_default' => true, 'is_active' => true, 'price' => 1000]);
        foreach ($values as $key => $value) {
            AttributeValue::query()->create(['attribute_definition_id' => $this->definition($key)->id, 'product_id' => $product->id, 'value' => $value]);
        }

        return $product;
    }

    /** Memory written as text: the spellings of a number characteristic are one row by themselves (decision of 2026-12-17). */
    private function ramAsText(): void
    {
        $this->definition('ram')->update(['data_type' => 'text', 'default_unit' => null]);
    }

    private function definition(string $key): AttributeDefinition
    {
        return AttributeDefinition::query()->firstOrCreate(['key' => $key], ['label' => $key, 'data_type' => 'text', 'is_filterable' => true]);
    }

    private function category(string $slug): Category
    {
        return Category::query()->where('slug', $slug)->firstOrFail();
    }

    private function value(Product $product, string $key): AttributeValue
    {
        return AttributeValue::query()->where('product_id', $product->id)->where('attribute_definition_id', $this->definition($key)->id)->sole();
    }
}
