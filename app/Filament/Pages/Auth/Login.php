<?php

namespace App\Filament\Pages\Auth;

use App\Services\Support\VisitorNetwork;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

class Login extends BaseLogin
{
    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('name')
            ->label(__('Логин'))
            ->required()
            ->autocomplete('username')
            ->autofocus();
    }

    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        return [
            'name' => $data['name'],
            'password' => $data['password'],
        ];
    }

    /** The package counts attempts by the bare address (WithRateLimiting); here as every limit of the shop does. */
    protected function getRateLimitKey($method, $component = null): string
    {
        return 'livewire-rate-limiter:'.sha1(($component ?? static::class).'|'.$method.'|'.VisitorNetwork::of(request()));
    }

    protected function throwFailureValidationException(): never
    {
        throw ValidationException::withMessages([
            'data.name' => __('Неверный логин или пароль.'),
        ]);
    }
}
