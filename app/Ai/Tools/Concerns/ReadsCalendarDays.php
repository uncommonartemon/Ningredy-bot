<?php

namespace App\Ai\Tools\Concerns;

use App\Exceptions\RefusedInTheChat;
use Illuminate\Support\Carbon;
use Laravel\Ai\Tools\Request;

/** The period a question about the books names: `from` and `until`, whole days, either of which may be left out. */
trait ReadsCalendarDays
{
    /** @return array{0: ?Carbon, 1: ?Carbon} */
    private static function days(Request $request): array
    {
        $days = [self::day($request->string('from')->toString()), self::day($request->string('until')->toString())];

        // A period named backwards is the same period, as on the page of the books.
        return $days[0] !== null && $days[1] !== null && $days[0]->gt($days[1]) ? array_reverse($days) : $days;
    }

    /** A day as YYYY-MM-DD, or none; anything else would be read as some other day without a word. */
    private static function day(string $said): ?Carbon
    {
        $said = trim($said);
        if ($said === '') {
            return null;
        }
        $day = Carbon::canBeCreatedFromFormat($said, '!Y-m-d') ? Carbon::createFromFormat('!Y-m-d', $said) : null;

        return $day?->toDateString() === $said ? $day
            : throw RefusedInTheChat::because('wrong_day', 'This is no day of the calendar. Give it as YYYY-MM-DD; when the person\'s words do not tell which, ask.', ['day' => $said]);
    }
}
