<?php

namespace App\Filament\Schemas;

use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Schemas\ProductForm;
use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Filament\Support\ActionErrors;
use App\Filament\Support\ConfigurationOptions;
use App\Filament\Support\NoticeLines;
use App\Filament\Support\ProductVariantFormState;
use App\Filament\Support\SiteNotice;
use App\Models\CustomerGroup;
use App\Models\ProductVariant;
use App\Models\StockUnit;
use App\Services\Catalog\OfferChange;
use App\Services\Catalog\Offers;
use App\Services\Catalog\SiteChange;
use App\Services\Products\ProductCondition;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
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
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Items of a configuration sold otherwise (decision of 2026-12-13): a few came from another supplier at another
 * purchase price, one has a scratch. A configuration is an offer - one condition, one price - and these items get one
 * of their own (`Offers::sellAs()`), which the storefront offers as a choice of its own. One window for every place:
 * over the table of items on the product's page, and over the units ticked in the list of units, where the items are
 * chosen by the ticks instead of in the window.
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
            ->fillForm(fn (Get $get): array => ['quantity' => 1, 'unit_ids' => [], ...self::opening($get('condition'), $get('price'))])
            ->schema(fn (Get $get): array => self::fields($get))
            ->action(function (array $data, Get $get, mixed $livewire, Action $action): void {
                $variantId = $get('id');
                if (! $livewire instanceof EditProduct || ! is_numeric($variantId)) {
                    $action->cancel();
                }
                $site = SiteChange::ofProducts([$livewire->getRecord()->getKey()]);
                self::saveFirst($livewire, $action);
                $source = ProductVariant::query()->where('product_id', $livewire->getRecord()->getKey())->find((int) $variantId);
                try {
                    $change = app(Offers::class)->sellAs(
                        $source ?? throw ValidationException::withMessages(['quantity' => __('Этой конфигурации больше нет.')]),
                        ['quantity' => $data['quantity'] ?? 1, 'unit_ids' => $data['unit_ids'] ?? []],
                        $data['condition'] ?? null, $data['price'] ?? null, (array) ($data['group_prices'] ?? []));
                } catch (ValidationException $exception) {
                    throw ActionErrors::under($livewire, self::inWindow($exception, 'quantity', ['variant_id']));
                }
                // A configuration may have been made or removed: the form shows the books again.
                $livewire->fillFormAgain();
                Notification::make()->success()->title(self::became($change))
                    ->body(NoticeLines::body([self::went($change), ...SiteNotice::lines($site)]))->send();
            });
    }

    /**
     * Over the units ticked in the list of units («Единицы склада»): the window of the product's page without its
     * choice of items - they are ticked already. Units of several configurations move each within its own product, all
     * in one step (`Offers::sellEachAs()`); a configuration that offers them so already stays as it is. A unit no longer
     * in stock - sold or written off - is named and left as it is.
     */
    public static function bulk(): BulkAction
    {
        return BulkAction::make('offerTickedUnits')->label(__('Цена и состояние'))->icon(Heroicon::OutlinedTag)->color('gray')
            ->modalHeading(__('Цена и состояние отмеченных штук'))
            ->modalDescription(__('Отмеченные штуки будут продаваться в другом состоянии или по другой цене: на сайте это отдельный вариант товара. Штуки разных конфигураций переходят каждая внутри своего товара.'))
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalSubmitActionLabel(__('Применить'))
            ->fillForm(function (Collection $records): array {
                // The offer the ticked items have now, where they share one; a price they do not share is left empty: each keeps its own.
                $sources = collect(self::ticked($records))->map(fn (array $line): ProductVariant => $line[0]);
                $shared = fn (string $field): mixed => $sources->map(fn (ProductVariant $variant): string => (string) $variant->getAttribute($field))
                    ->unique()->count() === 1 ? $sources->first()->getAttribute($field) : null;

                return self::opening($shared('condition'), $shared('price'));
            })
            ->schema(fn (Collection $records): array => self::tickedFields($records))
            ->action(function (Collection $records, array $data, mixed $livewire): void {
                $ticked = self::ticked($records);
                $leftOut = self::leftOut($records);
                if ($ticked === []) {
                    Notification::make()->warning()->title(__('Менять нечего: отмеченных штук нет в наличии.'))->send();

                    return;
                }
                $site = SiteChange::ofProducts(array_map(fn (array $line): int => (int) $line[0]->product_id, $ticked));
                try {
                    $done = app(Offers::class)->sellEachAs(array_map(fn (array $line): array => [$line[0], ['unit_ids' => $line[1]]], $ticked),
                        $data['condition'] ?? null, $data['price'] ?? null, (array) ($data['group_prices'] ?? []));
                } catch (ValidationException $exception) {
                    throw ActionErrors::under($livewire, self::inWindow($exception, 'condition', ['variant_id', 'unit_ids', 'quantity']));
                }
                self::toldTicked($done, $leftOut, $site);
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * What will happen to items of one configuration, said before it does: they become a variant of their own, join one
     * that offers them so already, or - all of them - make the configuration itself change. The product page asks it of
     * what its form shows, the list of units of the books.
     *
     * @param  iterable<ProductVariant>  $others  the product's other configurations, in the order of the books
     * @param  int  $count  how many items are to move
     * @param  int  $inStock  how many items the configuration has in stock
     */
    public static function outcomeOf(ProductVariant $source, iterable $others, int $count, int $inStock, mixed $condition, mixed $price): string
    {
        $offers = app(Offers::class);
        try {
            [$condition, $price] = $offers->wanted($source, $condition, $price);
        } catch (ValidationException $exception) {
            return (string) collect($exception->errors())->flatten()->first();
        }
        $offer = ProductVariantFormState::label(['condition' => $condition, 'price' => $price, 'currency' => $source->currency], named: false);
        if ($offers->sameOffer($others, $source, $condition, $price) !== null) {
            return implode(' ', array_filter([
                __('В вариант «:offer», который уже есть у этого товара, перейдёт :count шт.', ['count' => $count, 'offer' => $offer]),
                CustomerGroup::query()->exists() ? __('Его цены для групп клиентов остаются, кроме заполненных здесь.') : null,
                $count >= $inStock && $offers->goesWhenEmptied($source) ? __('Эта конфигурация опустеет и будет удалена.') : null,
            ]));
        }
        if ($count >= $inStock) {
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
            // Silent while the window says what the block says: on opening there is nothing to tell yet.
            ...self::offer($block('currency'), [fn (Get $window): ?string => self::asksForChange($block, $window) ? self::outcome($block, $window) : null]),
        ];
    }

    /**
     * The window over the ticked units: what they are to be offered as, and a line per configuration of what will
     * happen to its items - each said with its product when there are several. The units ticked that are no longer in
     * stock are named as left as they are.
     *
     * @param  Collection<int, StockUnit>  $records
     * @return list<Component>
     */
    private static function tickedFields(Collection $records): array
    {
        $ticked = self::ticked($records);
        $currencies = collect($ticked)->map(fn (array $line): string => (string) $line[0]->currency)->unique();
        $asks = function (Get $window) use ($ticked): bool {
            $offers = app(Offers::class);

            return collect($ticked)->contains(fn (array $line): bool => $offers->asksForChange($line[0], $window('condition'), $window('price')))
                || collect((array) ($window('group_prices') ?? []))->contains(fn (mixed $price): bool => filled($price));
        };
        $lines = array_map(fn (array $line): Closure => function (Get $window) use ($line, $asks, $ticked): ?string {
            [$source, $unitIds] = $line;
            if (! $asks($window)) {
                return null;
            }
            $others = ProductVariant::query()->where('product_id', $source->product_id)->whereKeyNot($source->getKey())->orderBy('id')->get();
            $outcome = self::outcomeOf($source, $others, count($unitIds), $source->stockUnits()->inStock()->count(), $window('condition'), $window('price'));

            return count($ticked) > 1 ? self::quoted(self::named($source)).': '.$outcome : $outcome;
        }, $ticked);
        $leftOut = self::leftOut($records);
        $lines[] = fn (): ?string => match (true) {
            $ticked === [] => __('Менять нечего: отмеченных штук нет в наличии.'),
            $leftOut->isNotEmpty() => __('Не в наличии и останутся как есть: :units.', ['units' => self::listed($leftOut)]),
            default => null,
        };

        return self::offer($currencies->count() === 1 ? $currencies->first() : null, $lines);
    }

    /**
     * What the items are to be sold as - the condition and the price once, the prices for groups of customers - and
     * under them the lines that say what will happen, each shown while it has something to say. The window of the
     * product's page and the one over the ticked units are one window.
     *
     * @param  list<Closure(Get): ?string>  $outcome
     * @return list<Component>
     */
    private static function offer(mixed $currency, array $outcome): array
    {
        return [
            Grid::make(2)->schema([
                Select::make('condition')->label(__('Состояние'))->options(ProductCondition::options())
                    ->required()->selectablePlaceholder(false)->live(),
                TextInput::make('price')->label(__('Цена'))->numeric()->minValue(0)->maxValue(9999999999.99)
                    ->suffix(filled($currency) ? (string) $currency : 'CZK')->live(onBlur: true),
            ]),
            ...ProductForm::groupPrices(live: true),
            ...array_map(fn (Closure $line, int $index): Text => Text::make(fn (Get $get): string => (string) $line($get))
                ->key($index === 0 ? 'offerOutcome' : 'offerOutcome'.$index)
                ->visible(fn (Get $get): bool => filled($line($get))), $outcome, array_keys($outcome)),
        ];
    }

    /**
     * What the window opens with: the offer the items have now, and no group's price - empty, not the configuration's
     * own: a group's price over cheaper items would make the group pay more than everybody else.
     *
     * @return array<string, mixed>
     */
    private static function opening(mixed $condition, mixed $price): array
    {
        return [
            'condition' => in_array($condition, ProductCondition::VALUES, true) ? $condition : 'new',
            'price' => is_numeric($price) ? (float) $price : null,
            'group_prices' => CustomerGroup::query()->pluck('id')->mapWithKeys(fn (mixed $id): array => [(int) $id => null])->all(),
        ];
    }

    /** Another condition or price than the block's, or a group's price typed: the window asks for something. */
    private static function asksForChange(Get $block, Get $window): bool
    {
        $source = self::asTheFormSays($block);

        return $source !== null && (app(Offers::class)->asksForChange($source, $window('condition'), $window('price'))
            || collect((array) ($window('group_prices') ?? []))->contains(fn (mixed $price): bool => filled($price)));
    }

    /** What will happen to the block's items, from what the form shows: saving the form first will write that. */
    private static function outcome(Get $block, Get $window): string
    {
        $source = self::asTheFormSays($block);
        if ($source === null) {
            return '';
        }
        $rows = count(self::rows($block));
        $count = min($rows, max(1, count((array) ($window('unit_ids') ?? [])), is_numeric($window('quantity')) ? (int) $window('quantity') : 1));

        return self::outcomeOf($source, self::others($block, $source), $count, $rows, $window('condition'), $window('price'));
    }

    /**
     * The configurations of the ticked units that are in stock, each once with its ticked units, in the order of the list.
     *
     * @param  Collection<int, StockUnit>  $records
     * @return list<array{0: ProductVariant, 1: list<int>}>
     */
    private static function ticked(Collection $records): array
    {
        return $records->filter(fn (StockUnit $unit): bool => $unit->status === StockUnit::IN_STOCK && $unit->variant !== null)
            ->groupBy('product_variant_id')
            ->map(fn (Collection $units): array => [$units->first()->variant, $units->map(fn (StockUnit $unit): int => (int) $unit->getKey())->values()->all()])
            ->values()->all();
    }

    /**
     * The ticked units that are not in stock: sold or written off, nothing of their offer to change.
     *
     * @param  Collection<int, StockUnit>  $records
     * @return Collection<int, StockUnit>
     */
    private static function leftOut(Collection $records): Collection
    {
        return $records->reject(fn (StockUnit $unit): bool => $unit->status === StockUnit::IN_STOCK && $unit->variant !== null)->values();
    }

    /**
     * «U-000123 (продана), U-000124 (списана)». A narrow window broke a number after its hyphen: a word joiner holds
     * the digits to it.
     *
     * @param  Collection<int, StockUnit>  $units
     */
    private static function listed(Collection $units): string
    {
        return $units->map(fn (StockUnit $unit): string => str_replace('-', "-\u{2060}", (string) $unit->code)
            .' ('.mb_strtolower(StockUnitResource::statuses()[$unit->status] ?? $unit->status).')')->implode(', ');
    }

    /** «Lenovo ThinkPad T14 · Новый · 900 CZK»: a configuration among those of other products. */
    private static function named(ProductVariant $variant): string
    {
        return $variant->product?->title.' · '.ProductVariantFormState::label($variant->only(['name', 'condition', 'price', 'currency']));
    }

    /** In the quotation marks of the admin's language, as the sentences around it have them. */
    private static function quoted(string $text): string
    {
        return __('«:text»', ['text' => $text]);
    }

    /**
     * What the ticked units became. One configuration is told as the product's page tells it; several are told one by
     * one, each with its product. The units of a configuration that offered them so already, and the units not in stock,
     * are said to have stayed as they were.
     *
     * @param  array{changes: list<OfferChange>, unchanged: list<ProductVariant>}  $done
     * @param  Collection<int, StockUnit>  $leftOut
     */
    private static function toldTicked(array $done, Collection $leftOut, SiteChange $site): void
    {
        $several = count($done['changes']) > 1;
        $stayed = array_filter([
            $done['unchanged'] === [] ? null : __('Уже продавались так и остались как есть: :offers.',
                ['offers' => collect($done['unchanged'])->map(fn (ProductVariant $variant): string => self::quoted(self::named($variant)))->implode(', ')]),
            $leftOut->isEmpty() ? null : __('Не в наличии и остались как есть: :units.', ['units' => self::listed($leftOut)]),
        ]);
        $body = $several
            ? array_map(fn (OfferChange $change): string => trim($change->variant->product?->title.': '.self::became($change).'. '.self::went($change)), $done['changes'])
            : array_filter([self::went($done['changes'][0])]);
        Notification::make()->success()
            ->title($several ? __('Цена и состояние изменены у :count шт.', ['count' => array_sum(array_map(fn (OfferChange $change): int => $change->moved, $done['changes']))])
                : self::became($done['changes'][0]))
            ->body(NoticeLines::body([implode(' ', [...$body, ...$stayed]), ...SiteNotice::lines($site)]))
            ->send();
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

    /** Where the items are now: a variant of their own, one that was there, or the whole configuration changed. */
    private static function became(OfferChange $change): string
    {
        $offer = self::inOnePiece(ProductVariantFormState::label($change->variant->only(['condition', 'price', 'currency']), named: false));

        return match (true) {
            $change->itself => __('Вся конфигурация теперь: :offer', ['offer' => $offer]),
            $change->created => __(':count шт. теперь отдельным вариантом: :offer', ['count' => $change->moved, 'offer' => $offer]),
            default => __(':count шт. теперь в варианте: :offer', ['count' => $change->moved, 'offer' => $offer]),
        };
    }

    /** The configuration the items left, when it went for having nothing else of its own. */
    private static function went(OfferChange $change): ?string
    {
        return $change->removed ? __('Прежняя конфигурация «:offer» опустела и удалена.',
            ['offer' => self::inOnePiece(ProductVariantFormState::label($change->source->only(['condition', 'price', 'currency']), named: false))]) : null;
    }

    /**
     * A variant's label kept on one line of a narrow notification, which broke «Б/у» after its slash: its spaces do
     * not break, and a word joiner holds the slash to the letter after it. The line breaks before the label instead.
     */
    private static function inOnePiece(string $label): string
    {
        return str_replace([' ', '/'], ["\u{00A0}", "/\u{2060}"], $label);
    }

    /**
     * A refusal about what the window has no field for - the configuration itself, the items chosen by the ticks - is
     * said under one it has: the number of items on the product's page, the condition over the ticked units.
     *
     * @param  list<string>  $about  the names of the refusals the window has no field for
     */
    private static function inWindow(ValidationException $exception, string $field, array $about): ValidationException
    {
        $errors = $exception->errors();
        foreach (array_intersect_key($errors, array_flip($about)) as $name => $messages) {
            $errors[$field] = [...($errors[$field] ?? []), ...$messages];
            unset($errors[$name]);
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
