<?php

namespace App\Exceptions;

use App\Models\CartItem;
use RuntimeException;

/**
 * What a cart refuses, whoever writes to it (decision of 2026-12-17): the storefront's buttons, the cart's own page, the
 * shop's forms and the chat. The reason is a word the storefront says in the visitor's language; the message is the
 * operator's, in the chat's language, as the chat shows every refusal of a model as it is.
 */
class CartRefused extends RuntimeException
{
    /**
     * @param  array<int|string, self>  $lines  for a change of several lines refused together: each refused line's own refusal, by the line's key
     */
    public function __construct(public readonly string $reason, string $message, public readonly ?int $left = null, public readonly array $lines = [])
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

    /**
     * Only an offer that can be bought is added: its product on sale, the configuration active, with a price (decision of
     * 2026-12-19) and not sold out.
     */
    public static function gone(): self
    {
        return new self('gone', __('Эта конфигурация сейчас не продаётся: товар снят с продажи, конфигурация выключена, без цены или распродана.'));
    }

    /** Where the stock is known, no more than there is can be asked for. */
    public static function stock(int $left): self
    {
        return new self('stock', __('В наличии только :left шт.', ['left' => $left]), $left);
    }

    /** A line taken away must be in the cart: the chat is told so instead of reporting a removal that did not happen. */
    public static function absent(): self
    {
        return new self('absent', __('Этой конфигурации в корзине нет.'));
    }

    /** Whom a cart is for cannot be taken away altogether: the shop's list finds a cart by them. */
    public static function forWhom(): self
    {
        return new self('for_whom', __('Скажите, для кого корзина: клиент магазина или пара слов.'));
    }

    /** A cart the shop puts together has something in it. */
    public static function nothing(): self
    {
        return new self('nothing', __('В корзине нет ни одной строки: товары, которые не продаются, в неё не входят.'));
    }

    /**
     * Several lines of one change refused together; nothing of the change was written.
     *
     * @param  array<int|string, self>  $refused  each refused line's own refusal, by the line's key
     */
    public static function lines(array $refused): self
    {
        return new self('lines', implode(' ', array_map(fn (self $line): string => $line->getMessage(), $refused)), null, $refused);
    }

    /**
     * The refusal as a form shows it: under the field of the line it is about - an offer that cannot be bought under the
     * offer, a quantity under the quantity - or under the field of whom the cart is for.
     *
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        if ($this->lines === []) {
            return [match ($this->reason) {
                'for_whom' => 'note',
                default => 'lines',
            } => [$this->getMessage()]];
        }
        $errors = [];
        foreach ($this->lines as $key => $line) {
            $errors["lines.{$key}.".($line->reason === 'gone' || $line->reason === 'twice' ? 'variant_id' : 'quantity')] = [$line->getMessage()];
        }

        return $errors;
    }
}
