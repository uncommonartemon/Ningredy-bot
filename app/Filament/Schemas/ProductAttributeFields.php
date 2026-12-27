<?php

namespace App\Filament\Schemas;

use App\Filament\Support\LocalizedName;
use App\Filament\Support\PastedProductAttributes;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Product;
use App\Services\Catalog\AttributeDictionary;
use App\Services\Catalog\RepeatedColumns;
use App\Services\Products\ManualProductAttributes;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * A product's characteristics are kept at two levels: a value of the product, shared by all its
 * configurations, and a value of one configuration. The form shows each level in a table of its
 * own, with the same rows, so every value the shop's page shows is edited here (decision of 2026-12-13).
 */
class ProductAttributeFields
{
    /** The configuration's own values: in each block of «variants». */
    public static function make(): Repeater
    {
        return self::table(ofProduct: false);
    }

    /** The product's values, shared by its configurations: above them. */
    public static function forProduct(): Repeater
    {
        return self::table(ofProduct: true);
    }

    private static function table(bool $ofProduct): Repeater
    {
        return Repeater::make('attributes')
            // A configuration's row carries the configuration, not the product; the filter keeps the
            // product's table to its own rows, for what it shows and for what its save deletes.
            ->relationship('attributes', $ofProduct ? fn (Builder $query): Builder => $query->whereNull('product_variant_id') : null)
            ->label($ofProduct ? __('Характеристики товара') : __('Характеристики конфигурации'))
            ->hintAction(fn (Repeater $component): Action => self::pasteAction($component, $ofProduct))
            ->table([
                TableColumn::make(__('Характеристика'))->width('38%'),
                TableColumn::make(__('Группа'))->width('10rem'),
                TableColumn::make(__('Значение')),
                TableColumn::make(__('Единица'))->width('6rem'),
            ])->compact()
            ->extraAttributes(['class' => 'product-attributes-compact'])
            ->schema([
                Hidden::make('_category_default')->dehydrated(false),
                Hidden::make('translations'),
                Select::make('attribute_definition_id')->label(__('Характеристика'))
                    ->extraInputAttributes(['aria-label' => __('Характеристика')])
                    // The product's table offers the characteristics of the product; a configuration's
                    // offers every one, as before, for a value that differs between configurations. The
                    // condition is the configuration's own field, never a characteristic (decision of 2026-12-19).
                    ->options(fn (Get $get, $livewire): array => RelatedCatalogForms::attributeOptions($ofProduct ? false : null, [$get('attribute_definition_id')],
                        [RepeatedColumns::CONDITION])
                        + (method_exists($livewire, 'getProductAiOptions') ? $livewire->getProductAiOptions('attribute') : []))
                    ->searchable()->preload()->live()
                    ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                    ->required(fn (Get $get): bool => filled($get('value')))
                    ->afterStateUpdated(function (Get $get, Set $set, $state, $old): void {
                        if ((string) $state === (string) $old) {
                            return;
                        }
                        if (filled($old)) {
                            $set('value', null);
                            $set('unit', AttributeDefinition::find($state)?->default_unit);
                        } elseif (blank($get('unit'))) {
                            $set('unit', AttributeDefinition::find($state)?->default_unit);
                        }
                        $set('_category_default', false);
                    })
                    ->createOptionForm(RelatedCatalogForms::attribute())
                    // A characteristic made in the product's table is one of the product, so that table offers it again.
                    ->createOptionUsing(fn (array $data): int => AttributeDefinition::create($ofProduct ? [...$data, 'is_variant' => false] : $data)->id)
                    // The pencil opens the characteristic itself (decision of 2026-11-13): its name,
                    // group, type, unit and other names belong to every product that has it, so they
                    // are saved at once, not with this product.
                    ->editOptionForm(fn (): array => [Hidden::make('id'), ...RelatedCatalogForms::attribute()])
                    ->editOptionModalHeading(__('Характеристика для всех товаров'))
                    ->fillEditOptionActionFormUsing(fn (Select $component): ?array => is_numeric($component->getState())
                        ? AttributeDefinition::query()->find($component->getState())?->only(['id', 'label', 'attribute_group_id', 'data_type', 'default_unit', 'aliases'])
                        : null)
                    ->updateOptionUsing(function (array $data, Select $component): void {
                        AttributeDefinition::query()->find($component->getState())
                            ?->update(Arr::only($data, ['label', 'attribute_group_id', 'data_type', 'default_unit', 'aliases']));
                    })
                    ->editOptionAction(fn (Action $action): Action => $action->tooltip(__('Открыть характеристику'))
                        ->visible(fn (Select $component): bool => is_numeric($component->getState()))),
                TextEntry::make('characteristic_group')->hiddenLabel()->placeholder('—')
                    ->state(fn (Get $get): ?string => is_numeric($get('attribute_definition_id'))
                        ? LocalizedName::of(app(AttributeDictionary::class)->all()->firstWhere('id', (int) $get('attribute_definition_id'))?->group)
                        : null),
                TextInput::make('value')->label(__('Значение'))
                    ->extraInputAttributes(['aria-label' => __('Значение')])
                    ->placeholder(__('Введите или выберите из подсказок'))
                    ->datalist(fn (Get $get): array => app(ManualProductAttributes::class)->suggestions($get('attribute_definition_id'), $get('value')))
                    ->live(debounce: 400)
                    ->required(fn (?AttributeValue $record): bool => $record?->exists ?? false)
                    ->rules([fn (Get $get, ?AttributeValue $record, mixed $livewire): Closure => self::sameAsTheColumns($get, $ofProduct, $record, $livewire)])
                    ->maxLength(2000),
                TextInput::make('unit')->label(__('Единица'))->maxLength(24)->live(onBlur: true)
                    ->extraInputAttributes(['aria-label' => __('Единица')])
                    ->afterStateUpdated(fn (Set $set) => $set('_category_default', false))
                    ->placeholder('—'),
            ])
            // The category's empty rows, each in its own table; a configuration does not get one the product's table holds.
            ->default(fn (Get $get): array => $ofProduct
                ? app(ManualProductAttributes::class)->defaults($get('category_id'), variant: false)
                : app(ManualProductAttributes::class)->configurationDefaults($get('../../category_id'), $get('../../attributes') ?? []))
            ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): ?array => app(ManualProductAttributes::class)->normalize($data))
            ->mutateRelationshipDataBeforeSaveUsing(fn (array $data, AttributeValue $record): ?array => app(ManualProductAttributes::class)->normalize($data, $record))
            ->addActionLabel(__('Добавить характеристику'))->columnSpanFull();
    }

    /**
     * A colour or a brand written as a characteristic says what the form's own fields say, and the condition is never
     * one (decision of 2026-12-19): said under the value before the model refuses it. The fields are read as the form
     * holds them. The product's table is written before the configurations, so its colour must also agree with the
     * colours they have until this save: a colour changed in the same save is said, not refused halfway by the model.
     * A row saved before and left as it was is not asked again, as the model does not ask it: an older row does not
     * stop the rest of the product from being saved.
     */
    private static function sameAsTheColumns(Get $get, bool $ofProduct, ?AttributeValue $record, mixed $livewire): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($get, $ofProduct, $record, $livewire): void {
            $definitionId = $get('attribute_definition_id');
            $key = is_numeric($definitionId) ? AttributeDefinition::query()->whereKey($definitionId)->value('key') : null;
            if (! in_array($key, RepeatedColumns::KEYS, true) || ! is_scalar($value) || trim((string) $value) === ''
                || ($record?->exists && (int) $record->attribute_definition_id === (int) $definitionId && trim((string) $record->value) === trim((string) $value))) {
                return;
            }
            $colours = $ofProduct ? collect((array) ($get('../../variants') ?? []))->pluck('color')->all() : [$get('../../color')];
            $brand = $ofProduct ? $get('../../brand_id') : $get('../../../../brand_id');
            $refusal = RepeatedColumns::against($key, (string) $value, $colours, is_numeric($brand) ? Brand::query()->find($brand) : null);
            $product = is_object($livewire) && method_exists($livewire, 'getRecord') ? $livewire->getRecord() : null;
            if ($refusal === null && $ofProduct && $key === 'color' && $product instanceof Product && $product->exists
                && RepeatedColumns::refusal($key, (string) $value, (int) $product->id, null) !== null) {
                $refusal = __('Сначала сохраните новый цвет конфигурации, потом впишите «:value» в характеристики товара: они записываются раньше конфигураций.',
                    ['value' => trim((string) $value)]);
            }
            if ($refusal !== null) {
                $fail($refusal);
            }
        };
    }

    private static function pasteAction(Repeater $component, bool $ofProduct): Action
    {
        return Action::make('pasteAttributes')->label(__('catalog-form.paste_from_excel'))->icon('heroicon-o-clipboard-document-list')
            ->modalHeading(__('catalog-form.paste_heading'))->modalSubmitActionLabel(__('catalog-form.paste_submit'))
            ->schema([
                Textarea::make('pasted_attributes')->label(__('catalog-form.paste_table'))->required()->rows(10)->maxLength(100000)
                    ->placeholder("CPU\tIntel Core i7\nRAM\t16\tGB")
                    ->helperText(__('catalog-form.paste_help')),
                Toggle::make('replace_filled')->label(__('catalog-form.replace_filled'))->default(false)
                    ->helperText(__('catalog-form.replace_help')),
                Toggle::make('create_missing')->label(__('catalog-form.create_missing'))->default(false)
                    ->helperText(__('catalog-form.create_help')),
            ])
            ->action(function (array $data, $livewire) use ($component, $ofProduct): void {
                try {
                    $result = app(PastedProductAttributes::class)->merge(
                        $data['pasted_attributes'], $component->getRawState() ?? [],
                        $data['replace_filled'] ?? false, $data['create_missing'] ?? false, ofProduct: $ofProduct,
                    );
                } catch (ValidationException $exception) {
                    $statePath = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
                    throw ValidationException::withMessages([
                        $statePath.'.pasted_attributes' => $exception->errors()['pasted_attributes'],
                    ]);
                }
                $component->rawState($result['rows']);
                $component->callAfterStateUpdated();
                Notification::make()->title(__('catalog-form.pasted'))
                    ->body(__('catalog-form.paste_result', array_diff_key($result, ['rows' => true])))
                    ->success()->send();
            });
    }
}
