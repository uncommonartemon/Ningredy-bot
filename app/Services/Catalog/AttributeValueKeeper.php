<?php

namespace App\Services\Catalog;

use App\Ai\Agents\AttributeValueKeeperAgent;
use App\Models\AiRun;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Ai\AiSettings;
use App\Services\Products\CatalogLocales;
use App\Services\Products\ManualProductAttributes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The keeper of values (decision of 2026-12-02): one spelling per value of a characteristic on
 * a shelf - the products of one category. Cards are written by whoever researched them, and one
 * fact came as «8 GB» and «8GB», as «DDR4» and «DDR4 SDRAM»; the buyer's filter then offered
 * every spelling as a value of its own.
 *
 * A value is a cell of the shelf. A value that is a cell written another way takes the cell's
 * spelling: spellings that differ only in spaces, case, dashes or the multiplication sign are
 * joined here, without a model; the rest is put to a model, which may only choose a cell that
 * exists. A value the shelf has not met stays as written and becomes a cell. What the model
 * could not answer is left as it was: nothing is lost, the filter has one row more.
 *
 * The cells «Yes» and «No» hold every answer of a characteristic, each with its card's own note
 * (YesNo, decision of 2026-12-14). A row joined to an answer keeps its words as the note; out of
 * an answer goes only a row that repeats the cell it goes to; «Yes» and «No» are never one cell.
 *
 * A number is one cell however it is written (Measure, decision of 2026-12-17), named by the number
 * and its unit: it is never put to the model and never joined. A value of the characteristic that is
 * no number is filed as any other; joined to a number it keeps its words as the note.
 *
 * The note of a text, its final brackets, makes no cell either (TextValue, decision of 2026-12-27): «RDIMM (registered
 * DIMM)» is the cell «RDIMM». Cells are compared and shown to the model without notes, and a row that takes another
 * spelling keeps the note of its own card.
 */
class AttributeValueKeeper
{
    /** A longer value is prose (a list of ports, a sentence), not something a filter offers. */
    public const int LONGEST = 60;

    /** Cells of one characteristic shown to the model, the most carried first. */
    public const int CELLS = 40;

    /** Candidates in one request: the answer has to fit the model's output. */
    public const int CANDIDATES = 80;

    public function __construct(private readonly AiSettings $settings, private readonly CategoryStandard $standard) {}

    /**
     * A product that has just been written: its values that no other product of its category
     * carries are checked against the cells of the shelf.
     *
     * @return list<array{category: string, key: string, name: string, from: string, to: string, rows: int, by: string}>
     */
    public function fileProduct(Product $product): array
    {
        $category = $product->category()->first();

        return $category === null ? [] : $this->file($category, $product, true, true);
    }

    /**
     * A whole shelf. Without $ask only the spellings that differ in spaces and case are joined;
     * without $apply the changes are returned and nothing is written. What was only shown is
     * written later by joinShown(), which finds it by the cells each change names.
     *
     * @return list<array{category: string, key: string, name: string, from: string, to: string, from_cell: string, to_cell: string, rows: int, by: string, products: list<int>}>
     */
    public function fileCategory(Category $category, bool $ask, bool $apply): array
    {
        return $this->file($category, null, $ask, $apply, true);
    }

    /**
     * Changes a person was shown and agreed to (decision of 2026-12-22, `ValuesPass`), each as fileCategory() returned it.
     * They are looked for on the shelf as it is now and written by the same rules, without a model, and only where both
     * cells still stand and the change still reads as it was shown: the same words become the same words. A change that
     * is not among those returned was not written.
     *
     * @param  list<array{key: string, from: string, to: string, from_cell: string, to_cell: string, by: string}>  $shown
     * @return list<array{category: string, key: string, name: string, from: string, to: string, from_cell: string, to_cell: string, rows: int, by: string, products: list<int>}>
     */
    public function joinShown(Category $category, array $shown): array
    {
        $shelf = $this->shelf($category);
        $definitions = $shelf->map(fn (Collection $cells): string => (string) $cells->first()['definition']->key)->flip();
        [$joins, $agreed] = [[], []];
        foreach ($shown as $change) {
            $definitionId = $definitions->get($change['key']);
            if ($definitionId !== null) {
                $joins[$definitionId][$change['from_cell']] = ['to' => $change['to_cell'], 'by' => $change['by']];
                $agreed[self::mark($change)] = true;
            }
        }

        return $this->write($category, $shelf, $joins, true, $agreed);
    }

    /**
     * What a change was shown as: which words of which cell become which.
     *
     * @param  array{key: string, from: string, to: string, from_cell: string, to_cell: string}  $change
     */
    public static function mark(array $change): string
    {
        return implode("\0", [$change['key'], $change['from_cell'], $change['to_cell'], $change['from'], $change['to']]);
    }

    /**
     * A join somebody decided (decision of 2026-12-19, `catalog:corrections`): the rows of one category whose value is
     * written exactly `$from` take the spelling of the rows written exactly `$to`, as a join by the model does - the
     * target's spelling, typed fields and translations - and by the keeper's rules: into «Yes» or «No», or into a number
     * from a value that is none, a row keeps its own words as the note (without `$note` the words go: they only repeated
     * the target); out of an answer goes only a row that repeats the value it goes to; «Yes» and «No» are never one. Any characteristic, filterable or not. With
     * `$rename` the spelling `$to` need not exist yet: the rows are rewritten to it, with the translations given by hand;
     * when it exists the join is an ordinary one, and the translations given fill only languages the joined rows lack.
     *
     * @param  array<string, string>  $translations  locale => the text of `$to` in that language, written by hand
     * @return array{rows: int, to: string, products: list<int>, refused: ?string} how many rows changed, what they say now and
     *                                                                             whose they are, or why none did
     */
    public function join(Category $category, AttributeDefinition $definition, string $from, string $to, bool $note = true,
        bool $rename = false, array $translations = []): array
    {
        [$from, $to] = [trim($from), trim($to)];
        $refused = fn (string $why): array => ['rows' => 0, 'to' => $to, 'products' => [], 'refused' => $why];
        if ($from === $to) {
            return $refused('обе стороны одинаковы');
        }
        $shelf = $this->rowsOf($category, $definition);
        $source = $shelf->filter(fn (AttributeValue $value): bool => trim((string) $value->value) === $from)->values();
        $target = $shelf->filter(fn (AttributeValue $value): bool => trim((string) $value->value) === $to)->values();
        if ($source->isEmpty()) {
            return $refused('в категории нет значения «'.$from.'»');
        }
        $products = $source->map(fn (AttributeValue $value): int => (int) ($value->product_id ?? $value->variant?->product_id))
            ->unique()->values()->all();
        $digits = $definition->data_type === 'boolean';
        [$fromAnswer, $toAnswer] = [YesNo::read($from, $digits), YesNo::read($to, $digits)];
        if ($fromAnswer !== null && $toAnswer !== null) {
            return $refused('обе стороны — ответы «Да»/«Нет»: это уже одна строка фильтра или два разных ответа, перепишите само значение');
        }
        if ($target->isEmpty() && ! $rename) {
            return $refused('в категории нет значения «'.$to.'»');
        }
        // A characteristic that repeats a column never says otherwise than the column, and the condition is never one
        // (RepeatedColumns): a row the value's own guard would refuse refuses the line before anything is written.
        foreach (in_array($definition->key, RepeatedColumns::KEYS, true) ? $source : [] as $value) {
            $refusal = RepeatedColumns::refusal($definition->key, $to, $value->product_id === null ? null : (int) $value->product_id,
                $value->product_variant_id === null ? null : (int) $value->product_variant_id);
            if ($refusal !== null) {
                return $refused($refusal);
            }
        }
        if ($toAnswer !== null) {
            if (! YesNo::bare($to, $digits)) {
                return $refused('«'.$to.'» — ответ с пометкой: в ответ соединяют с «'.YesNo::word($toAnswer, CatalogLocales::CONTENT_SOURCE).'», пометкой остаются слова самой строки');
            }
            $this->answer($source->modelKeys(), $toAnswer, $note);

            return ['rows' => $source->count(), 'to' => (string) AttributeValue::query()->find($source->first()->id)?->value,
                'products' => $products, 'refused' => null];
        }
        // Out of an answer only what repeats the value it goes to: «No (unbuffered)» is «Unbuffered», «Yes, requires
        // motherboard support» stays an answer with its note. A fact never leaves a card.
        if ($fromAnswer !== null && ! YesNo::bare($from, $digits) && self::tight((string) YesNo::note($from)) !== self::tight($to)) {
            return $refused('пометка «'.YesNo::note($from).'» потерялась бы: из ответа уходит только значение, которое повторяет то, куда идёт');
        }
        if ($target->isEmpty()) {
            // A spelling nobody wrote yet: the rows are rewritten to it as a person types a value.
            foreach ($source as $value) {
                $typed = app(ManualProductAttributes::class)->normalize(['attribute_definition_id' => $definition->id, 'value' => $to, 'unit' => $value->unit]) ?? [];
                $value->update([...array_intersect_key($typed, array_flip(['value', 'normalized_value', 'numeric_value', 'boolean_value', 'unit'])),
                    'translations' => $translations === [] ? null : $translations]);
            }

            return ['rows' => $source->count(), 'to' => $to, 'products' => $products, 'refused' => null];
        }
        // Out of a text into a number the words stay as the note; a number that is another spelling of a number has none to keep.
        $isNumber = fn (Collection $rows): bool => $definition->data_type === 'number' && $rows->first()->numeric_value !== null;
        if ($note && $isNumber($target) && ! $isNumber($source)) {
            $number = Measure::label((string) $target->first()->normalized_value, CatalogLocales::CONTENT_SOURCE, $definition->default_unit);
            $this->asNumber($source->modelKeys(), $number, $target->first()->unit);

            return ['rows' => $source->count(), 'to' => (string) AttributeValue::query()->find($source->first()->id)?->value,
                'products' => $products, 'refused' => null];
        }
        $this->move($source->modelKeys(), ['value' => $to, 'rows' => $target->modelKeys()], false);
        if ($translations !== []) {
            AttributeValue::query()->whereIn('id', $source->modelKeys())->get()->each(function (AttributeValue $value) use ($translations): void {
                $lacking = array_diff_key($translations, array_filter((array) ($value->translations ?? []), fn (mixed $text): bool => is_string($text) && trim($text) !== ''));
                if ($lacking !== []) {
                    $value->update(['translations' => [...((array) ($value->translations ?? [])), ...$lacking]]);
                }
            });
        }

        return ['rows' => $source->count(), 'to' => $to, 'products' => $products, 'refused' => null];
    }

    /**
     * Every value of one characteristic on the products of one category, the product's own and its configurations'.
     *
     * @return Collection<int, AttributeValue>
     */
    private function rowsOf(Category $category, AttributeDefinition $definition): Collection
    {
        $products = Product::query()->where('category_id', $category->id)->select('id');

        return AttributeValue::query()->with('variant:id,product_id')->where('attribute_definition_id', $definition->id)
            ->where(fn ($query) => $query->whereIn('product_id', $products)
                ->orWhereIn('product_variant_id', ProductVariant::query()->whereIn('product_id', $products)->select('id')))
            ->orderBy('id')->get();
    }

    /** What two spellings of one value have in common: no case, no spaces, one dash, one multiplication sign. */
    public static function tight(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = (string) preg_replace('/(?<=[\d\s])[x×х*](?=\s*\d)/u', '×', $value);
        $value = strtr($value, ['–' => '-', '—' => '-', '‑' => '-', '‐' => '-', '−' => '-']);

        return (string) preg_replace('/[\s\x{00A0}]+/u', '', $value);
    }

    /** @return list<array<string, mixed>> */
    private function file(Category $category, ?Product $only, bool $ask, bool $apply, bool $rethrow = false): array
    {
        $shelf = $this->shelf($category);
        $joins = [];
        $questions = [];
        foreach ($shelf as $definitionId => $cells) {
            if ($cells->count() < 2) {
                continue;
            }
            // Spellings of one value: the most carried one stays, the fuller of equals, the one with the proper sign.
            foreach ($cells->reject(fn (array $cell): bool => $cell['number'])->groupBy(fn (array $cell): string => self::tight($cell['value'])) as $same) {
                if ($same->count() < 2 || ($only !== null && ! $same->contains(fn (array $cell): bool => in_array($only->id, $cell['products'], true)))) {
                    continue;
                }
                $kept = $same->sort(fn (array $left, array $right): int => count($right['products']) <=> count($left['products'])
                    ?: mb_strlen($right['value']) <=> mb_strlen($left['value'])
                    ?: str_contains($right['value'], '×') <=> str_contains($left['value'], '×') ?: strcmp($left['value'], $right['value']))->first();
                foreach ($same as $cell) {
                    if ($cell['normalized'] !== $kept['normalized']) {
                        $joins[$definitionId][$cell['normalized']] = ['to' => $kept['normalized'], 'by' => 'spelling'];
                    }
                }
            }
            if (! $ask) {
                continue;
            }
            $standing = $this->joined($cells, $joins[$definitionId] ?? []);
            $candidates = $standing->filter(fn (array $cell): bool => ! $cell['number'] && ($only === null
                || ($cell['products'] === [$only->id] && preg_match('/^\d+(?:[.,]\d+)?\s*[\p{L}\/°%"″]{0,8}$/u', $cell['value']) !== 1)));
            if ($standing->count() < 2 || $candidates->isEmpty()) {
                continue;
            }
            $questions[$definitionId] = ['cells' => $standing, 'candidates' => $candidates->values()];
        }

        foreach ($this->answers($category, $questions, $rethrow) as $definitionId => $answers) {
            foreach ($this->withoutCircles($answers, $questions[$definitionId]['cells']) as $from => $to) {
                $joins[$definitionId][$from] = ['to' => $to, 'by' => 'model'];
            }
        }

        return $this->write($category, $shelf, $joins, $apply);
    }

    /**
     * The shelf: for every filterable characteristic, its cells - a value as most cards spell it,
     * the products that carry it, the rows that hold it and how each row is written. A yes/no
     * cell is the answer itself, «Yes» or «No» (decision of 2026-12-14), and a number's cell the
     * number with its unit, «16 GB» (decision of 2026-12-17): the spelling most of its cards carry
     * would name it after one card's note («Yes, XMP 3.0», «16 GB DDR5 (2 × 8 GB)»). A text's cell is named without
     * the notes of its cards.
     *
     * @return Collection<int, Collection<int, array{normalized: string, value: string, number: bool, products: list<int>, rows: list<int>, owners: array<int, int>, written: array<int, string>, definition: object}>>
     */
    private function shelf(Category $category): Collection
    {
        return DB::table('attribute_values')
            ->join('attribute_definitions', 'attribute_definitions.id', '=', 'attribute_values.attribute_definition_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'attribute_values.product_variant_id')
            ->join('products', 'products.id', '=', DB::raw('COALESCE(attribute_values.product_id, product_variants.product_id)'))
            ->where('attribute_definitions.is_filterable', true)
            ->whereNotIn('attribute_definitions.key', AttributeDefinition::IDENTIFIER_KEYS)
            // The brand, the condition and the colour are filtered by their columns, never by these values (RepeatedColumns).
            ->whereNotIn('attribute_definitions.key', RepeatedColumns::KEYS)
            ->whereNotNull('attribute_values.normalized_value')->where('attribute_values.normalized_value', '!=', '')
            ->where('products.category_id', $category->id)
            ->orderBy('attribute_values.id')
            ->get(['attribute_values.id', 'attribute_values.value', 'attribute_values.normalized_value', 'attribute_values.numeric_value',
                'products.id as product_id', 'attribute_definitions.id as definition_id', 'attribute_definitions.key', 'attribute_definitions.label',
                'attribute_definitions.data_type', 'attribute_definitions.default_unit'])
            ->filter(fn (object $row): bool => mb_strlen(FilterCell::bare((string) $row->value, $row->data_type)) <= self::LONGEST)
            ->groupBy('definition_id')
            ->map(fn (Collection $rows): Collection => $rows->groupBy(fn (object $row): string => (string) $row->normalized_value)
                ->map(fn (Collection $same, string $normalized): array => [
                    'normalized' => $normalized,
                    'value' => match (true) {
                        ($answer = YesNo::ofKey($normalized)) !== null => YesNo::word($answer, CatalogLocales::CONTENT_SOURCE),
                        self::number($same->first()) => Measure::label($normalized, CatalogLocales::CONTENT_SOURCE, $same->first()->default_unit),
                        default => (string) $same->countBy(fn (object $row): string => FilterCell::bare((string) $row->value, $row->data_type))->sortDesc()->keys()->first(),
                    },
                    'number' => self::number($same->first()),
                    'products' => $same->pluck('product_id')->map(fn (mixed $id): int => (int) $id)->unique()->values()->all(),
                    'rows' => $same->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
                    'owners' => $same->mapWithKeys(fn (object $row): array => [(int) $row->id => (int) $row->product_id])->all(),
                    'written' => $same->mapWithKeys(fn (object $row): array => [(int) $row->id => trim((string) $row->value)])->all(),
                    'definition' => $same->first(),
                ])->values());
    }

    /**
     * The cells left once spellings are joined, each with the products of all it took in.
     *
     * @param  Collection<int, array<string, mixed>>  $cells
     * @param  array<string, array{to: string, by: string}>  $joins
     * @return Collection<int, array<string, mixed>>
     */
    private function joined(Collection $cells, array $joins): Collection
    {
        $standing = $cells->reject(fn (array $cell): bool => isset($joins[$cell['normalized']]))->keyBy('normalized');
        foreach ($cells as $cell) {
            $to = $joins[$cell['normalized']]['to'] ?? null;
            if ($to !== null && $standing->has($to)) {
                $kept = $standing[$to];
                $kept['products'] = array_values(array_unique([...$kept['products'], ...$cell['products']]));
                $standing[$to] = $kept;
            }
        }

        return $standing->sortByDesc(fn (array $cell): int => count($cell['products']))->values();
    }

    /**
     * The model's word, read strictly: a candidate that was asked about, written as a cell that
     * exists and is not itself.
     *
     * @param  array<int, array{cells: Collection, candidates: Collection}>  $questions  by definition id
     * @return array<int, array<string, string>> definition id => normalized from => normalized to
     */
    private function answers(Category $category, array $questions, bool $rethrow): array
    {
        if ($questions === []) {
            return [];
        }
        $examples = $this->standard->form($category)
            ->mapWithKeys(fn (AttributeDefinition $definition): array => [$definition->id => $definition->pivot->example])->all();
        $requests = [[]];
        $asked = 0;
        foreach ($questions as $definitionId => $question) {
            // One characteristic is never split between requests: its candidates are judged against each other.
            if ($asked > 0 && $asked + $question['candidates']->count() > self::CANDIDATES) {
                $requests[] = [];
                $asked = 0;
            }
            $definition = $question['cells']->first()['definition'];
            $shown = $question['cells']->take(self::CELLS)->concat($question['candidates'])->unique('normalized')->values();
            $requests[array_key_last($requests)][$definitionId] = array_filter([
                'key' => (string) $definition->key, 'name' => (string) $definition->label,
                'example' => filled($examples[$definitionId] ?? null) ? (string) $examples[$definitionId] : null,
                'cells' => $shown->map(fn (array $cell): array => ['value' => $cell['value'], 'products' => count($cell['products'])])->all(),
                'candidates' => $question['candidates']->pluck('value')->all(),
            ], fn (mixed $part): bool => $part !== null);
            $asked += $question['candidates']->count();
        }

        $answers = [];
        foreach ($requests as $characteristics) {
            $byKey = collect($characteristics)->mapWithKeys(fn (array $characteristic, int $definitionId): array => [$characteristic['key'] => $definitionId])->all();
            $response = $this->ask(['category' => $category->name.' ('.$category->slug.')', 'characteristics' => array_values($characteristics)], $rethrow);
            foreach ((array) ($response['verdicts'] ?? []) as $verdict) {
                $definitionId = $byKey[(string) ($verdict['key'] ?? '')] ?? null;
                if ($definitionId === null) {
                    continue;
                }
                $from = $questions[$definitionId]['candidates']->firstWhere('value', (string) ($verdict['value'] ?? ''));
                $to = $questions[$definitionId]['cells']->firstWhere('value', (string) ($verdict['write_as'] ?? ''));
                if ($from !== null && $to !== null && $from['normalized'] !== $to['normalized'] && ! self::bothAnswers($from['normalized'], $to['normalized'])) {
                    $answers[$definitionId][$from['normalized']] ??= $to['normalized'];
                }
            }
        }

        return $answers;
    }

    /**
     * Every join followed to the cell that stays. Where the answers go round in a circle
     * («A is B», «B is A»), the most carried cell of the circle is the one that stays.
     *
     * @param  array<string, string>  $answers  from => to
     * @param  Collection<int, array<string, mixed>>  $cells
     * @return array<string, string>
     */
    private function withoutCircles(array $answers, Collection $cells): array
    {
        $carried = $cells->mapWithKeys(fn (array $cell): array => [$cell['normalized'] => count($cell['products'])])->all();
        foreach (array_keys($answers) as $start) {
            $path = [];
            for ($at = $start; isset($answers[$at]) && ! in_array($at, $path, true); $at = $answers[$at]) {
                $path[] = $at;
            }
            if (isset($answers[$at]) && ($circle = array_slice($path, (int) array_search($at, $path, true))) !== []) {
                usort($circle, fn (string $left, string $right): int => ($carried[$right] ?? 0) <=> ($carried[$left] ?? 0) ?: strcmp($left, $right));
                unset($answers[$circle[0]]);
            }
        }
        $final = [];
        foreach (array_keys($answers) as $from) {
            // A yes/no cell ends a way: what joins it keeps its own words as the note there, and only what repeats
            // the next cell would go on (write()), so a way through it would carry a note out of its answer.
            for ($to = $answers[$from]; isset($answers[$to]) && YesNo::ofKey($to) === null; $to = $answers[$to]);
            $final[$from] = $to;
        }

        return $final;
    }

    /** Whether a row of the shelf holds a number of a characteristic of the type `number`. */
    private static function number(object $row): bool
    {
        return $row->data_type === 'number' && $row->numeric_value !== null;
    }

    /** «Yes» and «No» are two answers: never one cell, whatever the model says. */
    private static function bothAnswers(string $from, string $to): bool
    {
        return YesNo::ofKey($from) !== null && YesNo::ofKey($to) !== null;
    }

    /**
     * @param  Collection<int, Collection<int, array<string, mixed>>>  $shelf
     * @param  array<int, array<string, array{to: string, by: string}>>  $joins
     * @param  array<string, true>|null  $shown  only the changes that read as these do (mark()); null - every one
     * @return list<array<string, mixed>>
     */
    private function write(Category $category, Collection $shelf, array $joins, bool $apply, ?array $shown = null): array
    {
        $changes = [];
        foreach ($joins as $definitionId => $moves) {
            $cells = $shelf[$definitionId]->keyBy('normalized');
            foreach ($moves as $from => $move) {
                // A spelling joined to a cell the model then joined further ends where that cell ends, and that is the
                // model's word; a yes/no cell ends a way.
                for ($to = $move['to'], $by = $move['by'], $steps = 0; isset($moves[$to]) && YesNo::ofKey($to) === null && $steps < 10; $to = $moves[$to]['to'], $steps++) {
                    $by = $moves[$to]['by'] === 'model' ? 'model' : $by;
                }
                // What was a text when it was shown may be a number by now, and a number is never joined.
                if (! $cells->has($from) || ! $cells->has($to) || $from === $to || $cells[$from]['number'] || self::bothAnswers($from, $to)) {
                    continue;
                }
                // Names the change; whether its rows are to be written.
                $goes = function (string $was, string $becomes, array $rows) use (&$changes, $category, $cells, $from, $to, $by, $apply, $shown): bool {
                    $change = ['category' => (string) $category->slug,
                        'key' => (string) $cells[$to]['definition']->key, 'name' => (string) $cells[$to]['definition']->label,
                        'from' => $was, 'to' => $becomes, 'from_cell' => (string) $from, 'to_cell' => (string) $to, 'rows' => count($rows), 'by' => $by,
                        'products' => array_values(array_unique(array_intersect_key($cells[$from]['owners'], array_flip($rows))))];
                    if ($shown !== null && ! isset($shown[self::mark($change)])) {
                        return false;
                    }
                    $changes[] = $change;

                    return $apply;
                };
                $answer = YesNo::ofKey($to);
                if ($answer !== null || ($cells[$to]['number'] && YesNo::ofKey($from) === null)) {
                    // Into an answer or a number nothing is lost: the row's own words stay as its note.
                    foreach (self::spellings($cells[$from]['written']) as $written => $rows) {
                        if (! $goes($written, $answer !== null ? YesNo::noted($answer, $written) : self::notedNumber($cells[$to]['value'], $written), $rows)) {
                            continue;
                        }
                        $answer !== null ? $this->answer($rows, $answer) : $this->asNumber($rows, $cells[$to]['value'], $cells[$to]['definition']->default_unit);
                    }

                    continue;
                }
                if (YesNo::ofKey($from) !== null) {
                    // Out of an answer only what repeats the cell it goes to: a bare «No» and «No (unbuffered)» are
                    // «Unbuffered», «Yes, requires motherboard support» stays where it is. A fact never leaves a card.
                    $leaving = array_filter($cells[$from]['written'], fn (string $written): bool => YesNo::bare($written)
                        || (($note = YesNo::note($written)) !== null && self::tight($note) === self::tight($cells[$to]['value'])));
                    foreach (self::spellings($leaving) as $written => $rows) {
                        if ($goes($written, $cells[$to]['value'], $rows)) {
                            $this->move($rows, $cells[$to], false);
                        }
                    }

                    continue;
                }
                // A spelling is replaced, the note of the card stays after it: «U-DIMM (unbuffered)» is «UDIMM (unbuffered)».
                // Where a note is a part of the cell - a number characteristic's value that is no number - the row could not be
                // joined with it, and a card loses no words: such a row stays where it is.
                $type = $cells[$to]['definition']->data_type;
                foreach (self::spellings($cells[$from]['written']) as $written => $rows) {
                    if (self::keptNote($written, $cells[$to]['value']) !== null && FilterCell::note($written, $type) === null) {
                        continue;
                    }
                    if ($goes($written, TextValue::noted($cells[$to]['value'], self::keptNote($written, $cells[$to]['value'])), $rows)) {
                        $this->move($rows, $cells[$to], true);
                    }
                }
            }
        }

        return $changes;
    }

    /**
     * The rows of a cell by how they are written: each spelling is a change of its own, shown and written as it reads.
     *
     * @param  array<int, string>  $written  row => its value
     * @return iterable<string, list<int>>
     */
    private static function spellings(array $written): iterable
    {
        foreach (array_unique($written) as $value) {
            yield $value => array_keys($written, $value, true);
        }
    }

    /** The note a row keeps under another spelling: its own, unless it is that very spelling, «Registered DIMM (RDIMM)» as «RDIMM». */
    private static function keptNote(string $written, string $becomes): ?string
    {
        $note = TextValue::note($written);

        return $note === null || self::tight(trim($note, '()')) === self::tight($becomes) ? null : $note;
    }

    /** A number with the words of a value joined to it as the note, as `YesNo::noted()` writes an answer. */
    private static function notedNumber(string $number, string $words): string
    {
        return $number.' ('.trim($words).')';
    }

    /**
     * Rows that are no number joined to a number's cell, each written as the number with its own words as the note
     * (decision of 2026-12-27): «DDR5-5600 / PC5-44800» is «5600 MT/s (DDR5-5600 / PC5-44800)». Its translations are
     * made the same way; a row without one waits for the translator.
     *
     * @param  list<int>  $rows
     */
    private function asNumber(array $rows, string $number, ?string $unit): void
    {
        AttributeValue::query()->whereIn('id', $rows)->get()->each(function (AttributeValue $value) use ($number, $unit): void {
            $translations = array_map(fn (string $text): string => self::notedNumber($number, $text), self::translated($value));
            $value->update(['value' => self::notedNumber($number, CategoryStandard::written((string) $value->value, $value->unit)), 'unit' => $unit,
                'translations' => $translations === [] ? null : $translations]);
        });
    }

    /** @return array<string, string> the translations a row has, without empty ones */
    private static function translated(AttributeValue $value): array
    {
        return array_filter((array) ($value->translations ?? []), fn (mixed $text, string $locale): bool => isset(CatalogLocales::TRANSLATION_OPTIONS[$locale])
            && is_string($text) && trim($text) !== '', ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Rows the model joined to «Yes» or «No», each written as the answer with its own words as the
     * note: «XMP 3.0» is «Yes (XMP 3.0)», «Non-ECC» is «No (Non-ECC)» (decision of 2026-12-14). A
     * translation is made the same way from the row's own; a row without one gets none and waits
     * for the translator, as any changed value does. The cell's spelling and translations are never
     * copied here: they would put another card's note on this one.
     *
     * A row whose words only repeat the answer is written as the answer alone when somebody says so ($noted false):
     * «Non-ECC» under «ECC memory support» is «No», with the answer's own word in every language.
     *
     * @param  list<int>  $rows
     */
    private function answer(array $rows, bool $answer, bool $noted = true): void
    {
        if (! $noted) {
            AttributeValue::query()->whereIn('id', $rows)->get()->each(fn (AttributeValue $value) => $value->update([
                'value' => YesNo::word($answer, CatalogLocales::CONTENT_SOURCE), 'unit' => null, 'numeric_value' => null, 'translations' => null]));

            return;
        }
        AttributeValue::query()->whereIn('id', $rows)->get()->each(function (AttributeValue $value) use ($answer): void {
            $translations = [];
            foreach (self::translated($value) as $locale => $text) {
                $translations[$locale] = YesNo::noted($answer, $text, $locale);
            }
            // A number keeps its unit inside the note: «16 GB», not «16» beside a unit nothing reads.
            $value->update(['value' => YesNo::noted($answer, CategoryStandard::written((string) $value->value, $value->unit)),
                'unit' => null, 'numeric_value' => null, 'translations' => $translations === [] ? null : $translations]);
        });
    }

    /**
     * Rows of one spelling rewritten as the cell is written. The cell's own translations come
     * along; where it has none the value waits for the translator, as any changed value does. A
     * cell holds spellings with other cards' notes: only a row written as the cell is gives its
     * translations.
     *
     * With `$keepNotes` a row keeps the note of its card after the new spelling, and in the languages in which
     * both the cell and the note have a translation (decision of 2026-12-27).
     *
     * @param  list<int>  $rows
     * @param  array<string, mixed>  $cell
     */
    private function move(array $rows, array $cell, bool $keepNotes): void
    {
        $written = AttributeValue::query()->whereIn('id', $cell['rows'])->get()
            ->sortByDesc(fn (AttributeValue $value): int => (trim((string) $value->value) === $cell['value'] ? 2 : 0) + (filled($value->translations) ? 1 : 0))
            ->first();
        if ($written === null) {
            return;
        }
        $given = filled($written->translations) && mb_strtolower(trim((string) $written->value)) === mb_strtolower($cell['value']) ? $written->translations : null;
        AttributeValue::query()->whereIn('id', $rows)->get()->each(function (AttributeValue $value) use ($cell, $written, $given, $keepNotes): void {
            $note = $keepNotes ? self::keptNote((string) $value->value, $cell['value']) : null;
            $translations = $given;
            if ($note !== null) {
                $translations = [];
                foreach (array_filter(array_map(TextValue::note(...), self::translated($value))) as $locale => $itsNote) {
                    if (is_string($given[$locale] ?? null)) {
                        $translations[$locale] = TextValue::noted($given[$locale], $itsNote);
                    }
                }
            }
            $value->update([
                'value' => TextValue::noted($cell['value'], $note), 'normalized_value' => $written->normalized_value,
                'numeric_value' => $written->numeric_value, 'boolean_value' => $written->boolean_value, 'unit' => $written->unit,
                'translations' => blank($translations) ? null : $translations,
            ]);
        });
    }

    /** @return array<string, mixed> the model's answer; empty when it could not be had */
    private function ask(array $payload, bool $rethrow): array
    {
        $prompt = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $run = AiRun::query()->create([
            'provider' => $this->settings->providerFor('attribute_dictionary'), 'model' => $this->settings->modelFor('attribute_dictionary'),
            'status' => 'running', 'prompt' => mb_substr($prompt, 0, 60000), 'started_at' => now(),
            'activity' => ['stage' => 'attribute_values'],
        ]);
        try {
            $response = (new AttributeValueKeeperAgent)->prompt($prompt, provider: $run->provider, model: $run->model,
                timeout: (int) config('services.attribute_dictionary.values_timeout', 120));
        } catch (Throwable $exception) {
            $run->update(['status' => 'failed', 'error' => mb_substr($exception->getMessage(), 0, 2000), 'completed_at' => now()]);
            if ($rethrow) {
                throw $exception;
            }
            report($exception);

            return [];
        }
        $run->update(['status' => 'completed', 'usage' => $response->usage->toArray(), 'invocation_id' => $response->invocationId,
            'response' => $response->toArray(), 'completed_at' => now()]);

        return $response->toArray();
    }
}
