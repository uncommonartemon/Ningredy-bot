<?php

namespace App\Filament\Support;

use Illuminate\Validation\ValidationException;

/**
 * A service refuses by a field's own name («quantity»), while the window of an action knows its fields by their full
 * path. A refusal passed through here is shown under the field it is about, not lost.
 */
final class ActionErrors
{
    /** The same refusal, named as the open action's window names its fields. */
    public static function under(mixed $livewire, ValidationException $exception): ValidationException
    {
        $path = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();

        return ValidationException::withMessages(collect($exception->errors())
            ->mapWithKeys(fn (array $messages, string $field): array => [$path.'.'.$field => $messages])->all());
    }
}
