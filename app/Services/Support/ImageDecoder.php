<?php

namespace App\Services\Support;

use GdImage;
use Imagick;
use Throwable;

/**
 * Turns the bytes of a photograph into a GD image, on any build of PHP (decision of 2026-12-02).
 *
 * GD decodes everything the pipeline accepts where PHP was built with AVIF, as the Windows
 * builds are. A Linux distribution's PHP may come without it - Ubuntu's does - and there every
 * AVIF photograph a shop serves was lost at this one call, silently: the size is still read,
 * because PHP measures AVIF by itself, and then the decode returns false. Such a frame goes
 * through ImageMagick once, to PNG, and GD takes it from there.
 */
final class ImageDecoder
{
    /** The image, or false when these are not the bytes of a picture this machine can read. */
    public static function fromString(mixed $bytes): GdImage|false
    {
        if (! is_string($bytes) || $bytes === '') {
            return false;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image !== false || ! self::isAvif($bytes)) {
            return $image;
        }
        $png = self::avifThroughImageMagick($bytes);

        return $png === null ? false : @imagecreatefromstring($png);
    }

    /** Whether an AVIF photograph can be decoded here at all, and by what. */
    public static function avifReader(): ?string
    {
        if (function_exists('imagecreatefromavif') && (gd_info()['AVIF Support'] ?? false)) {
            return 'gd';
        }

        return self::imageMagickReadsAvif() ? 'imagick' : null;
    }

    /** An AVIF file names itself in its first box: "ftyp" and the brand avif (a still) or avis (a sequence). */
    public static function isAvif(string $bytes): bool
    {
        if (strlen($bytes) < 16 || substr($bytes, 4, 4) !== 'ftyp') {
            return false;
        }
        $length = unpack('N', substr($bytes, 0, 4))[1];
        $brands = substr($bytes, 8, max(8, min($length, 256) - 8));

        return str_contains($brands, 'avif') || str_contains($brands, 'avis');
    }

    /** The first frame as PNG bytes, or null when ImageMagick is absent or cannot read the file. */
    public static function avifThroughImageMagick(string $bytes): ?string
    {
        if (! self::imageMagickReadsAvif()) {
            return null;
        }
        try {
            $picture = new Imagick;
            $picture->readImageBlob($bytes);
            $picture->setFirstIterator();
            $frame = $picture->getImage();
            $frame->setImageFormat('png');
            // The PNG lives for one call; it is not worth the time a tight compression takes.
            $frame->setOption('png:compression-level', '1');
            $png = $frame->getImageBlob();
            $frame->clear();
            $picture->clear();

            return $png === '' ? null : $png;
        } catch (Throwable) {
            return null;
        }
    }

    private static function imageMagickReadsAvif(): bool
    {
        static $reads;

        return $reads ??= extension_loaded('imagick') && Imagick::queryFormats('AVIF') !== [];
    }
}
