<?php

namespace App\Services\Ai;

use RuntimeException;
use Throwable;

/**
 * Gemini could not run a Google search: an error, an exhausted quota, an
 * empty answer or links that would not open. The message is the real cause.
 * StreamingProductResearch answers it by asking the same question again with
 * OpenAI's own web search; the usage already spent travels with it, so the
 * tokens of the abandoned attempt still count in the search's budget.
 */
class GoogleSearchUnavailable extends RuntimeException
{
    /** @var array<string, int>|null */
    public ?array $spentUsage = null;

    public function __construct(string $cause, ?Throwable $previous = null)
    {
        parent::__construct($cause, 0, $previous);
    }

    /** @param array<string, int>|null $usage */
    public function spending(?array $usage): self
    {
        $this->spentUsage = $usage;

        return $this;
    }
}
