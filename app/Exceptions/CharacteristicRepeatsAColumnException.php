<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A characteristic that repeats a column of the shop's own - the condition, the colour, the brand - and says otherwise
 * than the column (decision of 2026-12-19, `RepeatedColumns`). Thrown when such a value would be saved, whoever saves
 * it; the paths that bring many values at once (an approved card, the form's proposals) leave such a value out before
 * writing, and the chat's tools show this message as it is.
 */
class CharacteristicRepeatsAColumnException extends RuntimeException {}
