<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Concerns\InteractsWithCatalogCleanup;
use App\Filament\Resources\NumberedList as ListRecords;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Schemas\CartAction;
use App\Filament\Schemas\ProductCategoryActions;
use App\Filament\Schemas\PurchaseAction;
use App\Filament\Schemas\SaleAction;
use App\Filament\Support\ProductTablePreferences;
use App\Filament\Support\PutsBackOnSale;
use App\Models\Product;
use App\Models\StockUnit;
use App\Models\User;
use App\Services\Products\CardTranslationState;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ListProducts extends ListRecords
{
    use InteractsWithCatalogCleanup;
    use PutsBackOnSale;

    protected static string $resource = ProductResource::class;

    /** @var list<int>|null products with a text lacking a shop language */
    private ?array $untranslated = null;

    public function getTabs(): array
    {
        return [
            'all' => Tab::make(__('Все')),
            // What the site really shows: on sale, with a price and with units (decisions of 2026-12-19 and 2026-12-23).
            'visible' => Tab::make(__('На сайте'))
                ->modifyQueryUsing(fn (Builder $query) => $query->visibleInCatalog()),
            // Asleep: off the storefront, the card kept for when the same product comes in again.
            'hidden' => Tab::make(__('Сняты с продажи'))
                ->modifyQueryUsing(fn (Builder $query) => $query->where(fn (Builder $hidden) => $hidden
                    ->where('status', '!=', 'published')->orWhere('is_active', false))),
            // Without units, whatever else is true of it - and with that every product the site does not show for want of
            // units (decision of 2026-12-23), one whose units are not for sale included: the row's badge says «Нет в наличии».
            'sold_out' => Tab::make(__('Нет в наличии'))
                ->badge(fn (): ?int => self::withoutUnits(Product::query())->count() ?: null)->badgeColor('gray')
                ->modifyQueryUsing(fn (Builder $query) => self::withoutUnits($query)),
            // On sale, and not on the site until a configuration gets a price (decision of 2026-12-19). The tab shows
            // while any wait, and stays for whoever is pricing the last of them.
            'unpriced' => Tab::make(__('Без цены'))
                ->badge(fn (): int => $this->waitingForPriceCount())->badgeColor('warning')
                ->visible(fn (): bool => $this->activeTab === 'unpriced' || $this->waitingForPriceCount() > 0)
                ->modifyQueryUsing(fn (Builder $query) => $query->waitingForPrice()),
            // What the operator marked for themselves (decision of 2026-12-12): products that wait for a decision,
            // each with its note. The tab shows while any wait, and stays for whoever takes the last mark off.
            'attention' => Tab::make(__('Ждут решения'))
                ->badge(fn (): int => $this->awaitingDecisionCount())->badgeColor('warning')
                ->visible(fn (): bool => $this->activeTab === 'attention' || $this->awaitingDecisionCount() > 0)
                ->modifyQueryUsing(fn (Builder $query) => $query->awaitingDecision()),
            // In a category that has kinds, the product's kind is still to be chosen (decision of 2026-11-25);
            // the tab shows while any wait, and stays for whoever is moving the last of them.
            'awaiting_kind' => Tab::make(__('Вид не выбран'))
                ->badge(fn (): int => $this->awaitingKindCount())->badgeColor('warning')
                ->visible(fn (): bool => $this->activeTab === 'awaiting_kind' || $this->awaitingKindCount() > 0)
                ->modifyQueryUsing(fn (Builder $query) => ProductCategoryActions::awaitingKind($query)),
            // A text a buyer reads still lacks a shop language (decision of 2026-11-27); the bot asks for it
            // by itself, and the tab shows while any wait, as the status page's «Переводы» does.
            'untranslated' => Tab::make(__('Без перевода'))
                ->badge(fn (): int => count($this->untranslatedIds()))->badgeColor('warning')
                ->visible(fn (): bool => $this->activeTab === 'untranslated' || $this->untranslatedIds() !== [])
                ->modifyQueryUsing(fn (Builder $query) => $query->whereKey($this->untranslatedIds())),
        ];
    }

    private static function withoutUnits(Builder $products): Builder
    {
        return $products->where(fn (Builder $without): Builder => $without
            ->whereDoesntHave('variants', fn (Builder $variant): Builder => $variant->where('quantity', '>', 0))
            ->orWhere(fn (Builder $waiting): Builder => $waiting->waitingForUnits()));
    }

    private function waitingForPriceCount(): int
    {
        // Counted at each drawing: a price given in this same request changes it.
        return Product::query()->waitingForPrice()->count();
    }

    private function awaitingDecisionCount(): int
    {
        // Counted at each drawing, as the kinds are: a mark set or taken off in this same request changes it.
        return Product::query()->awaitingDecision()->count();
    }

    private function awaitingKindCount(): int
    {
        // Counted at each drawing: a move in this same request changes it.
        return ProductCategoryActions::awaitingKind(Product::query())->count();
    }

    /** @return list<int> read once per request: the whole catalog's texts are looked at */
    private function untranslatedIds(): array
    {
        return $this->untranslated ??= app(CardTranslationState::class)->pendingProductIds();
    }

    /** «#12» is a product here; a unit with that number is named with the product it belongs to (decision of 2026-12-30). */
    protected function unitInstead(StockUnit $unit): ?string
    {
        $product = $unit->variant?->product_id;

        return $product === null ? __('Штука :code есть в учёте, её товар удалён из каталога', ['code' => $unit->code])
            : __('Штука :code — у товара №:number', ['code' => $unit->code, 'number' => $product]);
    }

    public function table(Table $table): Table
    {
        // Database preferences survive logout and cannot leak through a shared session.
        return parent::table($table)->persistFiltersInSession(false);
    }

    public function getTableColumnsSessionKey(): string
    {
        return parent::getTableColumnsSessionKey().'.compact-v1';
    }

    public function getHasReorderedTableColumnsSessionKey(): string
    {
        return parent::getHasReorderedTableColumnsSessionKey().'.compact-v1';
    }

    public function bootedInteractsWithTable(): void
    {
        $isMounting = $this->shouldMountInteractsWithTable;

        if ($isMounting) {
            $filters = $this->tableFilters;

            if ($filters === null && ! request()->query->has('filters') && ($user = $this->preferencesUser())) {
                $filters = ProductTablePreferences::read($user);
            }

            $this->tableFilters = ProductTablePreferences::normalize($filters ?? []);
        }

        parent::bootedInteractsWithTable();

        if ($isMounting) {
            $this->saveAppliedFilters();
        }
    }

    protected function handleTableFilterUpdates(): void
    {
        $this->tableFilters = ProductTablePreferences::normalize($this->tableFilters ?? []);
        parent::handleTableFilterUpdates();
        $this->saveAppliedFilters();
    }

    private function saveAppliedFilters(): void
    {
        if ($user = $this->preferencesUser()) {
            ProductTablePreferences::save($user, $this->tableFilters ?? []);
        }
    }

    private function preferencesUser(): ?User
    {
        $user = Filament::auth()->user();
        $panel = Filament::getCurrentPanel();

        return $user instanceof User && $panel && $user->canAccessPanel($panel) ? $user : null;
    }

    /** The window that follows a cart put together from the ticked products: its address (`CartAction::bulk()`). */
    public function cartMadeAction(): Action
    {
        return CartAction::made();
    }

    protected function getHeaderActions(): array
    {
        return [
            // Always there, not only once products are ticked (decision of 2026-12-08): a sale starts from an empty line.
            SaleAction::make(),
            // The other everyday step beside it (decision of 2026-12-12): items that came, with what they cost.
            PurchaseAction::make(),
            CreateAction::make(),
            $this->catalogCleanupAction('catalog'),
        ];
    }
}
