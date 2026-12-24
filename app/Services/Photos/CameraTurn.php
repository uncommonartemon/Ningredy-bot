<?php

namespace App\Services\Photos;

use GdImage;
use Throwable;

/**
 * The turn a camera writes beside a picture instead of turning the picture. A picture drawn anew loses what is written
 * beside it, so the picture itself has to be turned.
 *
 * A JPEG carries the note in EXIF. A PNG may carry the same in a chunk of its own (eXIf), and a browser obeys it there
 * too. In a WebP a browser does not, so none is read from it.
 */
final class CameraTurn
{
    /** The turn as EXIF numbers it, 1 to 8; 1, no turn, when nothing is written or it cannot be read here. */
    public static function of(string $file): int
    {
        try {
            $turn = self::ofPng($file) ?? self::ofJpeg($file);
        } catch (Throwable) {
            return 1;
        }

        return $turn >= 1 && $turn <= 8 ? $turn : 1;
    }

    private static function ofJpeg(string $file): int
    {
        if (! function_exists('exif_read_data') || @exif_imagetype($file) !== IMAGETYPE_JPEG) {
            return 1;
        }
        $exif = @exif_read_data($file);

        return is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
    }

    /** The turn a PNG says before its picture; null when the file is no PNG. */
    private static function ofPng(string $file): ?int
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            if (fread($handle, 8) !== "\x89PNG\r\n\x1A\n") {
                return null;
            }
            // More chunks before the picture than any writer makes.
            for ($piece = 0; $piece < 256; $piece++) {
                $head = (string) fread($handle, 8);
                $name = substr($head, 4);
                if (strlen($head) < 8 || $name === 'IDAT' || $name === 'IEND') {
                    return 1;
                }
                $length = unpack('N', $head)[1];
                if ($name === 'eXIf') {
                    return $length > 0 ? self::written((string) fread($handle, min($length, 4096))) : 1;
                }
                fseek($handle, $length + 4, SEEK_CUR);
            }

            return 1;
        } finally {
            fclose($handle);
        }
    }

    /**
     * The turn in what a TIFF file begins with, which is what EXIF is: the order of bytes, where the first list stands,
     * then the list, twelve bytes an entry. The turn is entry 0x0112, a short number.
     */
    private static function written(string $exif): int
    {
        $order = substr($exif, 0, 2);
        if ($order !== 'MM' && $order !== 'II') {
            return 1;
        }
        [$short, $long] = $order === 'MM' ? ['n', 'N'] : ['v', 'V'];
        $list = strlen($exif) >= 8 ? unpack($long, $exif, 4)[1] : PHP_INT_MAX;
        $entries = strlen($exif) >= $list + 2 ? unpack($short, $exif, $list)[1] : 0;
        for ($entry = 0; $entry < $entries && strlen($exif) >= $list + 14 + 12 * $entry; $entry++) {
            if (unpack($short, $exif, $list + 2 + 12 * $entry)[1] === 0x0112) {
                return unpack($short, $exif, $list + 10 + 12 * $entry)[1];
            }
        }

        return 1;
    }

    /** Whether the picture is seen with its stored width as its height. */
    public static function swapsSides(int $turn): bool
    {
        return $turn >= 5;
    }

    /** Whether applied() draws a second picture of the same size: GD turns into a new one and both are held meanwhile. */
    public static function drawsAnew(int $turn): bool
    {
        return in_array($turn, [3, 5, 6, 7, 8], true);
    }

    public static function applied(GdImage $image, int $turn): GdImage
    {
        if (in_array($turn, [2, 4, 5, 7], true)) {
            imageflip($image, $turn === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }
        // Counter-clockwise, as GD turns; 5 and 7 are mirrored first and turned after.
        $angle = match ($turn) {
            3 => 180, 5, 8 => 90, 6, 7 => 270, default => 0,
        };
        $turned = $angle === 0 ? $image : imagerotate($image, $angle, 0);

        return $turned !== false ? $turned : $image;
    }
}
