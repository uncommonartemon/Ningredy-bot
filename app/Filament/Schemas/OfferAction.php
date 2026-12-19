<?php

namespace App\Filament\Schemas;

use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Schemas\ProductForm;
use App\Filament\Support\ActionErrors;
use App\Filament\Support\ConfigurationOptions;
use App\Filament\Support\ProductVariantFormState;
use App\Models\CustomerGroup;
use App\Models\ProductVariant;
use App\Services\Catalog\OfferChange;
use App\Services\Catalog\Offers;
use App\Services\Products\ProductCondition;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

/**
 * Items of a configuration sold otherwise (decision of 2026-12-13): a few came from another supplier at another
 * purchase price, one has a scratch. A configuration is an offer - one condition, one price - and these items get one
 * of their own (`Offers::sellAs()`), which the storefront offers as a choice of its own.
 */
final class OfferAction
{
    /**
     * Over the table of items on the product page, beside «Указать закупку»: some of the configuration's items in
     * stock, each named by its number and by what it was bought for and from whom. The product's form is saved first,
     * as «Сохранить» saves it, so nothing typed is lost; afterwards the form is read again, because a configuration may
     * have been made or removed. Shown on a saved configuration with a saved item in stock.
     */
    public static function forRows(): Action
    {
        return Action::make('offerUnits')->label(__('Цена и состояние'))->icon(Heroicon::OutlinedTag)
            ->button()->size(Size::Small)->color('gray')
            ->visible(fn (Get $get, mixed $livewire): bool => $livewire instanceof EditProduct && is_numeric($get('id')) && self::saved($get) !== [])
            ->modalHeading(__('Цена и состояние штук'))
            ->modalDescription(__('Отмеченные штуки будут продаваться в другом состоянии или по другой цене: на сайте это отдельный вариант товара. Перед этим карточка сохраняется, как кнопкой «Сохранить».'))
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalSubmitActionLabel(__('Применить'))
            ->fillForm(fn (Get $get): array => [
                'quantity' => 1,
                'unit_ids' => [],
                'condition' => in_array($get('condition'), ProductCondition::VALUES, true) ? $get('condition') : 'new',
                'price' => is_numeric($get('price')) ? $get('price') : null,
                // Empty, not the block's own: a group's price over cheaper items would make the group pay more than everybody else.
                'group_prices' => CustomerGroup::query()->pluck('id')->mapWithKeys(fn (mixed $id): array => [(int) $id => null])->all(),
            ])
            ->schema(fn (Get $get): array => self::fields($get))
            ->action(function (array $data, Get $get, mixed $livewire, Action $action): void {
                $variantId = $get('id');
                if (! $livewire instanceof EditProduct || ! is_numeric($variantId)) {
                    $action->cancel();
                }
                self::saveFirst($livewire, $action);
                $source = ProductVariant::query()->where('product_id', $livewire->getRecord()->getKey())->find((int) $variantId);
                try {
                    $change = app(Offers::class)->sellAs(
                        $source ?? throw ValidationException::withMessages(['quantity' => __('Этой конфигурации больше нет.')]),
                        ['quantity' => $data['quantity'] ?? 1, 'unit_ids' => $data['unit_ids'] ?? []],
                        $data['condition'] ?? null, $data['price'] ?? null, (array) ($data['group_prices'] ?? []));
                } catch (ValidationException $exception) {
                    throw ActionErrors::under($livewire, self::inWindow($exception));
                }
                // A configuration may have been made or removed: the form shows the books again.
                $livewire->fillFormAgain();
                self::told($change);
            });
    }

    /**
     * How many and which items, and what they are to be offered as. The line under the fields says what will happen.
     *
     * @return list<Component>
     */
    private static function fields(Get $block): array
    {
        return [
            TextInput::make('quantity')->label(__('Сколько штук'))->integer()->minValue(1)
                ->maxValue(max(1, count(self::rows($block))))->required()->live(onBlur: true),
            // Items of one configuration often came from different suppliers at different prices, which is why they are sold otherwise.
            CheckboxList::make('unit_ids')->label(__('Какие именно штуки'))
                ->options(fn (): array => self::units($block))
                ->helperText(__('Если не отмечать, перейдут штуки, о которых ничего не записано, затем самые старые.'))
                ->bulkToggleable()->searchable()->columns(2)
                ->live()
                ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                    if (count((array) $state) > (int) $get('quantity')) {
                        $set('quantity', count((array) $state));
                    }
                }),
            Grid::make(2)->schema([
                Select::make('condition')->label(__('Состояние'))->options(ProductCondition::options())
                    ->required()->selectablePlaceholder(false)->live(),
                TextInput::make('price')->label(__('Цена'))->numeric()->minValue(0)->maxValue(9999999999.99)
                    ->suffix(filled($block('currency')) ? (string) $block('currency') : 'CZK')->live(onBlur: true),
            ]),
            ...ProductForm::groupPrices(live: true),
            Text::make(fn (Get $get): string => self::outcome($block, $get))->key('offerOutcome')
                // Silent while the window says what the block says: on opening there is nothing to tell yet.
                ->visible(fn (Get $get): bool => self::asksForChange($block, $get)),
        ];
    }

    /** Another condition or price than the block's, or a group's price typed: the window asks for something. */
    private static function asksForChange(Get $block, Get $window): bool
    {
        $source = self::asTheFormSays($block);

        return $source !== null && (app(Offers::class)->asksForChange($source, $window('condition'), $window('price'))
            || collect((array) ($window('group_prices') ?? []))->contains(fn (mixed $price): bool => filled($price)));
    }

    /**
     * What will happen, said before it does: the items become a variant of their own, join one that offers them so
     * already, or - all of them - make this configuration itself change.
     */
    private static function outcome(Get $block, Get $window): string
    {
        $source = self::asTheFormSays($block);
        if ($source === null) {
            return '';
        }
        $offers = app(Offers::class);
        try {
            [$condition, $price] = $offers->wanted($source, $window('condition'), $window('price'));
        } catch (ValidationException $exception) {
            return (string) collect($exception->errors())->flatten()->first();
        }
        $offer = ProductVariantFormState::label(['condition' => $condition, 'price' => $price, 'currency' => $source->currency], named: false);
        $rows = count(self::rows($block));
        $count = min($rows, max(1, count((array) ($window('unit_ids') ?? [])), is_numeric($window('quantity')) ? (int) $window('quantity') : 1));
        if ($offers->sameOffer(self::others($block, $source), $source, $condition, $price) !== null) {
            return implode(' ', array_filter([
                __('В вариант «:offer», который уже есть у этого товара, перейдёт :count шт.', ['count' => $count, 'offer' => $offer]),
                CustomerGroup::query()->exists() ? __('Его цены для групп клиентов остаются, кроме заполненных здесь.') : null,
                $count >= $rows && $offers->goesWhenEmptied($source) ? __('Эта конфигурация опустеет и будет удалена.') : null,
            ]));
        }
        if ($count >= $rows) {
            return implode(' ', array_filter([
                __('Это все штуки конфигурации: она сама станет «:offer».', ['offer' => $offer]),
                $source->groupPrices()->exists() ? __('Её цены для групп клиентов заменятся заполненными здесь, пустое поле — обычная цена.') : null,
            ]));
        }

        // The site offers a variant only with a price (decision of 2026-12-19): one made without a price is not a choice there.
        return ProductVariant::pricedValue($price)
            ? __('В новый вариант «:offer» перейдёт :count шт. На сайте его можно выбрать отдельно.', ['count' => $count, 'offer' => $offer])
            : __('В новый вариант «:offer» перейдёт :count шт. Без цены он на сайте не предлагается.', ['count' => $count, 'offer' => $offer]);
    }

    /**
     * The form written as «Сохранить» writes it. When it cannot be, nothing moves: the window closes, the form's own
     * refusals stay under its fields, and the reason is said.
     */
    private static function saveFirst(EditProduct $page, Action $action): void
    {
        $saved = false;
        try {
            $saved = $page->saveBeforeChange();
        } catch (ValidationException $exception) {
            $page->setErrorBag($exception->errors());
            self::notSaved((string) collect($exception->errors())->flatten()->first());
            $action->cancel();
        }
        if (! $saved) {
            self::notSaved(null);
            $action->cancel();
        }
    }

    private static function notSaved(?string $reason): void
    {
        Notification::make()->danger()->persistent()->title(__('Штуки не перенесены: карточка не сохранилась'))->body($reason)->send();
    }

    private static function told(OfferChange $change): void
    {
        $offer = self::inOnePiece(ProductVariantFormState::label($change->variant->only(['condition', 'price', 'currency']), named: false));
        Notification::make()->success()
            ->title(match (true) {
                $change->itself => __('Вся конфигурация теперь: :offer', ['offer' => $offer]),
                $change->created => __(':count шт. теперь отдельным вариантом: :offer', ['count' => $change->moved, 'offer' => $offer]),
                default => __(':count шт. теперь в варианте: :offer', ['count' => $change->moved, 'offer' => $offer]),
            })
            ->body($change->removed ? __('Прежняя конфигурация «:offer» опустела и удалена.',
                ['offer' => self::inOnePiece(ProductVariantFormState::label($change->source->only(['condition', 'price', 'currency']), named: false))]) : null)
            ->send();
    }

    /**
     * A variant's label kept on one line of a narrow notification, which broke «Б/у» after its slash: its spaces do
     * not break, and a word joiner holds the slash to the letter after it. The line breaks before the label instead.
     */
    private static function inOnePiece(string $label): string
    {
        return str_replace([' ', '/'], ["\u{00A0}", "/\u{2060}"], $label);
    }

    /** A refusal about the configuration itself is said under the number of items: the window has no field for it. */
    private static function inWindow(ValidationException $exception): ValidationException
    {
        $errors = $exception->errors();
        if (isset($errors['variant_id'])) {
            $errors['quantity'] = [...($errors['quantity'] ?? []), ...$errors['variant_id']];
            unset($errors['variant_id']);
        }

        return ValidationException::withMessages($errors);
    }

    /**
     * The block's configuration as the form says it now - saving the form first will write that - for the line that
     * says what will happen.
     */
    private static function asTheFormSays(Get $block): ?ProductVariant
    {
        $variant = is_numeric($block('id')) ? ProductVariant::query()->find((int) $block('id')) : null;

        return $variant?->forceFill([...self::offerFields($block), 'price' => is_numeric($block('price')) ? $block('price') : null]);
    }

    /**
     * The product's other blocks, as the form shows them: the saved ones in their order, the new ones after - the order
     * the books will have once the form is saved.
     *
     * @return list<ProductVariant>
     */
    private static function others(Get $block, ProductVariant $source): array
    {
        $others = [];
        foreach ((array) ($block('../../variants') ?? []) as $state) {
            if (! is_array($state) || (is_numeric($state['id'] ?? null) && (int) $state['id'] === (int) $source->getKey())) {
                continue;
            }
            $others[] = (new ProductVariant)->forceFill([
                'id' => is_numeric($state['id'] ?? null) ? (int) $state['id'] : null,
                'is_active' => (bool) ($state['is_active'] ?? true),
                'price' => is_numeric($state['price'] ?? null) ? $state['price'] : null,
                ...array_map(fn (mixed $value): mixed => is_scalar($value) ? $value : null,
                    array_intersect_key($state, array_flip(['name', 'color', 'sku', 'mpn', 'gtin', 'currency', 'condition']))),
            ]);
        }
        usort($others, fn (ProductVariant $one, ProductVariant $other): int => [$one->id === null, $one->id] <=> [$other->id === null, $other->id]);

        return $others;
    }

    /** @return array<string, mixed> */
    private static function offerFields(Get $block): array
    {
        $fields = [];
        foreach (['name', 'color', 'sku', 'mpn', 'gtin', 'currency', 'condition'] as $field) {
            $fields[$field] = is_scalar($block($field)) ? $block($field) : null;
        }

        return $fields;
    }

    /**
     * The block's rows of items in stock, saved or not.
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(Get $block): array
    {
        return array_values(array_filter((array) ($block('stock_units') ?? []), 'is_array'));
    }

    /** @return list<int> the saved items among the block's rows */
    private static function saved(Get $block): array
    {
        return array_map('intval', array_values(array_filter(array_column(self::rows($block), 'id'), 'is_numeric')));
    }

    /**
     * The saved items the block shows, named as every window of the stock names them. A row taken away in the form and
     * not saved yet is not offered: saving the form first records that item as sold.
     *
     * @return array<int, string>
     */
    private static function units(Get $block): array
    {
        return array_intersect_key(ConfigurationOptions::units($block('id')), array_flip(self::saved($block)));
    }
}
