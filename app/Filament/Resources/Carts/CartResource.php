<?php

namespace App\Filament\Resources\Carts;

use App\Filament\Clusters\Clients;
use App\Filament\Resources\Carts\Pages\ListCarts;
use App\Filament\Resources\LocalizedResource as Resource;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Schemas\CartAction;
use App\Filament\Schemas\SaleAction;
use App\Models\Cart;
use App\Services\Catalog\Carts;
use App\Services\Catalog\CustomerPricing;
use App\Services\Catalog\ProductSearch;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * The carts with an address of their own, in one list (decision of 2026-12-17): for whom, what is in it, how many
 * pieces and for how much - counted as the cart's page counts them, a customer's cart at the prices that customer sees
 * - when it was made and last opened, and the address to copy. The shop's carts and the customers' come first; a
 * visitor's anonymous cart is shown under a filter, or when its address is searched for. A cart is made from the
 * products list or in the chat, so the list has no form of its own.
 */
class CartResource extends Resource
{
    protected static ?string $model = Cart::class;

    protected static ?string $navigationLabel = 'Корзины';

    protected static ?string $modelLabel = 'корзина';

    protected static ?string $pluralModelLabel = 'корзины';

    protected static ?string $cluster = Clients::class;

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'code';

    protected static ?int $globalSearchSort = 11;

    /** A cart is put together from the products ticked in their list, or in the chat. */
    public static function canCreate(): bool
    {
        return false;
    }

    /** By its code - a pasted address is read as its code - by whom it is for and by the customer's name. */
    public static function getGloballySearchableAttributes(): array
    {
        return ['code', 'note', 'customer.name'];
    }

    public static function getGlobalSearchResults(string $search): Collection
    {
        return parent::getGlobalSearchResults(Carts::codeOf($search) ?? $search);
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with('customer');
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return __('Корзина :code', ['code' => $record->code]);
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter([__('Для кого') => $record->customer?->name ?? $record->note], fn (?string $detail): bool => filled($detail));
    }

    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        return self::getUrl('index', ['search' => $record->code]);
    }

    public static function table(Table $table): Table
    {
        $overview = fn (Cart $record, ListCarts $livewire): array => $livewire->overviewOf($record);

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('customer.group'))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('created_at')->orderByDesc('id'))
            ->columns([
                // The customer, or the shop's words; both when the shop wrote words about a customer's cart.
                TextColumn::make('for')->label(__('Для кого'))
                    ->state(fn (Cart $record): ?string => $record->customer?->name ?? $record->note)
                    ->description(fn (Cart $record): ?string => $record->customer !== null ? $record->note : null)
                    ->placeholder('—')->wrap(),
                TextColumn::make('contents')->label(__('Что в корзине'))->extraHeaderAttributes(['style' => 'min-width: 14rem'])
                    ->state(fn (Cart $record, ListCarts $livewire): ?string => self::contents($overview($record, $livewire)['lines']))
                    ->placeholder(__('пусто'))->wrap(),
                TextColumn::make('pieces')->label(__('Штук'))->alignEnd()
                    ->state(fn (Cart $record, ListCarts $livewire): int => $overview($record, $livewire)['pieces']),
                TextColumn::make('sum')->label(__('Сумма'))->alignEnd()->wrap()
                    ->state(fn (Cart $record, ListCarts $livewire): ?string => self::sum($overview($record, $livewire)['totals']))
                    ->description(fn (Cart $record, ListCarts $livewire): ?string => self::prices($record, $overview($record, $livewire)['unpriced']))
                    ->placeholder('—'),
                // When it was made, and under it when it was last opened: one column, so the row's buttons stay in sight.
                // Making a cart is not opening it (`Cart::openedAt()`): a cart sent and not yet looked at says so.
                TextColumn::make('created_at')->label(__('Собрана'))->since()->dateTimeTooltip('d.m.Y H:i')->sortable()
                    ->description(fn (Cart $record): string => ($opened = $record->openedAt()) === null ? __('ещё не открывали')
                        : __('открыта :when', ['when' => $opened->diffForHumans()])),
                // The end of the address, by which a cart sent back is recognised; a press copies the whole address a
                // customer can open, whatever address the admin itself was opened by.
                TextColumn::make('code')->label(__('Адрес'))
                    ->formatStateUsing(fn (string $state): string => '…/cart/'.$state)
                    ->copyable()->copyableState(fn (Cart $record): string => app(Carts::class)->address($record))
                    ->copyMessage(__('Скопировано'))->color('gray'),
            ])
            ->searchable()
            ->searchUsing(fn (Builder $query, string $search): Builder => self::search($query, $search))
            ->searchPlaceholder(__('Для кого или адрес корзины'))
            ->filters([
                // A visitor's cart without a name is not mixed into the shop's own: it is shown when asked for, or when
                // its address is searched for - a customer who sent their cart's address is found by it.
                TernaryFilter::make('anonymous')->label(__('Анонимные корзины'))
                    ->placeholder(__('Не показывать'))->trueLabel(__('Только анонимные'))->falseLabel(__('Вместе с остальными'))
                    ->query(function (Builder $query, array $data, ListCarts $livewire): Builder {
                        $value = $data['value'] ?? null;
                        if (blank($value)) {
                            $code = Carts::codeOf($livewire->getTableSearch());

                            return $query->where(fn (Builder $shown): Builder => $shown->named()
                                ->when($code !== null, fn (Builder $searched): Builder => $searched->orWhere('code', $code)));
                        }

                        return $value ? $query->anonymous() : $query;
                    })
                    ->excludeWhenResolvingRecord(),
            ])
            ->recordActions([
                Action::make('openOnSite')->label(__('Открыть на сайте'))->tooltip(__('Открыть на сайте'))
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)->iconButton()->color('gray')
                    ->url(fn (Cart $record): string => app(Carts::class)->address($record))->openUrlInNewTab(),
                SaleAction::forCart(),
                ActionGroup::make([
                    CartAction::forWhomAction(),
                    DeleteAction::make()
                        ->modalHeading(__('Удалить корзину?'))
                        ->modalDescription(__('Корзина исчезнет: по её адресу сайт скажет, что её больше нет. Товары, склад и продажи не изменятся.'))
                        ->modalSubmitActionLabel(__('Удалить')),
                ]),
            ])
            ->emptyStateIcon(Heroicon::OutlinedShoppingCart)
            ->emptyStateHeading(fn (ListCarts $livewire): string => filled($livewire->getTableSearch()) ? __('Таких корзин нет') : __('Корзин пока нет'))
            ->emptyStateDescription(__('Здесь корзины со своим адресом: собранные для клиентов и корзины клиентов магазина. Собрать корзину: «Товары» → отметить товары → «Корзина по ссылке». Корзины посетителей без имени — в фильтре «Анонимные корзины».'))
            ->emptyStateActions([
                Action::make('toProducts')->label(__('К товарам'))->icon(Heroicon::OutlinedCube)->url(fn (): string => ProductResource::getUrl('index')),
            ]);
    }

    /**
     * What a search names: a pasted address or a bare code finds that very cart; other words look in whom the cart is for
     * and in its customer's name, firm, mail and phone.
     */
    public static function search(Builder $query, string $search): Builder
    {
        $code = Carts::codeOf($search);
        if ($code !== null) {
            return $query->where('code', $code);
        }
        // What a person typed is signs, not wildcards: «50%» looks for a per cent sign, as the search of products does.
        $has = ProductSearch::has(trim($search));

        return $query->where(fn (Builder $any): Builder => $has($has($any, 'note'), 'code', 'or')
            ->orWhereHas('customer', fn (Builder $customer): Builder => $customer->where(
                fn (Builder $named): Builder => $has($has($has($has($named, 'name'), 'company', 'or'), 'email', 'or'), 'phone', 'or'))));
    }

    /**
     * «Lenovo ThinkPad T14, Dell P2422H и ещё 3»: the first two lines and how many more.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private static function contents(array $lines): ?string
    {
        if ($lines === []) {
            return null;
        }
        $first = array_map(fn (array $line): string => Carts::title($line), array_slice($lines, 0, 2));
        $more = count($lines) - count($first);

        return implode(', ', $first).($more > 0 ? ' '.__('и ещё :count', ['count' => $more]) : '');
    }

    /**
     * A sum in each currency the cart holds; a sum and its currency stay on one line when the column wraps.
     *
     * @param  list<array{currency: string, sum: float}>  $totals
     */
    private static function sum(array $totals): ?string
    {
        return $totals === [] ? null : implode(' + ', array_map(fn (array $total): string => Number::format($total['sum'], maxPrecision: 2,
            locale: app()->getLocale())."\u{00A0}".$total['currency'], $totals));
    }

    /** Under the sum: the group whose prices it was counted at, and the pieces it could not count without a price. */
    private static function prices(Cart $cart, int $unpriced): ?string
    {
        $group = CustomerPricing::groupOf($cart->customer);

        return implode(' · ', array_filter([
            $group === null ? null : __('цены группы «:name»', ['name' => $group->name]),
            $unpriced > 0 ? __('без цены: :count шт.', ['count' => $unpriced]) : null,
        ])) ?: null;
    }

    public static function getPages(): array
    {
        return ['index' => ListCarts::route('/')];
    }
}
