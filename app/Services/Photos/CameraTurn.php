<?php

namespace App\Services\Photos;

use GdImage;

/**
 * The turn a camera writes beside a JPEG instead of turning the picture. A picture drawn anew loses what is written
 * beside it, so the picture itself has to be turned.
 */
final class CameraTurn
{
    /** The turn as EXIF numbers it, 1 to 8; 1, no turn, when nothing is written or it cannot be read here. */
    public static function of(string $file): int
    {
        if (! function_exists('exif_read_data') || @exif_imagetype($file) !== IMAGETYPE_JPEG) {
            return 1;
        }
        $exif = @exif_read_data($file);
        $turn = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        return $turn >= 1 && $turn <= 8 ? $turn : 1;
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
