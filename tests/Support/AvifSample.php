<?php

namespace Tests\Support;

/**
 * A real AVIF photograph for the tests: 32 by 16 pixels of one blue (40, 90, 140). It is kept
 * as bytes because not every PHP can write AVIF - the tests that read one must not depend on it.
 */
final class AvifSample
{
    public const int WIDTH = 32;

    public const int HEIGHT = 16;

    private const string BASE64 = 'AAAAIGZ0eXBhdmlmAAAAAGF2aWZtaWYxbWlhZk1BMUEAAADrbWV0YQAAAAAAAAAhaGRscgAAAAAAAAAAcGljdAAAAAAAAAAAAAAAAAAAAAAOcGl0bQAAAAAAAQAAAB5pbG9jAAAAAEQAAAEAAQAAAAEAAAETAAAAHAAAAChpaW5mAAAAAAABAAAAGmluZmUCAAAAAAEAAGF2MDFDb2xvcgAAAABqaXBycAAAAEtpcGNvAAAAFGlzcGUAAAAAAAAAIAAAABAAAAAQcGl4aQAAAAADCAgIAAAADGF2MUOBIAAAAAAAE2NvbHJuY2x4AAEADQAGgAAAABdpcG1hAAAAAAAAAAEAAQQBAoMEAAAAJG1kYXQSAAoFOBD/7BIyERTABBBBBAAAxUs0W1WHZg5s';

    public static function bytes(): string
    {
        return base64_decode(self::BASE64, true);
    }
}
