<?php

namespace App\Exceptions;

use App\Models\ProductVariant;
use App\Services\Products\ProductCondition;
use RuntimeException;

/**
 * One SKU or one EAN in one condition belongs to one product (decision of 2026-12-13). A product may offer the same
 * model in several configurations - the same code, another price - but another product holding that code in that
 * condition is a second card of the same thing. Thrown when a configuration would be saved into that place; the
 * message names the product that holds the code, so whoever reads it knows where to look.
 *
 * A runtime error on purpose: every path that writes a configuration shows its message as it is - the approval of a
 * card in the chat and in the list of drafts, the chat's database tool - and none of them shows a database refusal.
 */
class CodeHeldByAnotherProductException extends RuntimeException
{
    public function __construct(public readonly string $field, public readonly ProductVariant $holder)
    {
        parent::__construct(self::describe($field, $holder));
    }

    /** «SKU X в состоянии «Б/у» уже у товара #12 «…»…» - also said under the field of a form, before anything is saved. */
    public static function describe(string $field, ProductVariant $holder): string
    {
        return __(':kind :code в состоянии «:condition» уже у товара #:product «:title»: один код в одном состоянии принадлежит одному товару. Исправьте код или откройте товар #:product.', [
            'kind' => $field === 'gtin' ? 'EAN' : 'SKU',
            'code' => (string) $holder->getAttribute($field),
            'condition' => ProductCondition::options()[$holder->condition] ?? (string) $holder->condition,
            'product' => $holder->product_id,
            'title' => (string) $holder->product?->title,
        ]);
    }
}
