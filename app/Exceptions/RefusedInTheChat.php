<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * What a tool of the chat does not do as it was asked, with what the answer needs: the tool tells it as `problems`, and
 * nothing is written. Thrown inside a recorded operation it leaves the operation failed, not done, so the same words are
 * tried again once the reason is gone.
 */
class RefusedInTheChat extends RuntimeException
{
    /** @param  list<array<string, mixed>>  $problems  each with its `reason` and a `hint`: what to say or do now */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode(' ', array_column($problems, 'hint')));
    }

    /** @param  array<string, mixed>  $facts */
    public static function because(string $reason, string $hint, array $facts = []): self
    {
        return new self([['reason' => $reason, ...$facts, 'hint' => $hint]]);
    }
}
