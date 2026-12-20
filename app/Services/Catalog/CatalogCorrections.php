<?php

namespace App\Services\Catalog;

use App\Exceptions\CorrectionFailedException;
use App\Jobs\TranslateProductText;
use App\Models\AttributeDefinition;
use App\Models\AttributeGroup;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Products\CardTranslationState;
use App\Services\Products\CatalogLocales;
use App\Services\Products\CatalogTextTranslator;
use App\Services\Products\ManualProductAttributes;
use Database\Seeders\StarterCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * A reviewed list of corrections, applied line by line (decision of 2026-12-19). The catalog's characteristics were
 * written by research over weeks, and part of it is untidy: one value in several spellings, a value under the wrong
 * characteristic, prose in a number, two characteristics for one property. A person writes down «was → becomes», a
 * second reader and the operator check it, and this applies it: every line says what it expects to find and is
 * checked against the catalog when its turn comes - what does not match is skipped with the reason, nothing is
 * guessed or half-matched. Every change goes through the models and services the admin and the keepers use, so a
 * corrected value is the same as one typed into the admin.
 *
 * The whole list is one transaction. Without $apply it is rolled back at the end: lines that depend on each other
 * show their true result and nothing stays written; with $apply a line that throws takes the whole list back.
 */
final class CatalogCorrections
{
    /**
     * The lists a file may hold, in the order they are applied: the lines were written against the catalog before the
     * list. Brands go before the values: a value may repeat only the brand its product has (RepeatedColumns), so «WD»
     * becomes «Western Digital» in the values once the products are Western Digital's.
     */
    public const array LISTS = ['places', 'brands', 'values', 'joins', 'merges', 'characteristics', 'groups', 'translations', 'examples',
        'form', 'categories', 'texts'];

    /** Languages a name of a characteristic or a group may be given in: the shop's and the admin's Russian. */
    private const array NAME_LANGUAGES = ['en', 'cs', 'uk', 'ru'];

    /** @var list<array{list: string, line: string, text: string}> */
    private array $done = [];

    /** @var list<array{list: string, line: string, text: string}> */
    private array $skipped = [];

    /** @var list<array{list: string, line: string, text: string}> */
    private array $leftOut = [];

    /** @var array<int, true> products whose values a line rewrote: their translations are asked for afterwards */
    private array $touched = [];

    public function __construct(
        private readonly AttributeValueKeeper $keeper,
        private readonly CategoryStandard $standard,
        private readonly ManualProductAttributes $normalizer,
    ) {}

    /**
     * @param  array<string, mixed>  $plan  the file: lists by name
     * @return array{done: list<array{list: string, line: string, text: string}>, skipped: list<array{list: string, line: string, text: string}>,
     *               left_out: list<array{list: string, line: string, text: string}>, unknown: list<string>, applied: bool, queued: list<int>}
     *
     * @throws CorrectionFailedException
     */
    public function run(array $plan, bool $apply): array
    {
        [$this->done, $this->skipped, $this->leftOut, $this->touched] = [[], [], [], []];
        $unknown = array_values(array_diff(array_keys($plan), self::LISTS));
        DB::beginTransaction();
        try {
            foreach (self::LISTS as $list) {
                foreach (array_values(is_array($plan[$list] ?? null) ? $plan[$list] : []) as $index => $line) {
                    $this->line($list, $index, $line);
                }
            }
            $touched = array_keys($this->touched);
            $apply ? DB::commit() : DB::rollBack();
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        } finally {
            // The dictionary read inside the transaction may name what the rollback took back.
            app(AttributeDictionary::class)->forget();
        }

        $queued = [];
        if ($apply) {
            // A value rewritten without a translation is translated like any new text, once per product.
            $translator = app(CatalogTextTranslator::class);
            foreach (Product::query()->whereIn('id', $touched)->orderBy('id')->get() as $product) {
                if ($translator->lacksTranslations($product)) {
                    TranslateProductText::dispatch((int) $product->id);
                    $queued[] = (int) $product->id;
                }
            }
        }

        return ['done' => $this->done, 'skipped' => $this->skipped, 'left_out' => $this->leftOut, 'unknown' => $unknown,
            'applied' => $apply, 'queued' => $queued];
    }

    private function line(string $list, int $index, mixed $line): void
    {
        $id = is_array($line) && is_scalar($line['id'] ?? null) && trim((string) $line['id']) !== '' ? (string) $line['id'] : $list.' №'.($index + 1);
        if (! is_array($line) || array_is_list($line)) {
            $this->skipped[] = ['list' => $list, 'line' => $id, 'text' => 'строка — не объект JSON'];

            return;
        }
        // A line a reader marked otherwise waits for its decision.
        if (array_key_exists('verdict', $line) && $line['verdict'] !== 'confirmed') {
            $this->leftOut[] = ['list' => $list, 'line' => $id, 'text' => 'решение «'.(is_scalar($line['verdict']) ? $line['verdict'] : json_encode($line['verdict'])).'»'];

            return;
        }
        try {
            $result = match ($list) {
                'places' => $this->place($line),
                'brands' => $this->brand($line),
                'values' => $this->value($line),
                'joins' => $this->join($line),
                'merges' => $this->merge($line),
                'characteristics' => $this->characteristic($line),
                'groups' => $this->group($line),
                'translations' => $this->translation($line),
                'examples' => $this->example($line),
                'form' => $this->form($line),
                'categories' => $this->category($line),
                'texts' => $this->productText($line),
            };
        } catch (Throwable $exception) {
            throw new CorrectionFailedException($list, $id, $exception);
        }
        if (isset($result['skip'])) {
            $this->skipped[] = ['list' => $list, 'line' => $id, 'text' => $result['skip']];
        } else {
            $this->done[] = ['list' => $list, 'line' => $id, 'text' => $result['done']];
        }
    }

    // ── places ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{done?: string, skip?: string} */
    private function place(array $line): array
    {
        $product = Product::query()->with('category')->find((int) ($line['product'] ?? 0));
        [$from, $to] = [self::text($line['from'] ?? null), self::text($line['to'] ?? null)];
        if ($product === null) {
            return self::skip('нет товара #'.($line['product'] ?? '?'));
        }
        $standing = (string) $product->category?->slug;
        if ($standing === $to) {
            return self::skip('товар #'.$product->id.' уже в «'.$to.'»');
        }
        if ($standing !== $from) {
            return self::skip('товар #'.$product->id.' стоит в «'.$standing.'», а в списке — «'.$from.'»');
        }
        $category = Category::query()->where('slug', $to)->first();
        if ($category === null) {
            return self::skip('нет категории «'.$to.'»');
        }
        $product->moveToCategory($category);

        return self::done('Товар '.$product->id.' «'.$product->title.'»: '.$from.' → '.$to);
    }

    // ── brands ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{done?: string, skip?: string} */
    private function brand(array $line): array
    {
        [$name, $intoName] = [self::text($line['brand'] ?? null), self::text($line['into'] ?? null)];
        $into = Brand::query()->where('name', $intoName)->first();
        $brand = Brand::query()->where('name', $name)->first();
        if ($brand === null) {
            return self::skip($into !== null && $into->spells($name) ? '«'.$name.'» уже написание бренда «'.$intoName.'»' : 'нет бренда «'.$name.'»');
        }
        if ($into === null) {
            return self::skip('нет бренда «'.$intoName.'»');
        }
        if ($brand->id === $into->id) {
            return self::skip('это один и тот же бренд');
        }
        $products = $brand->products()->get();
        foreach ($products as $product) {
            $product->update(['brand_id' => $into->id]);
        }
        $spellings = [...((array) ($into->aliases ?? [])), (string) $brand->name, ...((array) ($brand->aliases ?? []))];
        $brand->delete();
        $into->update(['aliases' => $spellings]);

        return self::done('«'.$name.'» → «'.$intoName.'»: товаров '.$products->count().'; «'.$name.'» осталось другим написанием «'.$intoName.'»');
    }

    // ── values ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{done?: string, skip?: string} */
    private function value(array $line): array
    {
        $do = (string) ($line['do'] ?? '');
        if ($do === 'add') {
            return $this->addValue($line);
        }
        if (! in_array($do, ['write', 'move', 'delete', 'translate'], true)) {
            return self::skip('неизвестное действие «'.$do.'»');
        }
        $key = self::text($line['key'] ?? null);
        $row = AttributeValue::query()->with(['definition', 'variant'])->find((int) ($line['value_id'] ?? 0));
        if ($row === null || $row->definition === null) {
            return self::skip('значения #'.($line['value_id'] ?? '?').' уже нет');
        }
        $productId = (int) ($row->product_id ?? $row->variant?->product_id);
        if ($productId !== (int) ($line['product'] ?? 0)) {
            return self::skip('значение #'.$row->id.' принадлежит товару #'.$productId.', а в списке — #'.($line['product'] ?? '?'));
        }
        $standing = (string) $row->value;
        $expected = is_scalar($line['value'] ?? null) ? (string) $line['value'] : null;
        $label = 'Товар '.$productId.' · '.$key;
        // An applied line finds its own result: said so, not taken for somebody's edit.
        if ($do === 'move' && $row->definition->key === self::text($line['into'] ?? null)) {
            return self::skip('значение #'.$row->id.' уже в «'.$row->definition->key.'»: «'.$standing.'»');
        }
        if ($row->definition->key !== $key) {
            return self::skip('значение #'.$row->id.' — это «'.$row->definition->key.'», а в списке — «'.$key.'»');
        }
        if ($standing !== $expected) {
            return $do === 'write' && $standing === self::text($line['to'] ?? null)
                ? self::skip('значение #'.$row->id.' уже «'.$standing.'»')
                : self::skip('значение #'.$row->id.' сейчас «'.$standing.'», а в списке — «'.$expected.'»');
        }

        return match ($do) {
            'write' => $this->writeValue($line, $row, $productId, $label),
            'move' => $this->moveValue($line, $row, $productId, $label),
            'delete' => $this->deleteValue($row, $productId, $label),
            'translate' => $this->translateValue($line, $row, $label),
        };
    }

    /** @return array{done?: string, skip?: string} */
    private function writeValue(array $line, AttributeValue $row, int $productId, string $label): array
    {
        $to = self::text($line['to'] ?? null);
        $unit = array_key_exists('unit', $line) ? self::unit($line['unit']) : $row->unit;
        if ($to === '') {
            return self::skip('нечего записать: «to» пусто');
        }
        $translations = $this->given($line, 'spec_value', $to);
        if (is_string($translations)) {
            return self::skip($translations);
        }
        if ($to === (string) $row->value && $unit === $row->unit && $translations === []) {
            return self::skip('значение #'.$row->id.' уже «'.$to.'»');
        }
        if (($refusal = $this->repeats($row->definition, $to, $row)) !== null) {
            return self::skip($refusal);
        }
        // The same text with another unit keeps its translations (a bare number is read with its unit: the value's own
        // rule drops them there); another text waits for the translator unless the line brings its translations.
        $this->retype($row, $row->definition, $to, $unit, $to === (string) $row->value ? [...self::own($row), ...$translations] : $translations);
        $this->touched[$productId] = true;

        return self::done($label.': «'.$line['value'].'» → «'.$to.'»'.self::unitNote($unit, $row));
    }

    /** @return array{done?: string, skip?: string} */
    private function moveValue(array $line, AttributeValue $row, int $productId, string $label): array
    {
        $into = AttributeDefinition::query()->where('key', self::text($line['into'] ?? null))->first();
        if ($into === null) {
            return self::skip('нет характеристики «'.self::text($line['into'] ?? null).'»');
        }
        $there = $this->carried($productId, $into, $row->id);
        if ($there !== null) {
            return self::skip('у товара #'.$productId.' уже есть «'.$into->key.'»: «'.$there->value.'»');
        }
        $to = self::text($line['to'] ?? null) !== '' ? self::text($line['to']) : (string) $row->value;
        $unit = array_key_exists('unit', $line) ? self::unit($line['unit']) : $row->unit;
        $translations = $this->given($line, 'spec_value', $to);
        if (is_string($translations)) {
            return self::skip($translations);
        }
        if (($refusal = $this->repeats($into, $to, $row)) !== null) {
            return self::skip($refusal);
        }
        // The same text under another characteristic keeps its translations; another text waits for the translator.
        $kept = $to === (string) $row->value && $unit === $row->unit ? [...self::own($row), ...$translations] : $translations;
        $from = $row->definition->key;
        $row->attribute_definition_id = $into->id;
        $this->retype($row, $into, $to, $unit, $kept);
        $this->cardKeys($productId, $from, $into->key);
        $this->touched[$productId] = true;

        return self::done($label.' → '.$into->key.': «'.$line['value'].'»'.($to === (string) $line['value'] ? '' : ' → «'.$to.'»').self::unitNote($unit, $row));
    }

    /** @return array{done?: string, skip?: string} */
    private function deleteValue(AttributeValue $row, int $productId, string $label): array
    {
        $key = $row->definition->key;
        $was = (string) $row->value;
        $row->delete();
        $this->cardKeys($productId, $key, null);

        return self::done($label.': «'.$was.'» удалено');
    }

    /** @return array{done?: string, skip?: string} */
    private function translateValue(array $line, AttributeValue $row, string $label): array
    {
        $translations = $this->given($line, 'spec_value', CardTranslationState::valueText($row));
        if (is_string($translations)) {
            return self::skip($translations);
        }
        if ($translations === []) {
            return self::skip('перевод на языки магазина не указан');
        }
        $current = (array) ($row->translations ?? []);
        $next = [...$current, ...$translations];
        if ($next === $current) {
            return self::skip('перевод значения #'.$row->id.' уже такой');
        }
        $row->update(['translations' => $next]);

        return self::done($label.': перевод «'.$row->value.'» — '.self::languages($translations));
    }

    /** @return array{done?: string, skip?: string} */
    private function addValue(array $line): array
    {
        $product = Product::query()->with('variants')->find((int) ($line['product'] ?? 0));
        $key = self::text($line['key'] ?? null);
        $definition = AttributeDefinition::query()->where('key', $key)->first();
        $to = self::text($line['to'] ?? null);
        if ($product === null) {
            return self::skip('нет товара #'.($line['product'] ?? '?'));
        }
        if ($definition === null) {
            return self::skip('нет характеристики «'.$key.'»');
        }
        if ($to === '') {
            return self::skip('нечего добавить: «to» пусто');
        }
        $there = $this->carried((int) $product->id, $definition);
        if ($there !== null) {
            return self::skip(trim((string) $there->value) === $to ? 'у товара #'.$product->id.' уже есть «'.$key.'»: «'.$to.'»'
                : 'у товара #'.$product->id.' уже есть «'.$key.'»: «'.$there->value.'»');
        }
        // Where the admin's form keeps it: a characteristic that tells configurations apart in the configuration, any other in the product.
        $variant = null;
        if ($definition->is_variant) {
            if ($product->variants->count() !== 1) {
                return self::skip('«'.$key.'» различает конфигурации, а у товара #'.$product->id.' их '.$product->variants->count().': не ясно, чья это строка');
            }
            $variant = $product->variants->first();
        }
        $unit = array_key_exists('unit', $line) ? self::unit($line['unit']) : $definition->default_unit;
        $translations = $this->given($line, 'spec_value', $to);
        if (is_string($translations)) {
            return self::skip($translations);
        }
        if (($refusal = RepeatedColumns::refusal($definition->key, $to, $variant === null ? (int) $product->id : null, $variant?->id)) !== null) {
            return self::skip($refusal);
        }
        $row = new AttributeValue(['attribute_definition_id' => $definition->id,
            'product_id' => $variant === null ? $product->id : null, 'product_variant_id' => $variant?->id]);
        $this->retype($row, $definition, $to, $unit, $translations);
        $this->touched[(int) $product->id] = true;

        return self::done('Товар '.$product->id.' · '.$key.': + «'.$to.'»'.($unit !== null && ! str_contains($to, $unit) ? ' '.$unit : '')
            .($variant === null ? '' : ' (в конфигурации #'.$variant->id.')'));
    }

    // ── joins ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{done?: string, skip?: string} */
    private function join(array $line): array
    {
        $category = Category::query()->with('translations')->where('slug', self::text($line['category'] ?? null))->first();
        $definition = AttributeDefinition::query()->where('key', self::text($line['key'] ?? null))->first();
        [$from, $to] = [self::text($line['from'] ?? null), self::text($line['to'] ?? null)];
        if ($category === null) {
            return self::skip('нет категории «'.self::text($line['category'] ?? null).'»');
        }
        if ($definition === null) {
            return self::skip('нет характеристики «'.self::text($line['key'] ?? null).'»');
        }
        if ($from === '' || $to === '') {
            return self::skip('не сказано, что с чем соединить');
        }
        $translations = $this->given($line, 'spec_value', $to);
        if (is_string($translations)) {
            return self::skip($translations);
        }
        $result = $this->keeper->join($category, $definition, $from, $to, ($line['note'] ?? true) !== false, (bool) ($line['rename'] ?? false), $translations);
        if ($result['refused'] !== null) {
            return self::skip($result['refused']);
        }
        foreach ($result['products'] as $productId) {
            $this->touched[$productId] = true;
        }

        return self::done(self::categoryName($category).' · '.self::definitionName($definition).': «'.$from.'» → «'.$result['to'].'» ('.$result['rows'].')');
    }

    // ── merges ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{done?: string, skip?: string} */
    private function merge(array $line): array
    {
        [$fromKey, $intoKey] = [self::text($line['from_key'] ?? null), self::text($line['into_key'] ?? null)];
        $from = AttributeDefinition::query()->where('key', $fromKey)->first();
        $into = AttributeDefinition::query()->where('key', $intoKey)->first();
        if ($from === null) {
            return self::skip('нет характеристики «'.$fromKey.'»');
        }
        if ($into === null) {
            return self::skip('нет характеристики «'.$intoKey.'»');
        }
        if ($from->id === $into->id) {
            return self::skip('это одна и та же характеристика');
        }
        // The dictionary would merge the other way to keep a key the code relies on: that is not what the list says.
        if (in_array($from->key, AttributeDictionary::protectedKeys(), true)) {
            return self::skip('«'.$from->key.'» встроенная: на неё опирается код, и объединение пошло бы в обратную сторону');
        }
        foreach (AttributeValue::query()->where('attribute_definition_id', $from->id)->get() as $value) {
            if (($refusal = $this->repeats($into, (string) $value->value, $value)) !== null) {
                return self::skip('значение #'.$value->id.' под «'.$into->key.'» не встало бы: '.$refusal);
            }
        }
        $result = app(AttributeDictionary::class)->merge($from, $into);

        return self::done($fromKey.' → '.$intoKey.': перенесено значений '.$result['moved'].', отброшено '.$result['dropped'].' (у товара были обе)');
    }

    // ── characteristics and groups ──────────────────────────────────────────────────────────────────────────────────

    /** @return array{done?: string, skip?: string} */
    private function characteristic(array $line): array
    {
        $key = self::text($line['key'] ?? null);
        $definition = AttributeDefinition::query()->where('key', $key)->first();
        if ($definition === null) {
            return self::skip('нет характеристики «'.$key.'»');
        }
        if (($line['do'] ?? null) === 'delete') {
            return $this->deleteCharacteristic($definition);
        }
        if (array_key_exists('do', $line)) {
            return self::skip('неизвестное действие «'.self::text($line['do']).'»');
        }
        $fill = [];
        $said = [];
        if (array_key_exists('filterable', $line)) {
            $fill['is_filterable'] = (bool) $line['filterable'];
            $said[] = 'в фильтрах — '.($line['filterable'] ? 'да' : 'нет');
        }
        if (array_key_exists('group', $line)) {
            $group = $line['group'] === null ? null : AttributeGroup::query()->where('name', self::text($line['group']))->first();
            if ($line['group'] !== null && $group === null) {
                return self::skip('нет группы «'.self::text($line['group']).'»');
            }
            $fill['attribute_group_id'] = $group?->id;
            $said[] = 'группа — '.($group?->name ?? 'без группы');
        }
        if (array_key_exists('label', $line)) {
            $label = self::text($line['label']);
            if ($label === '' || mb_strlen($label) > 255) {
                return self::skip('название «'.$label.'» не годится');
            }
            $fill['label'] = $label;
            $said[] = 'название — «'.$label.'»';
        }
        if (array_key_exists('type', $line)) {
            if (! in_array($line['type'], ['text', 'number', 'boolean'], true)) {
                return self::skip('тип «'.self::text($line['type']).'» не из text, number, boolean');
            }
            $fill['data_type'] = $line['type'];
            $said[] = 'тип — '.$line['type'];
        }
        if (array_key_exists('unit', $line)) {
            $unit = self::unit($line['unit']);
            if ($unit !== null && mb_strlen($unit) > 24) {
                return self::skip('единица «'.$unit.'» длиннее 24 знаков');
            }
            $fill['default_unit'] = $unit;
            $said[] = 'единица — '.($unit ?? 'нет');
        }
        $names = $this->names($line, 'spec_name', (string) (($definition->translations ?? [])[CatalogLocales::CONTENT_SOURCE] ?? $definition->label));
        if (is_string($names)) {
            return self::skip($names);
        }
        if ($names !== []) {
            $fill['translations'] = [...((array) ($definition->translations ?? [])), ...$names];
            $said[] = 'названия: '.self::languages($names);
        }
        $definition->fill($fill);
        if (! $definition->isDirty()) {
            return self::skip('«'.$key.'» уже такая');
        }
        $retype = $definition->isDirty(['data_type', 'default_unit']);
        $definition->save();
        if ($retype) {
            $said[] = $this->reread($definition);
        }

        return self::done($key.': '.implode('; ', $said));
    }

    /** @return array{done?: string, skip?: string} */
    private function deleteCharacteristic(AttributeDefinition $definition): array
    {
        if (in_array($definition->key, AttributeDictionary::protectedKeys(), true)) {
            return self::skip('«'.$definition->key.'» встроенная: обновление создало бы её снова');
        }
        $values = AttributeValue::query()->where('attribute_definition_id', $definition->id)->count();
        if ($values > 0) {
            return self::skip('у «'.$definition->key.'» ещё '.$values.' значений');
        }
        // A row of a category with neither mark is a trace of a link, not a use; a row in a form is.
        $forms = Category::query()->whereIn('id', Category::inForm(DB::table('attribute_definition_category')
            ->where('attribute_definition_id', $definition->id))->select('category_id'))->pluck('slug')->all();
        if ($forms !== []) {
            return self::skip('«'.$definition->key.'» стоит в форме: '.implode(', ', $forms));
        }
        $definition->delete();

        return self::done($definition->key.' удалена');
    }

    /** A characteristic of another type or unit reads its values again, as the admin would write them now. */
    private function reread(AttributeDefinition $definition): string
    {
        $values = AttributeValue::query()->where('attribute_definition_id', $definition->id)->get();
        $numbers = 0;
        foreach ($values as $value) {
            $typed = $this->normalizer->normalize(['attribute_definition_id' => $definition->id, 'value' => $value->value,
                'unit' => $value->unit ?: $definition->default_unit]) ?? [];
            $value->forceFill(['numeric_value' => $typed['numeric_value'] ?? null, 'boolean_value' => $typed['boolean_value'] ?? null])->save();
            $numbers += $value->numeric_value !== null ? 1 : 0;
        }

        return 'значения прочитаны заново: '.$values->count().($definition->data_type === 'number' ? ', числом — '.$numbers : '');
    }

    /** @return array{done?: string, skip?: string} */
    private function group(array $line): array
    {
        $name = self::text($line['name'] ?? null);
        $group = AttributeGroup::query()->where('name', $name)->first();
        if ($group === null) {
            return self::skip('нет группы «'.$name.'»');
        }
        $names = $this->names($line, 'group_name', (string) $group->name);
        if (is_string($names)) {
            return self::skip($names);
        }
        if ($names === []) {
            return self::skip('названия не указаны');
        }
        $current = (array) ($group->translations ?? []);
        if (array_intersect_assoc($names, $current) === $names) {
            return self::skip('у группы «'.$name.'» уже такие названия');
        }
        $group->update(['translations' => [...$current, ...$names]]);

        return self::done('Группа «'.$name.'»: '.self::languages($names));
    }

    // ── translations ────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{done?: string, skip?: string} */
    private function translation(array $line): array
    {
        $key = self::text($line['key'] ?? null);
        $text = is_scalar($line['value'] ?? null) ? (string) $line['value'] : '';
        $definition = AttributeDefinition::query()->where('key', $key)->first();
        if ($definition === null) {
            return self::skip('нет характеристики «'.$key.'»');
        }
        $given = $this->given($line, 'spec_value', $text);
        if (is_string($given)) {
            return self::skip($given);
        }
        if ($given === []) {
            return self::skip('перевод на языки магазина не указан');
        }
        $rows = AttributeValue::query()->with('variant')->where('attribute_definition_id', $definition->id)->where('value', $text)->get();
        if ($rows->isEmpty()) {
            return self::skip('нет значений «'.$text.'» у «'.$key.'»');
        }
        $changed = 0;
        foreach ($rows as $row) {
            $current = (array) ($row->translations ?? []);
            if ([...$current, ...$given] === $current) {
                continue;
            }
            $row->update(['translations' => [...$current, ...$given]]);
            if ((array) ($row->fresh()?->translations ?? []) !== $current) {
                $changed++;
            }
        }
        if ($changed === 0) {
            return self::skip('у всех '.$rows->count().' значений «'.$text.'» перевод уже такой');
        }

        return self::done($key.' · «'.$text.'»: '.self::languages($given).' ('.$changed.')');
    }

    // ── examples and forms ──────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{done?: string, skip?: string} */
    private function example(array $line): array
    {
        [$category, $definition, $missing] = $this->categoryAndDefinition($line);
        if ($missing !== null) {
            return self::skip($missing);
        }
        $rows = $this->standard->formRows($category);
        $at = collect($rows)->search(fn (array $row): bool => $row['attribute_definition_id'] === (int) $definition->id);
        if ($at === false) {
            return self::skip('«'.$definition->key.'» не в форме «'.$category->slug.'»');
        }
        $standing = filled($rows[$at]['example']) ? (string) $rows[$at]['example'] : null;
        $from = self::text($line['from'] ?? null) ?: null;
        $to = self::text($line['to'] ?? null) ?: null;
        if ($to !== null && mb_strlen($to) > 255) {
            return self::skip('пример длиннее 255 знаков');
        }
        if ($standing === $to) {
            return self::skip('пример уже «'.($to ?? '').'»');
        }
        if ($standing !== $from) {
            return self::skip('пример сейчас «'.($standing ?? '').'», а в списке — «'.($from ?? '').'»');
        }
        $rows[$at]['example'] = $to;
        $this->standard->syncForm($category, $rows);

        return self::done(self::categoryName($category).' · '.self::definitionName($definition).': пример «'.($from ?? '').'» → «'.($to ?? '').'»');
    }

    /** @return array{done?: string, skip?: string} */
    private function form(array $line): array
    {
        [$category, $definition, $missing] = $this->categoryAndDefinition($line);
        if ($missing !== null) {
            return self::skip($missing);
        }
        $rows = $this->standard->formRows($category);
        $ids = array_column($rows, 'attribute_definition_id');
        $name = self::categoryName($category);
        if (($line['do'] ?? null) === 'remove') {
            $at = array_search((int) $definition->id, $ids, true);
            if ($at === false) {
                return self::skip('«'.$definition->key.'» не в форме «'.$category->slug.'»');
            }
            array_splice($rows, $at, 1);
            $this->standard->syncForm($category, $rows);

            return self::done($name.': «'.$definition->key.'» убрана из формы');
        }
        if (($line['do'] ?? null) !== 'add') {
            return self::skip('неизвестное действие «'.self::text($line['do'] ?? null).'»');
        }
        if (in_array((int) $definition->id, $ids, true)) {
            return self::skip('«'.$definition->key.'» уже в форме «'.$category->slug.'»');
        }
        if ($definition->key === RepeatedColumns::CONDITION) {
            return self::skip((string) RepeatedColumns::refusal($definition->key, '', null, null));
        }
        // A category without a form of its own follows its parent's; one row would become its whole form.
        if ($rows === [] && ($source = $category->standardSource('form')) !== null && $source->id !== $category->id) {
            return self::skip('у «'.$category->slug.'» нет своей формы, она берёт форму «'.$source->slug.'»: одна строка стала бы всей её формой');
        }
        $after = self::text($line['after'] ?? null);
        $position = count($rows);
        if ($after !== '') {
            $afterId = AttributeDefinition::query()->where('key', $after)->value('id');
            $found = $afterId === null ? false : array_search((int) $afterId, $ids, true);
            if ($found === false) {
                return self::skip('«'.$after.'» не в форме «'.$category->slug.'»: не после чего ставить');
            }
            $position = $found + 1;
        }
        $example = self::text($line['example'] ?? null) ?: null;
        array_splice($rows, $position, 0, [['attribute_definition_id' => (int) $definition->id, 'example' => $example,
            'is_required' => (bool) ($line['required'] ?? false),
            'section' => ($line['section'] ?? null) === CategoryStandard::EXTRA ? CategoryStandard::EXTRA : CategoryStandard::MAIN]]);
        $this->standard->syncForm($category, $rows);

        return self::done($name.': «'.$definition->key.'» добавлена в форму'.($after !== '' ? ' после «'.$after.'»' : ' в конец')
            .($example !== null ? ', пример «'.$example.'»' : ''));
    }

    /** @return array{0: ?Category, 1: ?AttributeDefinition, 2: ?string} */
    private function categoryAndDefinition(array $line): array
    {
        $category = Category::query()->with('translations')->where('slug', self::text($line['category'] ?? null))->first();
        $definition = AttributeDefinition::query()->where('key', self::text($line['key'] ?? null))->first();

        return [$category, $definition, match (true) {
            $category === null => 'нет категории «'.self::text($line['category'] ?? null).'»',
            $definition === null => 'нет характеристики «'.self::text($line['key'] ?? null).'»',
            default => null,
        }];
    }

    // ── categories ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{done?: string, skip?: string} */
    private function category(array $line): array
    {
        $slug = self::text($line['slug'] ?? null);
        $category = Category::query()->with('translations')->where('slug', $slug)->first();
        if ($category === null) {
            return self::skip('нет категории «'.$slug.'»');
        }
        // The starter catalog adds a category of its own again at the next update when its address is gone.
        $starter = array_key_exists($slug, StarterCatalogSeeder::CATEGORIES) || array_key_exists($slug, StarterCatalogSeeder::COMPONENT_KINDS);
        if (($line['do'] ?? null) === 'delete') {
            if ($starter) {
                return self::skip('«'.$slug.'» — стартовая категория: обновление создало бы её снова');
            }
            $products = Product::query()->where('category_id', $category->id)->count();
            $kinds = Category::query()->where('parent_id', $category->id)->count();
            if ($products > 0 || $kinds > 0) {
                return self::skip('«'.$slug.'» не пуста: товаров '.$products.', видов под ней '.$kinds);
            }
            $category->delete();

            return self::done('Категория «'.$slug.'» удалена');
        }
        if (array_key_exists('do', $line)) {
            return self::skip('неизвестное действие «'.self::text($line['do']).'»');
        }
        $fill = [];
        $said = [];
        if (array_key_exists('parent', $line)) {
            $parent = $line['parent'] === null ? null : Category::query()->where('slug', self::text($line['parent']))->first();
            if ($line['parent'] !== null && $parent === null) {
                return self::skip('нет категории «'.self::text($line['parent']).'»');
            }
            if (! $category->acceptsParent($parent?->id)) {
                return self::skip('«'.$slug.'» не может стоять под «'.$parent?->slug.'»: это она сама или её вид');
            }
            $fill['parent_id'] = $parent?->id;
            $said[] = 'под «'.($parent?->slug ?? 'корень').'»';
        }
        if (array_key_exists('name', $line)) {
            $name = self::text($line['name']);
            if ($name === '' || mb_strlen($name) > 255) {
                return self::skip('название «'.$name.'» не годится');
            }
            $fill['name'] = $name;
            $said[] = 'название «'.$name.'»';
        }
        $names = [];
        foreach (CatalogNames::locales() as $locale) {
            if (! array_key_exists($locale, $line) || $line[$locale] === null) {
                continue;
            }
            $text = self::text($line[$locale]);
            if (mb_strlen($text) > 255 || ! CardTranslationState::acceptable('category_name', (string) ($fill['name'] ?? $category->name), $text, $locale)) {
                return self::skip('название на '.$locale.' «'.$text.'» не годится');
            }
            $names[$locale] = $text;
        }
        $newSlug = array_key_exists('new_slug', $line) ? self::text($line['new_slug']) : null;
        if ($newSlug !== null) {
            if ($newSlug === '' || Str::slug($newSlug) !== $newSlug) {
                return self::skip('адрес «'.$newSlug.'» не годится');
            }
            if ($starter) {
                return self::skip('«'.$slug.'» — стартовая категория: обновление создало бы её снова под старым адресом');
            }
            if ($newSlug !== $slug && Category::query()->where('slug', $newSlug)->exists()) {
                return self::skip('адрес «'.$newSlug.'» занят');
            }
            $fill['slug'] = $newSlug;
        }
        $category->fill($fill);
        $standing = $category->translations->pluck('name', 'locale')->all();
        $renamed = array_diff_assoc($names, $standing);
        if (! $category->isDirty() && $renamed === []) {
            return self::skip('«'.$slug.'» уже такая');
        }
        $category->save();
        foreach ($renamed as $locale => $text) {
            $category->translations()->updateOrCreate(['locale' => $locale], ['name' => $text]);
        }
        if ($renamed !== []) {
            $said[] = self::languages($renamed);
        }
        if ($category->wasChanged('slug')) {
            // A draft names its category by the address; the old address of the page leads nowhere (no place keeps it).
            $drafts = DB::table('product_drafts')->where('category', $slug)->update(['category' => $newSlug]);
            $said[] = 'адрес «'.$slug.'» → «'.$newSlug.'»'.($drafts > 0 ? ' (черновиков: '.$drafts.')' : '');
        }

        return self::done('Категория «'.$slug.'»: '.implode('; ', $said));
    }

    // ── texts ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{done?: string, skip?: string} */
    private function productText(array $line): array
    {
        $product = Product::query()->with('variants')->find((int) ($line['product'] ?? 0));
        $field = self::text($line['field'] ?? null);
        $language = self::text($line['language'] ?? null) ?: CatalogLocales::CONTENT_SOURCE;
        if ($product === null) {
            return self::skip('нет товара #'.($line['product'] ?? '?'));
        }
        if (! in_array($field, ['title', 'description', 'model'], true)) {
            return self::skip('поле «'.$field.'» не из title, description, model');
        }
        if ($field === 'model' && $language !== CatalogLocales::CONTENT_SOURCE) {
            return self::skip('у модели нет языков');
        }
        if ($language !== CatalogLocales::CONTENT_SOURCE && ! array_key_exists($language, CatalogLocales::TRANSLATION_OPTIONS)) {
            return self::skip('языка «'.$language.'» нет');
        }
        $source = $language === CatalogLocales::CONTENT_SOURCE;
        $translations = (array) ($product->translations ?? []);
        $standing = $source ? $product->{$field} : ($translations[$language][$field] ?? null);
        if (! is_string($standing)) {
            return self::skip('у товара #'.$product->id.' нет '.($source ? 'поля «'.$field.'»' : 'перевода «'.$field.'» на '.$language));
        }
        $to = is_scalar($line['to'] ?? null) ? (string) $line['to'] : '';
        $label = 'Товар '.$product->id.' · '.$field.' ('.$language.')';
        if (($line['whole'] ?? false) === true) {
            $was = is_scalar($line['was'] ?? null) ? (string) $line['was'] : '';
            if ($standing === $to) {
                return self::skip('текст уже такой');
            }
            if ($was === '' || ! str_starts_with($standing, $was)) {
                return self::skip('текст начинается не с «'.$was.'»: «'.mb_substr($standing, 0, 60).'…»');
            }
            [$next, $said] = [$to, 'заменён целиком: «'.mb_substr($to, 0, 80).(mb_strlen($to) > 80 ? '…' : '').'»'];
        } else {
            $find = is_scalar($line['find'] ?? null) ? (string) $line['find'] : '';
            // A piece the correction keeps inside itself («Gen 5» → «Gen 5 (2023)») is found again once it is applied:
            // the correction standing in the text is that line done, not a piece to correct twice.
            if ($find !== '' && $to !== '' && str_contains($to, $find) && str_contains($standing, $to)) {
                return self::skip('в тексте уже стоит «'.trim($to).'»');
            }
            $times = $find === '' ? 0 : substr_count($standing, $find);
            if ($times !== 1) {
                return self::skip($find === '' ? 'не сказано, что искать' : ($times === 0 ? 'в тексте нет «'.$find.'»' : '«'.$find.'» стоит в тексте '.$times.' раза'));
            }
            $next = str_replace($find, $to, $standing);
            $said = $to === '' ? 'убрано «'.trim($find).'»' : '«'.trim($find).'» → «'.trim($to).'»';
        }
        if ($field === 'title' && trim($next) === '') {
            return self::skip('название не может стать пустым');
        }
        if ($source) {
            // The other languages are the list's own lines, not something to make again (decision of 2026-12-19).
            $product->translationsKept = true;
            try {
                $product->update([$field => $field === 'description' ? $next : trim($next)]);
            } finally {
                $product->translationsKept = false;
            }
        } else {
            $translations[$language][$field] = $next;
            $product->update(['translations' => $translations]);
            // A configuration keeps a copy of the product's text in that language, and the page shows the copy first.
            foreach ($product->variants as $variant) {
                $copies = (array) ($variant->translations ?? []);
                if (($copies[$language][$field] ?? null) === $standing) {
                    $copies[$language][$field] = $next;
                    $variant->update(['translations' => $copies]);
                }
            }
        }

        return self::done($label.': '.$said);
    }

    // ── shared ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Writes a value as the admin's form does: typed by its characteristic (number, unit, yes/no answer), with the
     * translations given by hand; none given leaves it to the translator.
     *
     * @param  array<string, string>  $translations
     */
    private function retype(AttributeValue $row, AttributeDefinition $definition, string $text, ?string $unit, array $translations): void
    {
        $typed = $this->normalizer->normalize(['attribute_definition_id' => $definition->id, 'value' => $text, 'unit' => $unit]) ?? [];
        $row->fill([...array_intersect_key($typed, array_flip(['value', 'normalized_value', 'numeric_value', 'boolean_value', 'unit'])),
            'translations' => $translations === [] ? null : $translations]);
        $row->save();
    }

    /** The product's value of a characteristic, its own or a configuration's, but the one named. */
    private function carried(int $productId, AttributeDefinition $definition, ?int $except = null): ?AttributeValue
    {
        return AttributeValue::query()->where('attribute_definition_id', $definition->id)
            ->where(fn ($query) => $query->where('product_id', $productId)
                ->orWhereIn('product_variant_id', ProductVariant::query()->where('product_id', $productId)->select('id')))
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))->first();
    }

    /** Why a value of the characteristic would repeat a column and say otherwise there, on the row's own product or configuration. */
    private function repeats(AttributeDefinition $definition, string $text, AttributeValue $row): ?string
    {
        return RepeatedColumns::refusal($definition->key, $text, $row->product_id === null ? null : (int) $row->product_id,
            $row->product_variant_id === null ? null : (int) $row->product_variant_id);
    }

    /**
     * A product's card shows first the characteristics chosen for it: one the product no longer carries goes from that
     * choice, and a value moved under another characteristic is chosen there, as a merge does.
     */
    private function cardKeys(int $productId, string $lost, ?string $instead): void
    {
        $product = Product::query()->find($productId);
        $keys = array_values((array) ($product?->card_attribute_keys ?? []));
        $definition = AttributeDefinition::query()->where('key', $lost)->first();
        if ($product === null || ! in_array($lost, $keys, true) || ($definition !== null && $this->carried($productId, $definition) !== null)) {
            return;
        }
        $keys = array_values(array_unique(array_filter(array_map(fn (string $key): ?string => $key === $lost ? $instead : $key, $keys))));
        $product->forceFill(['card_attribute_keys' => $keys])->saveQuietly();
    }

    /**
     * The translations a line gives for a text, in the languages the shop translates into; any other language is
     * ignored. A translation is checked as the translator's answer is.
     *
     * @return array<string, string>|string the translations, or why one cannot stand
     */
    private function given(array $line, string $kind, string $source): array|string
    {
        $given = [];
        foreach (array_keys(CatalogLocales::contentTranslations()) as $locale) {
            if (! array_key_exists($locale, $line) || $line[$locale] === null) {
                continue;
            }
            $text = self::text($line[$locale]);
            if (! is_string($line[$locale]) || ! CardTranslationState::acceptable($kind, $source, $text, $locale)) {
                return 'перевод на '.$locale.' «'.$text.'» не годится как перевод';
            }
            $given[$locale] = $text;
        }

        return $given;
    }

    /**
     * Names a line gives a characteristic or a group: in English, the shop's languages and the admin's Russian. A name
     * given here is a person's word; it is checked as the translator's answer is, so the keeper of names never takes
     * it for one that could not stand (CatalogNames).
     *
     * @return array<string, string>|string
     */
    private function names(array $line, string $kind, string $source): array|string
    {
        $names = [];
        foreach (self::NAME_LANGUAGES as $locale) {
            if (! array_key_exists($locale, $line) || $line[$locale] === null) {
                continue;
            }
            $text = self::text($line[$locale]);
            if ($text === '' || mb_strlen($text) > 255 || ! CardTranslationState::acceptable($kind, $source, $text, $locale)) {
                return 'название на '.$locale.' «'.$text.'» не годится';
            }
            $names[$locale] = $text;
        }

        return $names;
    }

    /**
     * The translations a value carries, without empty ones.
     *
     * @return array<string, string>
     */
    private static function own(AttributeValue $row): array
    {
        return array_filter((array) ($row->translations ?? []), fn (mixed $text): bool => is_string($text) && trim($text) !== '');
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function unit(mixed $unit): ?string
    {
        $unit = self::text($unit);

        return $unit === '' ? null : $unit;
    }

    private static function unitNote(?string $unit, AttributeValue $row): string
    {
        return $unit !== null && preg_match('/^[\d\s.,]+$/', trim((string) $row->value)) === 1 ? ' '.$unit : '';
    }

    /** @param  array<string, string>  $texts */
    private static function languages(array $texts): string
    {
        return implode(', ', array_map(fn (string $locale, string $text): string => $locale.' «'.$text.'»', array_keys($texts), $texts));
    }

    /** The name the admin shows in Russian: the Russian one when given, the stored one otherwise. */
    private static function categoryName(Category $category): string
    {
        return (string) ($category->translations->firstWhere('locale', 'ru')?->name ?? $category->name);
    }

    private static function definitionName(AttributeDefinition $definition): string
    {
        $russian = ($definition->translations ?? [])['ru'] ?? null;

        return is_string($russian) && trim($russian) !== '' ? trim($russian) : (string) $definition->label;
    }

    /** @return array{done: string} */
    private static function done(string $text): array
    {
        return ['done' => $text];
    }

    /** @return array{skip: string} */
    private static function skip(string $why): array
    {
        return ['skip' => $why];
    }
}
