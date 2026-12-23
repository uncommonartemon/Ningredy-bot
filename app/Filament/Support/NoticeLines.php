<?php

namespace App\Filament\Support;

/**
 * Several things said in one notification, each on its line. Filament reads the body as HTML: a line break is a space
 * there, and «< 5 ms» loses its beginning, so the lines are escaped and joined with a tag.
 */
final class NoticeLines
{
    /** @param  array<array-key, string|null>  $lines  plain text; what is empty is left out */
    public static function body(array $lines): ?string
    {
        return implode('<br>', array_map(e(...), array_filter($lines, filled(...)))) ?: null;
    }
}
