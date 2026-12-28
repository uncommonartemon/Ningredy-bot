<?php

namespace App\Services\Photos;

use Throwable;

/**
 * The colour profile a photo carries beside its pixels. GD reads the numbers, drops the profile and writes none, and a
 * browser takes a picture without one for sRGB: a photo in another space - Display P3 from a phone, Adobe RGB from a
 * camera - comes out of GD in other colours.
 *
 * A profile is judged by what it is and not by what it is called: «Display P3 Gamut with sRGB Transfer» names sRGB for its
 * curve alone, and «c2» is sRGB without saying it. What it is stands in three tags, the red, the green and the blue.
 *
 * Only the head of the file is read, a bounded piece of it, and no pixel is decoded. What cannot be told is taken for
 * another space: the original is never wrong.
 */
final class ColourProfile
{
    /**
     * As much of a profile as is read: the list of its tags, its description and its colours stand near the beginning, big
     * tables follow them. Colours that lie further are not looked for, and the profile is not taken for sRGB.
     */
    private const int PROFILE_BYTES = 16384;

    /** Where an AVIF file describes its picture: before the picture itself. */
    private const int AVIF_HEAD_BYTES = 65536;

    /** More pieces before the picture than any camera or editor writes. */
    private const int MOST_PIECES = 256;

    /** The red, the green and the blue of sRGB as a profile holds them: XYZ, adapted to the white D50. */
    private const array SRGB = [
        'rXYZ' => [0.4361, 0.2225, 0.0139],
        'gXYZ' => [0.3851, 0.7169, 0.0971],
        'bXYZ' => [0.1431, 0.0606, 0.7141],
    ];

    /** The white, the red, the green and the blue of sRGB as a PNG writes them out (cHRM): x and y, a hundred thousand to one. */
    private const array SRGB_WRITTEN_OUT = [31270, 32900, 64000, 33000, 30000, 60000, 15000, 6000];

    /** One over 2.2, the power a PNG writes for a curve like that of sRGB (gAMA), a hundred thousand to one. */
    private const int SRGB_POWER = 45455;

    /**
     * How far each of the nine numbers may lie from those. The sRGB profiles in use differ from them by 0.0002, which is
     * rounding; the nearest other spaces, those of old television, by 0.019, Display P3 by 0.09, Adobe RGB by 0.18.
     */
    private const float TOLERANCE = 0.005;

    /** Whether the colours of the picture change when its numbers are kept and its profile is not. */
    public static function isNotSrgb(string $file, int $type): bool
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return true;
        }
        try {
            $profile = match ($type) {
                IMAGETYPE_JPEG => self::ofJpeg($handle),
                IMAGETYPE_PNG => self::ofPng($handle),
                IMAGETYPE_WEBP => self::ofWebp($handle),
                IMAGETYPE_AVIF => self::ofAvif($handle),
                default => null,
            };

            return $profile !== null && ! self::isSrgb($profile);
        } catch (Throwable) {
            // A file is whatever was uploaded. One that cannot be read here keeps its original and breaks no page.
            return true;
        } finally {
            fclose($handle);
        }
    }

    /**
     * The beginning of the profile; null when there is none, an empty string when there is one that cannot be read. The
     * same is returned for every format.
     *
     * getimagesize() hands back only the first segment of each kind, and APP2 is not the profile's alone.
     *
     * @param  resource  $handle
     */
    private static function ofJpeg($handle): ?string
    {
        fseek($handle, 2);
        for ($piece = 0; $piece < self::MOST_PIECES; $piece++) {
            $marker = (string) fread($handle, 2);
            // A marker may be preceded by any number of 0xFF: the second of the two may be the one it begins with.
            if ($marker === "\xFF\xFF") {
                fseek($handle, -1, SEEK_CUR);

                continue;
            }
            // The picture itself begins (SOS), or this is not the head of a JPEG any more.
            if (strlen($marker) < 2 || $marker[0] !== "\xFF" || $marker === "\xFF\xDA" || $marker === "\xFF\xD9") {
                return null;
            }
            $length = self::number('n', (string) fread($handle, 2)) - 2;
            if ($length < 0) {
                return null;
            }
            $next = ftell($handle) + $length;
            // The name, then which part of the profile this is and of how many: the first holds the tags looked for.
            if ($marker === "\xFF\xE2" && $length > 14 && str_starts_with((string) fread($handle, 14), "ICC_PROFILE\0")) {
                return (string) fread($handle, min($length - 14, self::PROFILE_BYTES));
            }
            fseek($handle, $next);
        }

        return '';
    }

    /**
     * A PNG says its colours in one of four ways, and a browser believes them in this order: numbers of the primaries and
     * of the curve (cICP), a profile (iCCP), the word «sRGB» (sRGB), or the white, the three colours and the power of the
     * curve written out (cHRM, gAMA). All of them stand before the picture, in any order.
     *
     * @param  resource  $handle
     */
    private static function ofPng($handle): ?string
    {
        fseek($handle, 8);
        $profile = null;
        $named = false;
        $apart = false;
        for ($piece = 0; $piece < self::MOST_PIECES; $piece++) {
            $head = (string) fread($handle, 8);
            $name = substr($head, 4);
            if (strlen($head) < 8 || $name === 'IDAT' || $name === 'IEND') {
                // Written out, the colours count only where nothing said more: neither a profile nor the word.
                return $profile ?? ($apart && ! $named ? '' : null);
            }
            $length = self::number('N', $head);
            $next = ftell($handle) + $length + 4;
            if ($name === 'iCCP' && $length > 0) {
                // A name of the writer's own choice, a zero byte, the way of packing, the packed profile.
                $chunk = (string) fread($handle, min($length, self::PROFILE_BYTES));
                $profile = self::inflated(substr($chunk, (int) strpos($chunk, "\0") + 2));
            }
            // An empty chunk is a broken one, and says nothing that is believed.
            $said = in_array($name, ['cICP', 'sRGB', 'cHRM', 'gAMA'], true) && $length > 0 ? (string) fread($handle, min($length, 32)) : '';
            if ($name === 'cICP' && ! self::numbersSaySrgb(ord($said[0] ?? "\0"), ord($said[1] ?? "\0"))) {
                return '';
            }
            // One byte, how the colours are to be fitted, nought to three: a browser drops the word when it is anything else.
            $named = $named || ($name === 'sRGB' && $length === 1 && ord($said) <= 3);
            $apart = $apart || ($name === 'cHRM' && ! self::isNear($said, self::SRGB_WRITTEN_OUT))
                || ($name === 'gAMA' && ! self::isNear($said, [self::SRGB_POWER]));
            fseek($handle, $next);
        }

        return '';
    }

    /**
     * Whether the numbers a PNG wrote out, a hundred thousand to one, are these within half a hundredth.
     *
     * @param  list<int>  $expected
     */
    private static function isNear(string $written, array $expected): bool
    {
        foreach ($expected as $at => $number) {
            if (strlen($written) < 4 * $at + 4 || abs(self::number('N', substr($written, 4 * $at)) - $number) > 500) {
                return false;
            }
        }

        return true;
    }

    /**
     * BT.709 primaries, which are those of sRGB, and the curve of sRGB itself; 2 is «not said». The curve of television
     * (1, 6) is not that of sRGB: a browser draws such a picture a little darker than its copy.
     */
    private static function numbersSaySrgb(int $primaries, int $curve): bool
    {
        return in_array($primaries, [1, 2], true) && in_array($curve, [2, 13], true);
    }

    /** @param  resource  $handle */
    private static function ofWebp($handle): ?string
    {
        // Only the extended head can announce a profile, and the profile then stands right after it.
        $head = (string) fread($handle, 38);
        if (substr($head, 12, 4) !== 'VP8X' || (ord($head[20] ?? "\0") & 0x20) === 0) {
            return null;
        }
        $length = self::number('V', substr($head, 34));

        return substr($head, 30, 4) === 'ICCP' && $length > 0 ? (string) fread($handle, min($length, self::PROFILE_BYTES)) : '';
    }

    /**
     * AVIF says its colours in a `colr` box: a profile, or the numbers of the primaries and of the transfer curve.
     *
     * @param  resource  $handle
     */
    private static function ofAvif($handle): ?string
    {
        $inside = (string) fread($handle, self::AVIF_HEAD_BYTES);
        foreach (['meta', 'iprp', 'ipco'] as $name) {
            $inside = self::avifBoxes($inside, $name)[0] ?? '';
            // The version and flags stand before the boxes of this one.
            $inside = $name === 'meta' ? substr($inside, 4) : $inside;
        }
        $profile = null;
        foreach (self::avifBoxes($inside, 'colr') as $colours) {
            $kind = substr($colours, 0, 4);
            if ($kind === 'prof' || $kind === 'rICC') {
                return substr($colours, 4, self::PROFILE_BYTES);
            }
            if ($kind === 'nclx' && ! self::numbersSaySrgb(self::number('n', substr($colours, 4)), self::number('n', substr($colours, 6)))) {
                $profile = '';
            }
        }

        return $profile;
    }

    /** @return list<string> what the boxes of this name hold, as far as the bytes go */
    private static function avifBoxes(string $bytes, string $name): array
    {
        $found = [];
        for ($at = 0; $at + 8 <= strlen($bytes); $at += $size) {
            $size = self::number('N', substr($bytes, $at));
            // Nought is «to the end»; one is a longer size, which nothing that describes a picture needs.
            $size = $size === 0 ? strlen($bytes) - $at : $size;
            if ($size < 8) {
                break;
            }
            if (substr($bytes, $at + 4, 4) === $name) {
                $found[] = substr($bytes, $at + 8, $size - 8);
            }
        }

        return $found;
    }

    /** The beginning of what was packed, a little at a time: a few bytes can unpack into very many. */
    private static function inflated(string $packed): string
    {
        $inflate = function_exists('inflate_init') ? inflate_init(ZLIB_ENCODING_DEFLATE) : false;
        $profile = '';
        foreach ($inflate === false ? [] : str_split($packed, 256) as $part) {
            $more = @inflate_add($inflate, $part);
            if ($more === false) {
                break;
            }
            $profile .= $more;
            if (strlen($profile) >= self::PROFILE_BYTES) {
                break;
            }
        }

        return $profile;
    }

    /**
     * Whether the profile describes sRGB. One without the three colours - of tables, of greys, of CMYK, cut short - does not.
     *
     * The curve is not compared: a plain 2.2 over the primaries of sRGB differs too little to keep a photo from its copies.
     * Only a linear one is another matter, and a space that keeps its numbers shifted, which its name alone tells.
     */
    private static function isSrgb(string $profile): bool
    {
        // The space of the picture's numbers, then the one they are translated into.
        if (substr($profile, 16, 8) !== 'RGB XYZ ') {
            return false;
        }
        foreach (self::SRGB as $tag => $expected) {
            $colour = self::tag($profile, $tag);
            if (strlen($colour) < 20 || ! str_starts_with($colour, 'XYZ ')) {
                return false;
            }
            foreach ($expected as $at => $number) {
                // Sixteen bits after the point. One below nought, which sRGB has not, reads as a huge one and is refused too.
                if (abs(self::number('N', substr($colour, 8 + 4 * $at)) / 65536 - $number) > self::TOLERANCE) {
                    return false;
                }
            }
        }

        // «esRGB» and «e-sRGB» have the primaries of sRGB and other numbers for the same colours.
        return preg_match('/linear|(?<![a-z])e-?sRGB/i', self::description($profile)) !== 1
            && ! self::isLinear(self::tag($profile, 'rTRC'));
    }

    /** Whether the curve is a straight line. The three are alike in such a profile, so one is asked; none read says nothing. */
    private static function isLinear(string $curve): bool
    {
        if (str_starts_with($curve, 'para')) {
            // The power stands first in every kind of formula.
            return strlen($curve) >= 16 && abs(self::number('N', substr($curve, 12)) / 65536 - 1) < 0.01;
        }
        if (! str_starts_with($curve, 'curv') || strlen($curve) < 12) {
            return false;
        }
        $points = self::number('N', substr($curve, 8));
        if ($points === 0 || $points === 2) {
            return true;
        }
        if ($points === 1) {
            return abs(self::number('n', substr($curve, 12)) / 256 - 1) < 0.01;
        }
        // Halfway a straight line gives a half, the curve of sRGB a fifth. A point that was not read gives nought.
        $middle = intdiv($points, 2);

        return abs(self::number('n', substr($curve, 12 + 2 * $middle)) / 65535 - $middle / ($points - 1)) < 0.1;
    }

    /** The name a profile gives itself; empty when it cannot be read. */
    private static function description(string $profile): string
    {
        $text = self::tag($profile, 'desc');

        return trim(match (substr($text, 0, 4)) {
            'desc' => substr($text, 12, self::number('N', substr($text, 8))),
            // Several languages; the first is enough. Two bytes a letter, and the names looked for are Latin.
            'mluc' => str_replace("\0", '', substr($text, self::number('N', substr($text, 24)), self::number('N', substr($text, 20)))),
            default => '',
        }, "\0 ");
    }

    /** What the profile holds under this name, as far as it was read; empty when there is no such tag. */
    private static function tag(string $profile, string $name): string
    {
        // 128 bytes of head, the number of tags, then the tags: a name, where it lies and how long it is.
        for ($tag = 0; $tag < min(self::number('N', substr($profile, 128)), 100); $tag++) {
            $entry = substr($profile, 132 + 12 * $tag, 12);
            if (str_starts_with($entry, $name)) {
                return substr($profile, self::number('N', substr($entry, 4)), self::number('N', substr($entry, 8)));
            }
        }

        return '';
    }

    /** The number the bytes begin with, in the format of unpack(); 0 when they are too few. */
    private static function number(string $format, string $bytes): int
    {
        return strlen($bytes) >= ($format === 'n' ? 2 : 4) ? unpack($format, $bytes)[1] : 0;
    }
}
