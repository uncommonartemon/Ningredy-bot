<?php

namespace App\Exceptions;

use App\Models\CartItem;
use RuntimeException;

/**
 * What a cart refuses, whoever writes to it (decision of 2026-12-17): the storefront's buttons, the cart's own page and
 * the chat's database tool. The reason is a word the storefront says in the visitor's language; the message is the
 * operator's, in the chat's language, as the chat shows every refusal of a model as it is.
 */
class CartRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly ?int $left = null)
    {
        parent::__construct($message);
    }

    /** A line holds one to ninety-nine pieces. */
    public static function quantity(): self
    {
        return new self('quantity', __('В строке корзины от 1 до :most штук.', ['most' => CartItem::MOST]));
    }

    /** A cart holds at most fifty lines. */
    public static function full(): self
    {
        return new self('full', __('В корзине не больше :lines разных позиций.', ['lines' => CartItem::LINES]));
    }

    /** One configuration is one line: a second line of it raises the quantity of the first instead. */
    public static function twice(): self
    {
        return new self('twice', __('Эта конфигурация уже есть в корзине: измените количество в её строке.'));
    }

    /** Only an offer that can be bought is added: its product on sale, the configuration active and not sold out. */
    public static function gone(): self
    {
        return new self('gone', __('Эта конфигурация сейчас не продаётся: товар снят с продажи, конфигурация выключена или распродана.'));
    }

    /** Where the stock is known, no more than there is can be asked for. */
    public static function stock(int $left): self
    {
        return new self('stock', __('В наличии только :left шт.', ['left' => $left]), $left);
    }
}
