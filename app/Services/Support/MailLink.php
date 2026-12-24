<?php

namespace App\Services\Support;

/**
 * An address as a `mailto:` link. A mail address may hold `?`, `&` and `%`, and in a link these begin fields of the
 * letter: written in bare, a stranger's address would add a hidden copy and a ready text to it.
 */
final class MailLink
{
    public static function to(string $address): string
    {
        // The last @ parts the name from the domain; one inside a quoted name is a letter like any other.
        return 'mailto:'.implode('@', array_map(rawurlencode(...), preg_split('/@(?=[^@]*$)/', $address) ?: [$address]));
    }
}
