<?php

namespace App\Services\Support;

/**
 * An address as a `mailto:` link. A mail address may hold `?`, `&` and `%`, and in a link these begin fields of the
 * letter: written in bare, a stranger's address would add a hidden copy and a ready text to it.
 */
final class MailLink
{
    /** A letter to nobody yet, with its words in it: the person's own mail program asks whom to send it to. */
    public static function letter(string $subject, string $body): string
    {
        return 'mailto:?subject='.rawurlencode($subject).'&body='.rawurlencode($body);
    }

    public static function to(string $address): string
    {
        // The last @ parts the name from the domain; one inside a quoted name is a letter like any other.
        return 'mailto:'.implode('@', array_map(rawurlencode(...), preg_split('/@(?=[^@]*$)/', $address) ?: [$address]));
    }
}
