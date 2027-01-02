<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Concerns\GuardsCatalogEditRevision;
use App\Filament\Resources\Products\Pages\Concerns\HandlesProductPhotoUploads;
use App\Filament\Resources\Products\Pages\Concerns\InteractsWithProductFormAssistant;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Products\Schemas\ProductForm;
use App\Filament\Schemas\ProductAttentionActions;
use App\Filament\Schemas\ProductSaleActions;
use App\Filament\Schemas\SaleAction;
use App\Filament\Support\PutsBackOnSale;
use App\Filament\Support\SiteNotice;
use App\Models\Product;
use App\Services\Catalog\SiteChange;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;

class EditProduct extends EditRecord
{
    use GuardsCatalogEditRevision {
        beforeValidate as private guardProductAiEditRevision;
    }
    use HandlesProductPhotoUploads {
        afterSave as private saveProductPhotosAfterSave;
    }
    use InteractsWithProductFormAssistant;
    use PutsBackOnSale;

    protected static string $resource = ProductResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    public static bool $formActionsAreSticky = false;

    /** Set by the last step of a save of the form: a save that stopped on the way leaves it down. */
    private bool $savedJustNow = false;

    /** Whether the site showed the product before this save: the save may take its last unit or bring the first one. */
    private ?SiteChange $siteBeforeSave = null;

    protected function beforeValidate(): void
    {
        $this->guardProductAiEditRevision();
        $this->materializeProductAiProposals();
    }

    protected function beforeSave(): void
    {
        $this->siteBeforeSave = SiteChange::ofProducts([$this->getRecord()->getKey()]);
    }

    /** «Сохранено», and that the save took the product off the site or brought it back (decision of 2026-12-23). */
    protected function getSavedNotification(): ?Notification
    {
        $notification = parent::getSavedNotification();

        return $notification === null || $this->siteBeforeSave === null ? $notification : SiteNotice::onto($notification, $this->siteBeforeSave);
    }

    protected function afterSave(): void
    {
        $this->saveProductPhotosAfterSave();
        $this->rememberCatalogRevision();
        $this->savedJustNow = true;
    }

    /**
     * The form written as «Сохранить» writes it, staying on the page and without its notification, for a button that
     * changes the product past the form right after (decision of 2026-12-13): what was typed is kept, and the form is
     * read again afterwards (`fillFormAgain()`). A form that cannot be saved - a field refused, the card changed since
     * it was opened - throws as saving does; a save that stopped without a reason returns false.
     */
    public function saveBeforeChange(): bool
    {
        $this->savedJustNow = false;
        $this->save(shouldRedirect: false, shouldSendSavedNotification: false);

        return $this->savedJustNow;
    }

    /**
     * The form read from the books again after a button changed the product past it - configurations made or removed
     * included - and the page's revision with it, so the next save neither fails nor undoes the change.
     */
    public function fillFormAgain(): void
    {
        $this->fillForm();
        $this->rememberData();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('openCatalog')->label(__('Открыть на сайте'))->icon('heroicon-o-arrow-top-right-on-square')
                ->url(fn (): string => route('products.show', $this->record), true)
                // Only a page the site shows: one without a price or without units answers «not found» (decisions of
                // 2026-12-19 and 2026-12-23).
                ->visible(fn (): bool => $this->record->isShownOnSite()),
            ViewAction::make(),
            $this->productAiAssistantAction(),
            $this->getSaveFormAction()->formId('form')->keyBindings([]),
            // A sale is found at the top of the product's page (decision of 2026-12-08); the item itself is chosen in the form.
            ProductForm::followingStock(SaleAction::forProduct()),
            // A reminder for oneself (decision of 2026-12-12), a flag among the buttons: one more word would take the
            // row of buttons to a second line. A product marked already says so in the plate at the top of the form,
            // where the note is changed and the mark taken off; the mark is no field of the form, so nothing typed
            // in it is lost.
            ProductAttentionActions::mark()->iconButton()->tooltip(__('Отметить: ждёт решения'))
                ->visible(fn (): bool => $this->record->attention_at === null),
            // Two different buttons (operator, 2026-11-11): the card goes to sleep and comes back, or is deleted for good.
            ProductSaleActions::takeOff()->after(fn () => $this->saleChanged()),
            Action::make('putBackOnSale')->label(__('Вернуть в продажу'))->icon(Heroicon::OutlinedEye)->color('gray')
                ->visible(fn (): bool => ! $this->record->isOnSale())
                ->action(function (Action $action): void {
                    $action->successNotification(ProductSaleActions::putBack($this->record));
                    $this->saleChanged();
                    $action->success();
                }),
            ProductSaleActions::delete(DeleteAction::make()),
        ];
    }

    /** Units came to a sleeping product, and the notice's button woke it: the open form is told, as by the page's own button. */
    protected function productPutBack(Product $product): void
    {
        if ($product->is($this->record)) {
            $this->saleChanged();
        }
    }

    /** The button wrote past the open form: the form shows the new state and saving stays allowed. */
    private function saleChanged(): void
    {
        $this->record->refresh();
        $this->refreshFormData(['is_active', 'status']);
        $this->rememberCatalogRevision();
    }
}
