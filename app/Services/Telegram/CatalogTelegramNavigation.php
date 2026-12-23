<?php

namespace App\Services\Telegram;

use App\Models\AppSetting;
use App\Models\Product;

/** Free navigation to native CRUD forms; never starts AI or signs a user in. */
final class CatalogTelegramNavigation
{
    public function catalog(): ?array
    {
        $base = $this->baseUrl();
        $rows = [[['text' => '📥 Загрузить товар в Telegram', 'callback_data' => 'product:create']]];
        if ($base === null) {
            return ['inline_keyboard' => $rows];
        }

        return ['inline_keyboard' => [...$rows,
            [['text' => '➕ Создать товар вручную', 'url' => $base.'/admin/products/create']],
            [['text' => '✏️ Товары, цены и остатки', 'url' => $base.'/admin/products']],
            [['text' => '⚙️ Категории и стартовые характеристики', 'url' => $base.'/admin/categories']],
        ]];
    }

    public function product(Product $product): ?array
    {
        $base = $this->baseUrl();
        // Two different ways out (operator, 2026-11-11): to sleep and back, or deleted for good.
        $rows = [[['text' => '✏️ Изменить в Telegram', 'callback_data' => 'product:tgedit:'.$product->id]],
            [$product->isOnSale()
                ? ['text' => '💤 Снять с продажи', 'callback_data' => 'product:sleep:'.$product->id]
                : ['text' => '✅ Вернуть в продажу', 'callback_data' => 'product:wake:'.$product->id]],
            [['text' => '🗑 Удалить товар', 'callback_data' => 'product:remove:'.$product->id]]];
        if ($base !== null) {
            $rows[] = [['text' => '🛠 Открыть в Filament', 'url' => $base.'/admin/products/'.$product->getRouteKey().'/edit']];
        }

        return ['inline_keyboard' => $rows];
    }

    /** What the operator hears after the card went to sleep or came back. */
    public function saleNote(Product $product): string
    {
        if (! $product->isOnSale()) {
            return "💤 Товар #{$product->id} «{$product->title}» снят с продажи: на сайте его нет. "
                .'Карточка, фото и характеристики сохранены — когда такой товар появится снова, верните его кнопкой ниже.';
        }
        $inStock = (int) $product->variants()->sum('quantity');
        $reason = $product->notShownReason();
        // Without units the cure alone does not bring it to the site, unless it is a preorder or shown without units on
        // purpose (decision of 2026-12-23).
        $appears = $reason === null || $product->cureShowsIt($reason) ? 'и он появится' : 'и он появится, когда будет в наличии';
        // Back on sale is not yet on the site for a product without a price (decision of 2026-12-19), nor for one
        // whose configuration with a price is switched off, nor for one without units (decision of 2026-12-23): each is
        // told its own cure.
        $notShown = match ($reason) {
            Product::NO_PRICE => ' Цены у него нет, поэтому на сайте он не показывается: назовите цену — '.$appears.'.',
            Product::PRICED_VARIANT_INACTIVE => ' Его конфигурация с ценой выключена, поэтому на сайте он не показывается: включите её («Активен» в данных конфигурации) — '.$appears.'.',
            Product::SOLD_OUT => $inStock > 0
                ? ' На сайте он не показывается: конфигурация, в которой есть штуки, выключена, без цены или в ней указано «Нет в наличии».'
                : ' На сайте он появится сам, когда придут штуки.',
            default => '',
        };
        $stock = match (true) {
            $inStock > 0 => " В наличии: {$inStock} шт.",
            // The price was asked a sentence before: only how many came is left to ask.
            $reason === Product::NO_PRICE => ' В наличии 0 шт. — напишите, сколько штук пришло.',
            default => ' В наличии 0 шт. — напишите, сколько штук пришло и цену, если она изменилась.',
        };

        return "✅ Товар #{$product->id} «{$product->title}» снова в продаже.".$notShown.$stock;
    }

    private function baseUrl(): ?string
    {
        $base = rtrim((string) AppSetting::valueFor(AppSetting::TELEGRAM_PROXY_URL,
            (string) config('services.telegram.proxy_url')), '/');
        $parts = parse_url($base);
        if (! filter_var($base, FILTER_VALIDATE_URL) || ! is_array($parts)
            || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        return $base;
    }
}
