<?php

namespace App\Filament\Schemas;

use App\Exceptions\CartRefused;
use App\Filament\Support\ActionErrors;
use App\Filament\Support\ConfigurationOptions;
use App\Filament\Support\CustomerSelect;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\Carts;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;

/**
 * A cart the shop puts together and sends (decision of 2026-12-17): the products ticked in the list become the lines of
 * a cart with an address of its own, for a customer of the shop or for whom the shop's words say. The window that
 * follows shows the address, to copy or to open, and stays until it is closed. Nothing is reserved. Whom a cart is for
 * is changed in the list of carts with the same two fields.
 */
final class CartAction
{
    /** For the products ticked in the list: a line for each that can be bought, the others named apart. */
    public static function bulk(): BulkAction
    {
        return BulkAction::make('makeCart')
            ->label(__('Корзина по ссылке'))
            ->icon(Heroicon::OutlinedShoppingCart)
            ->modalHeading(__('Корзина по ссылке'))
            ->modalDescription(__('Получится корзина со своим адресом: отправьте его клиенту, он откроет корзину и сможет её поправить. Товар не резервируется.'))
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel(__('Собрать корзину'))
            ->fillForm(fn (Collection $records): array => self::state($records))
            ->schema([
                Hidden::make('left_out')->dehydrated(false),
                Callout::make(__('Не войдут — сейчас не продаются'))
                    ->description(fn (Get $get): ?string => $get('left_out'))
                    ->warning()
                    ->visible(fn (Get $get): bool => filled($get('left_out'))),
                Repeater::make('lines')->label(__('Что в корзине'))
                    ->table([
                        TableColumn::make(__('Товар')),
                        TableColumn::make(__('Конфигурация'))->width('22rem'),
                        TableColumn::make(__('Количество'))->width('7rem'),
                    ])->compact()
                    ->schema([
                        Hidden::make('product_id'),
                        Hidden::make('title'),
                        // An entry, as the other tables of the admin show a text in a cell: the table gives it the cell's margins.
                        TextEntry::make('product')->label(__('Товар'))->hiddenLabel()->state(fn (Get $get): string => (string) $get('title')),
                        // A product with several offers lets one choose; the one its card shows first - the cheapest - stands first.
                        Select::make('variant_id')->label(__('Конфигурация'))->extraInputAttributes(['aria-label' => __('Конфигурация')])
                            ->options(fn (Get $get): array => self::offers($get('product_id')))
                            ->required()->selectablePlaceholder(false),
                        TextInput::make('quantity')->label(__('Количество'))->extraInputAttributes(['aria-label' => __('Количество')])
                            ->integer()->minValue(1)->maxValue(CartItem::MOST)->default(1)->required(),
                    ])
                    ->addable(false)->reorderable(false),
                Grid::make(['default' => 1, 'md' => 2])->schema(self::forWhom()),
            ])
            ->action(function (array $data, mixed $livewire): void {
                // The window hands its lines over as a plain list, while it knows each line by its key: a refusal is
                // keyed by the line, so it is shown under that line's own field.
                $schema = $livewire->getSchema($livewire->getMountedActionSchemaName());
                $lines = array_values($data['lines'] ?? []);
                $keys = array_keys((array) ($schema->getRawState()['lines'] ?? []));
                try {
                    $cart = app(Carts::class)->compose(count($keys) === count($lines) ? array_combine($keys, $lines) : $lines,
                        filled($data['customer_id'] ?? null) ? (int) $data['customer_id'] : null, $data['note'] ?? null);
                } catch (CartRefused $refusal) {
                    throw ActionErrors::under($livewire, ValidationException::withMessages($refusal->errors()));
                }
                // The answer is a window of its own: the address, to copy or to open, until it is closed.
                $livewire->replaceMountedAction('cartMade', ['code' => $cart->code]);
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * The window that follows a cart put together: its address, to copy or to open on the site. It stays until it is
     * closed; a click beside it does not close it. The page that offers the selection defines it (`cartMadeAction()`).
     */
    public static function made(): Action
    {
        $address = fn (array $arguments): ?string => ($cart = Carts::byAddress($arguments['code'] ?? null)) === null ? null : app(Carts::class)->address($cart);

        return Action::make('cartMade')
            ->modalHeading(__('Корзина собрана'))
            ->modalDescription(__('Отправьте адрес клиенту. Корзина есть в «Клиенты → Корзины»; по ней можно записать продажу.'))
            ->modalIcon(Heroicon::OutlinedShoppingCart)
            ->modalWidth(Width::TwoExtraLarge)
            ->fillForm(fn (array $arguments): array => ['address' => $address($arguments)])
            ->schema([
                TextInput::make('address')->label(__('Адрес корзины'))->readOnly()->dehydrated(false)
                    ->copyable(copyMessage: __('Скопировано')),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Закрыть'))
            ->closeModalByClickingAway(false)
            ->extraModalFooterActions(fn (array $arguments): array => [
                Action::make('copyCartAddress')->label(__('Скопировать'))->icon(Heroicon::OutlinedClipboardDocument)
                    ->alpineClickHandler('window.navigator.clipboard.writeText('.Js::from($address($arguments)).'); $tooltip('
                        .Js::from(__('Скопировано')).', { theme: $store.theme, timeout: 2000 })'),
                Action::make('openCart')->label(__('Открыть'))->icon(Heroicon::OutlinedArrowTopRightOnSquare)->color('gray')
                    ->url($address($arguments))->openUrlInNewTab(),
            ]);
    }

    /** Whom a cart is for, changed from its row in the list of carts: the same two fields the cart was put together with. */
    public static function forWhomAction(): Action
    {
        return Action::make('forWhom')
            ->label(__('Для кого'))
            ->icon(Heroicon::OutlinedUser)
            ->modalHeading(__('Для кого корзина'))
            ->modalDescription(__('Корзина клиента считается по ценам его группы. Слова видны только магазину.'))
            ->modalWidth(Width::Large)
            ->schema(self::forWhom())
            ->fillForm(fn (Cart $record): array => ['customer_id' => $record->customer_id, 'note' => $record->note])
            ->modalSubmitActionLabel(__('Сохранить'))
            ->action(function (Cart $record, array $data, mixed $livewire, Action $action): void {
                try {
                    app(Carts::class)->assign($record, filled($data['customer_id'] ?? null) ? (int) $data['customer_id'] : null, $data['note'] ?? null);
                } catch (CartRefused $refusal) {
                    throw ActionErrors::under($livewire, ValidationException::withMessages($refusal->errors()));
                }
                $action->success();
            })
            ->successNotificationTitle(__('Сохранено'));
    }

    /**
     * Whom a cart is for: a customer of the shop, the shop's own words, or both. Putting a cart together needs neither;
     * taking both away from a cart that has them is refused by `Carts`, which says so under the words.
     *
     * @return list<Component>
     */
    public static function forWhom(): array
    {
        return [
            CustomerSelect::make()->helperText(__('Тогда корзина посчитается по ценам его группы.')),
            TextInput::make('note')->label(__('Для кого'))->maxLength(255)->placeholder(__('имя, фирма или пара слов'))
                ->helperText(__('Видно только магазину.')),
        ];
    }

    /**
     * The window's first state: a line for each product that can be bought, with the offer its card shows first and
     * one piece; the products that cannot be bought are named above the lines and left out.
     *
     * @param  Collection<int, Product>  $products
     * @return array<string, mixed>
     */
    private static function state(Collection $products): array
    {
        $products->loadMissing('variants');
        [$lines, $left] = [[], []];
        foreach ($products as $product) {
            $offer = Carts::offersOf($product)->first();
            if ($offer === null) {
                $left[] = $product->title;

                continue;
            }
            $lines[] = ['product_id' => $product->id, 'title' => $product->title, 'variant_id' => $offer->id, 'quantity' => 1];
        }

        return ['lines' => $lines, 'left_out' => implode(', ', $left), 'customer_id' => null, 'note' => null];
    }

    /** @return array<int, string> the offers of a product a cart can take, the cheapest first */
    private static function offers(mixed $productId): array
    {
        $product = is_numeric($productId) ? Product::query()->with('variants')->find((int) $productId) : null;

        return $product === null ? [] : Carts::offersOf($product)
            ->mapWithKeys(fn (ProductVariant $offer): array => [$offer->id => ConfigurationOptions::offer($offer)])->all();
    }
}
