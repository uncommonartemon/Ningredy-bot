<?php

namespace App\Jobs;

use App\Models\BuyoutRequest;
use App\Services\Buyout\BuyoutProgress;
use App\Services\Buyout\SellerAnswer;

/**
 * One message to every operator when a seller agrees, declines or withdraws on the page of a request (decision of
 * 2026-12-24): the number, what happened and the price, as they were at that moment. The seller's own words stay in the
 * admin, and the link of the page is not in the message: a chat keeps it for good.
 */
class TellOfSellerAnswer extends TellOfBuyoutRequest
{
    public function __construct(int $requestId, public string $answer, public ?float $price, public bool $saidWhy = false, public bool $isHere = false)
    {
        parent::__construct($requestId);
    }

    protected function text(BuyoutRequest $request): string
    {
        $price = $this->price === null ? null : BuyoutProgress::crowns($this->price);

        return implode("\n", array_filter([
            match ($this->answer) {
                SellerAnswer::AGREE => '✅ '.$request->number.': продавец согласен с ценой',
                SellerAnswer::DECLINE => '❌ '.$request->number.': продавец отказался от цены',
                default => '↩️ '.$request->number.': продавец отозвал заявку',
            },
            $price === null ? null : 'Наша цена: '.$price,
            $this->saidWhy ? 'Оставил причину: она в заявке.' : null,
            $this->isHere ? 'Техника у нас'.($this->answer === SellerAnswer::DECLINE ? ': её надо вернуть.' : '.') : null,
            self::inTheAdmin($request),
        ]));
    }
}
