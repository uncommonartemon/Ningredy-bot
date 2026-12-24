<?php

namespace App\Services\Photos;

use RuntimeException;

/** A stored photo whose head is sound and whose picture cannot be read: no copy of it can be drawn, today or tomorrow. */
final class UndrawablePhoto extends RuntimeException {}
