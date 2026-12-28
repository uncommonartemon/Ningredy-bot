<?php

namespace App\Services\Products;

use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Services\Catalog\CategoryStandard;
use App\Services\Catalog\FilterCell;
use App\Services\Catalog\TextValue;
use App\Services\Catalog\YesNo;
use Illuminate\Support\Str;

/** Form helpers only: no AI, no changes to automatic card assembly. */
class ManualProductAttributes
{
    /**
     * The category's form as empty rows. A scope picks part of it: false the characteristics of the
     * product, true those that tell its configurations apart (`is_variant`); null all of them.
     */
    public function defaults(int|string|null $categoryId, ?bool $variant = null): array
    {
        if (! $categoryId) {
            return [];
        }

        return app(CategoryStandard::class)->form(Category::find($categoryId))
            ->filter(fn (AttributeDefinition $definition): bool => $variant === null || (bool) $definition->is_variant === $variant)
            ->mapWithKeys(fn (AttributeDefinition $definition): array => [Str::uuid()->toString() => [
                'attribute_definition_id' => $definition->id,
                'value' => null,
                'unit' => $definition->default_unit,
                '_category_default' => true,
            ]])->all();
    }

    /** A new configuration's empty rows: none for a characteristic the product's table already holds. */
    public function configurationDefaults(int|string|null $categoryId, array $productRows): array
    {
        return $this->withDefaults([], $this->defaults($categoryId, variant: true), $productRows);
    }

    /**
     * The category's empty rows, each where its value is kept (decision of 2026-12-13): a characteristic
     * of the product in the product's table, one that tells configurations apart in each configuration's.
     * A characteristic the form already holds in the other level gets no empty row: one the product's
     * table holds is not added to a configuration, one a configuration holds (the assistant writes there)
     * is not added to the product's table. Replace only untouched preset rows; never delete entered or
     * persisted data.
     *
     * @param  array<string, mixed>  $form  the product form's state: «attributes» is the product's table, «variants» its configurations
     */
    public function applyCategory(array $form, int|string|null $categoryId): array
    {
        $variants = array_map(fn (array $variant): array => [...$variant, 'attributes' => $this->kept($variant['attributes'] ?? [])], $form['variants'] ?? []);
        $form['attributes'] = $this->withDefaults($form['attributes'] ?? [], $this->defaults($categoryId, variant: false),
            array_merge([], ...array_values(array_column($variants, 'attributes'))));
        foreach ($variants as $key => $variant) {
            $form['variants'][$key]['attributes'] = $this->withDefaults($variant['attributes'], $this->defaults($categoryId, variant: true), $form['attributes']);
        }

        return $form;
    }

    /** Untouched preset rows give way to $defaults; a characteristic in $rows or $elsewhere is not added again. */
    private function withDefaults(array $rows, array $defaults, array $elsewhere = []): array
    {
        $rows = $this->kept($rows);
        $present = array_merge(array_column($rows, 'attribute_definition_id'), array_column($elsewhere, 'attribute_definition_id'));
        foreach ($defaults as $key => $row) {
            if (! in_array($row['attribute_definition_id'], $present)) {
                $rows[$key] = $row;
            }
        }

        return $rows;
    }

    /** Rows that stay when the category changes: entered, saved or chosen by hand, not an untouched preset. */
    private function kept(array $rows): array
    {
        return array_filter($rows, fn (array $row): bool => ! ($row['_category_default'] ?? false) || filled($row['value'] ?? null) || isset($row['id']));
    }

    /** Suggestions belong to this attribute, not to all specs with similar words. */
    public function suggestions(int|string|null $definitionId, ?string $search = null): array
    {
        if (! $definitionId) {
            return [];
        }

        return AttributeValue::query()->where('attribute_definition_id', $definitionId)
            ->where('value', '!=', '')
            ->when(filled($search), fn ($query) => $query->whereLike('value', '%'.trim($search).'%'))
            ->select('value')->distinct()->orderBy('value')->limit(100)->pluck('value')->all();
    }

    /**
     * @param  ?AttributeValue  $record  the row the form holds: the form carries its translations along unseen, and the ones
     *                                   that come back as they are stored are not given for a new text
     */
    public function normalize(array $data, ?AttributeValue $record = null): ?array
    {
        $value = TextValue::trimmed((string) ($data['value'] ?? ''));
        if ($value === '' || empty($data['attribute_definition_id'])) {
            return null;
        }

        if ($record !== null && ($data['translations'] ?? []) == ($record->translations ?? [])) {
            unset($data['translations']);
        }

        $definition = AttributeDefinition::findOrFail($data['attribute_definition_id']);
        $unit = trim((string) (array_key_exists('unit', $data) ? $data['unit'] : $definition->default_unit));

        $normalized = [
            'attribute_definition_id' => $definition->id,
            'value' => $value,
            'normalized_value' => FilterCell::of($value, $definition->data_type, $definition->default_unit, $unit),
            'unit' => $unit !== '' ? $unit : null,
            // The value's own rule reads its number and answer again on saving (AttributeValue::saving, `Measure`);
            // «1» and «0» are answers only for a yes/no type.
            'boolean_value' => YesNo::read($value, digits: $definition->data_type === 'boolean'),
        ];
        if (array_key_exists('translations', $data)) {
            $normalized['translations'] = [];
            foreach (array_keys(CatalogLocales::TRANSLATION_OPTIONS) as $locale) {
                $translation = $data['translations'][$locale] ?? null;
                // A legacy flat value is kept: saving a form must not erase data it does not edit.
                if (is_string($translation) && $translation !== '' && mb_strlen($translation) <= 2000) {
                    $normalized['translations'][$locale] = $translation;
                }
                if (is_array($translation)) {
                    foreach (['name', 'value'] as $field) {
                        if (is_string($translation[$field] ?? null) && mb_strlen($translation[$field]) <= 2000) {
                            $normalized['translations'][$locale][$field] = $translation[$field];
                        }
                    }
                }
            }
        }

        return $normalized;
    }
}
