<?php

namespace App\Filament\Schemas;

use App\Filament\Support\LocalizedName;
use App\Filament\Support\ProductOptions;
use App\Models\AttributeDefinition;
use App\Models\AttributeGroup;
use App\Models\Category;
use App\Services\Catalog\AttributeDictionary;
use App\Services\Catalog\CatalogNames;
use App\Services\Products\CatalogLocales;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Small native dialogs shared by related-record selects. */
final class RelatedCatalogForms
{
    public static function attribute(): array
    {
        return [
            TextInput::make('label')->label(__('Название'))->required()->maxLength(255),
            self::attributeGroupSelect(),
            self::dataTypeSelect(),
            TextInput::make('default_unit')->label(__('Единица по умолчанию'))->maxLength(24),
            self::aliasesField(),
        ];
    }

    /**
     * The kind of value a characteristic holds. Changing it, or the unit, reads the values again (decision of
     * 2026-12-17, `AttributeDefinition::readValuesAgain()`): their texts stay, their filter rows follow the new type.
     */
    public static function dataTypeSelect(): Select
    {
        return Select::make('data_type')->label(__('Тип данных'))->options(self::dataTypes())->default('text')->required()
            ->helperText(__('При смене типа или единицы значения читаются заново: у числа фильтр показывает само число с единицей, а слова после него остаются в карточке.'))
            // «1» of a count would become «Yes» for good while «4» stays a text nobody can tick; the chat refuses the same.
            ->rules([fn (?Model $record, Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($record, $get): void {
                $definition = $record instanceof AttributeDefinition ? $record : AttributeDefinition::query()->find($get('id'));
                if ($value === 'boolean' && $definition?->exists && $definition->getOriginal('data_type') !== 'boolean' && ! $definition->everyValueAnswers()) {
                    $fail(__('Тип «Да/нет» только для характеристики, все значения которой начинаются с Yes или No (или равны 1 или 0).'));
                }
            }]);
    }

    /** @return array<string, string> The kinds of value a characteristic holds, as the admin names them. */
    public static function dataTypes(): array
    {
        return ['text' => __('Текст'), 'number' => __('Число'), 'boolean' => __('Да/нет')];
    }

    /**
     * Other names the characteristic answers to (decision of 2026-11-13): a card naming it so
     * writes its value here instead of creating a second characteristic. A name another
     * characteristic answers to is refused, or one name would mean two of them.
     */
    public static function aliasesField(): TagsInput
    {
        return TagsInput::make('aliases')->label(__('Другие названия'))->placeholder(__('Добавьте название'))
            ->helperText(__('Так эту характеристику могут назвать в карточке: бот запишет значение сюда и не создаст вторую характеристику.'))
            ->nestedRecursiveRules(['string', 'max:255'])
            ->rules([fn (?Model $record, Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($record, $get): void {
                $id = $record instanceof AttributeDefinition ? $record->id : $get('id');
                $dictionary = app(AttributeDictionary::class);
                foreach ((array) $value as $name) {
                    $normalized = AttributeDictionary::normalize((string) $name);
                    $other = $dictionary->all()->first(fn (AttributeDefinition $definition): bool => (int) $definition->id !== (int) $id
                        && in_array($normalized, $dictionary->names($definition), true));
                    if ($other !== null) {
                        $fail(__('«:name» уже называет характеристику «:other».', ['name' => $name, 'other' => LocalizedName::of($other)]));

                        return;
                    }
                }
            }])
            ->columnSpanFull();
    }

    public static function attributeGroup(): array
    {
        return [
            TextInput::make('name')->label(__('catalog-groups.english_name'))->required()->maxLength(255)
                ->unique(table: AttributeGroup::class, column: 'name', ignorable: fn (?Model $record) => $record instanceof AttributeGroup ? $record : null, ignoreRecord: false)
                ->rules([fn (?Model $record): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($record): void {
                    if (AttributeGroup::query()->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $value))])
                        ->when($record instanceof AttributeGroup && $record->exists, fn ($query) => $query->whereKeyNot($record->id))->exists()) {
                        $fail(__('validation.unique', ['attribute' => __('catalog-groups.english_name')]));
                    }
                }]),
            // The English name is the field above; the other languages of the shop follow.
            ...self::nameFields(except: [CatalogLocales::CONTENT_SOURCE]),
            TextInput::make('sort_order')->label(__('Порядок'))->integer()->minValue(0)->default(0)->required(),
            Toggle::make('highlight_in_filters')->label(__('catalog-groups.highlight'))->default(true)
                ->helperText(__('catalog-groups.highlight_help')),
        ];
    }

    /**
     * A field per language of the shop for the name of a group or a characteristic. An empty
     * one is filled by the bot within minutes (CatalogNames), so none is required.
     *
     * @param  list<string>  $except
     * @return list<TextInput>
     */
    public static function nameFields(array $except = []): array
    {
        return array_map(fn (string $locale): TextInput => TextInput::make("translations.{$locale}")
            ->label(CatalogLocales::LABELS[$locale] ?? $locale)->maxLength(255)->placeholder(__('Переведёт бот')),
            array_values(array_diff(CatalogNames::locales(), $except)));
    }

    public static function attributeGroupSelect(): Select
    {
        return Select::make('attribute_group_id')->label(__('catalog-groups.group'))
            ->options(fn (): array => LocalizedName::options(AttributeGroup::query()->orderBy('sort_order')->orderBy('name')->orderBy('id')))
            ->searchable()->preload()->placeholder(__('catalog-groups.ungrouped'))
            ->createOptionForm(self::attributeGroup())
            ->createOptionUsing(fn (array $data): int => AttributeGroup::query()->create($data)->id)
            ->helperText(__('catalog-groups.optional_help'));
    }

    /**
     * Native optgroups, also used by the nested attribute dialog in category forms. With a scope,
     * only the characteristics of that scope (`is_variant`), and those in $keep whatever theirs:
     * a row keeps the name of what it holds. Characteristics named in $except are not offered, unless kept.
     *
     * @param  array<int, mixed>  $keep
     * @param  list<string>  $except  keys
     */
    public static function attributeOptions(?bool $variant = null, array $keep = [], array $except = []): array
    {
        $kept = array_filter($keep, fn (mixed $id): bool => is_numeric($id));

        return AttributeDefinition::query()->with('group')
            ->when($variant !== null, fn ($query) => $query->where(fn ($query) => $query->where('is_variant', $variant)
                ->orWhereIn('id', $kept)))
            ->when($except !== [], fn ($query) => $query->where(fn ($query) => $query->whereNotIn('key', $except)->orWhereIn('id', $kept)))
            ->get()
            ->sortBy(fn (AttributeDefinition $definition): array => [
                $definition->group === null ? 1 : 0, $definition->group?->sort_order ?? 0,
                mb_strtolower($definition->group?->name ?? ''), $definition->group?->id ?? 0,
                $definition->sort_order, $definition->key,
            ])
            ->groupBy(fn (AttributeDefinition $definition): string => LocalizedName::of($definition->group) ?? __('catalog-groups.ungrouped'))
            ->map(fn ($definitions): array => $definitions->mapWithKeys(fn (AttributeDefinition $definition): array => [$definition->id => LocalizedName::of($definition)])->all())
            ->all();
    }

    public static function category(): array
    {
        return [
            TextInput::make('name')->label(__('Название на английском'))->required()->maxLength(255)
                ->unique(table: Category::class, column: 'name'),
            Select::make('product_type_affinity')->label(__('Тип товаров категории'))
                ->options(ProductOptions::types())->required(),
            Select::make('parent_id')->label(__('Родительская категория'))
                ->options(fn (): array => LocalizedName::options(Category::query()->orderBy('sort_order')->orderBy('name')))
                ->searchable()->preload(),
            self::defaultAttributes()->dehydrated(true),
            Toggle::make('is_active')->label(__('Активна'))->default(true),
        ];
    }

    public static function defaultAttributes(): Select
    {
        return Select::make('default_attribute_ids')->label(__('Стартовые характеристики'))
            ->options(fn (): array => self::attributeOptions())
            ->multiple()->searchable()->preload()->reorderable()->default([])
            ->createOptionForm(self::attribute())
            ->createOptionUsing(fn (array $data): int => AttributeDefinition::query()->create($data)->id);
    }

    /** What every card of the category must carry; research is told the keys, the card names what is missing. */
    public static function requiredAttributes(): Select
    {
        return Select::make('required_attribute_ids')->label(__('Обязательные характеристики'))
            ->helperText(__('Что должно быть в карточке товара этой категории. Исследование ищет их по ключам; чего не нашло — карточка честно перечислит.'))
            ->options(fn (): array => self::attributeOptions())
            ->multiple()->searchable()->preload()->default([])
            ->createOptionForm(self::attribute())
            ->createOptionUsing(fn (array $data): int => AttributeDefinition::query()->create($data)->id);
    }

    public static function createCategory(array $data): int
    {
        return DB::transaction(function () use ($data): int {
            $defaultIds = $data['default_attribute_ids'] ?? [];
            $requiredIds = $data['required_attribute_ids'] ?? [];
            unset($data['default_attribute_ids'], $data['required_attribute_ids']);
            $category = Category::query()->create($data);
            $category->syncDefaultAttributes($defaultIds);
            $category->syncRequiredAttributes($requiredIds);

            return $category->id;
        });
    }
}
