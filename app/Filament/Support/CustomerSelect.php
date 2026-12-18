<?php

namespace App\Filament\Support;

use App\Models\Customer;
use Filament\Forms\Components\Select;

/**
 * A customer of the shop, picked by name, firm and contact. One definition for every form that names one: the sale form,
 * a sale's card, and whom a cart is for.
 */
final class CustomerSelect
{
    public static function make(): Select
    {
        return Select::make('customer_id')->label(__('Клиент магазина'))->searchable()
            ->options(fn (): array => Customer::query()->orderBy('name')->limit(500)->get()
                ->mapWithKeys(fn (Customer $customer): array => [$customer->id => implode(' · ', array_filter([$customer->name, $customer->company,
                    $customer->phone ?: $customer->email]))])->all());
    }
}
