<?php

namespace App\Filament\Resources\Carts\Pages;

use App\Filament\Resources\Carts\CartResource;
use App\Models\Cart;
use App\Services\Catalog\Carts;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\Paginator;

class ListCarts extends ListRecords
{
    protected static string $resource = CartResource::class;

    /** @var array{0: object, 1: array<int, array<string, mixed>>}|null the rows drawn and what is in their carts, counted once for all of them */
    private ?array $overview = null;

    public function getSubheading(): ?string
    {
        return __('Корзины со своим адресом: собранные магазином и корзины клиентов. Сумма — по ценам клиента, как на сайте.');
    }

    /**
     * A row's lines, pieces and sums. Counted for all the rows drawn at once (`Carts::overview()`): the queries do not
     * grow with the rows or their lines.
     *
     * @return array{lines: list<array<string, mixed>>, pieces: int, unpriced: int, totals: list<array{currency: string, sum: float}>}
     */
    public function overviewOf(Cart $cart): array
    {
        $records = $this->getTableRecords();
        if ($this->overview === null || $this->overview[0] !== $records) {
            $this->overview = [$records, app(Carts::class)->overview($records instanceof Paginator ? $records->items() : $records->all())];
        }

        return $this->overview[1][$cart->getKey()] ?? app(Carts::class)->overview([$cart])[$cart->getKey()];
    }
}
