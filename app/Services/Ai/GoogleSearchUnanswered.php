<?php

namespace App\Services\Ai;

/**
 * One query brought nothing, and the service works: Gemini answered without running a search, or no link it named would
 * open. The agent asks with other words; the request is not taken off Google for it (decision of 2026-12-22). When it
 * happens again and again in one answer, it is what `GoogleSearchUnavailable` says: there is no search to be had.
 */
class GoogleSearchUnanswered extends GoogleSearchUnavailable
{
    /** @param  bool  $searched  whether Google was searched: the same links would come back on a second ask */
    public function __construct(string $cause, public readonly bool $searched = false)
    {
        parent::__construct($cause);
    }
}
