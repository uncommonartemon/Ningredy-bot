<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A line of a list of corrections threw while it was being applied (`CatalogCorrections`). The whole list is one
 * transaction, so nothing of it is written; the message names the line, so whoever reads it knows where to look.
 */
class CorrectionFailedException extends RuntimeException
{
    public function __construct(public readonly string $list, public readonly string $correction, Throwable $previous)
    {
        parent::__construct('Строка '.$correction.' ('.$list.'): '.$previous->getMessage(), 0, $previous);
    }
}
