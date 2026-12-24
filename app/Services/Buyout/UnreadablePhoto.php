<?php

namespace App\Services\Buyout;

use RuntimeException;

/** A file that says it is a picture and cannot be opened as one: the visitor is asked for another. */
final class UnreadablePhoto extends RuntimeException {}
