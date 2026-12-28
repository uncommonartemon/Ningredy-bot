<?php

namespace App\Services\Photos;

use App\Services\Products\ProductImageEncoder;
use App\Services\Support\ImageDecoder;
use App\Services\Support\WorkerMemory;
use FilesystemIterator;
use GdImage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Small copies of the products' photos (decision of 2026-12-24). A card, a thumbnail or a cart's row is a tenth of the
 * stored photo's area, and a phone loaded and decoded the whole of it for each.
 *
 * The way is that of Drupal's image styles and their `itok` token: the page names an address where the copy will lie,
 * the first request for it finds no file, reaches the application and has the copy drawn there, and from then on the web
 * server gives it as any other file. The token here is the stamp of the original: a replaced photo has a new address,
 * so a copy may be kept by a browser for ever, and an address whose stamp is not the current one draws nothing. That
 * bounds what a stranger can make the server write: the photos times the widths.
 *
 * A copy is never worse than its photo (decision of 2026-12-24). A photo too large to be drawn here, or in colours other
 * than sRGB, which a copy would lose, has no copies: that is decided where the address is given, from the head of the
 * file. And a copy that comes out no lighter than its photo is the photo's own bytes. So «480» in an address or a `srcset`
 * is the width that was asked for, and the file may be wider; it is never heavier.
 *
 * Every small picture of the storefront takes its address here.
 */
final class SmallPhotos
{
    /** The widths there are, in pixels, the smallest first. */
    public const array WIDTHS = [480, 960];

    /** Where the copies lie on the public disk. Nothing outside it is ever written or deleted here. */
    public const string FOLDER = 'small';

    private const string DISK = 'public';

    private const string ORIGINALS = 'products/';

    private const array EXTENSIONS = ['webp', 'jpg', 'jpeg', 'png', 'avif'];

    private const int QUALITY = 82;

    /** Part of the stamp: raise it when copies are to be drawn another way, or browsers keep the old ones. */
    private const int DRAWING = 2;

    /** The memory a copy may be drawn in. */
    private const string MEMORY = '512M';

    /** A copy being written; after an hour, one whose writer died. */
    private const string UNFINISHED = '.part';

    /** @var array<string, bool> whether the photo keeps its colours in a copy, by its path and stamp */
    private array $keepsColours = [];

    /** @param  string  $memory  what a copy may be drawn in, where the server lets the limit be raised to it */
    public function __construct(private readonly ProductImageEncoder $encoder, private readonly string $memory = self::MEMORY) {}

    /** The address of the photo's copy of this width, or null when there is none and the original is to be shown. */
    public function address(?string $disk, ?string $path, int $width): ?string
    {
        $photo = $this->photo($disk, $path);

        return $photo !== null && $this->has($photo, $width) ? $this->addressOf($photo, $width) : null;
    }

    /**
     * The photo in every width there is, the original last: what a `srcset` is made of. Empty when it has no copy.
     *
     * @return list<array{url: string, width: int}>
     */
    public function set(?string $disk, ?string $path): array
    {
        $photo = $this->photo($disk, $path);
        $set = [];
        foreach ($photo === null ? [] : self::WIDTHS as $width) {
            if ($this->has($photo, $width)) {
                $set[] = ['url' => $this->addressOf($photo, $width), 'width' => $width];
            }
        }

        return $set === [] ? [] : [...$set, ['url' => '/storage/'.self::encoded($photo['path']), 'width' => $photo['width']]];
    }

    /**
     * The file of the copy asked for, drawn now unless it is there; null when this is not an address given today.
     *
     * @throws UndrawablePhoto when the address is right and the photo cannot be read
     * @throws RuntimeException when the copy cannot be drawn or written for another reason
     */
    public function file(string $width, string $stamp, string $path): ?string
    {
        $photo = $this->asked($width, $stamp, $path);
        if ($photo === null) {
            return null;
        }
        $copy = $this->copyPath($photo, (int) $width);
        if (! $this->disk()->exists($copy)) {
            $this->write($copy, $this->drawn($photo, (int) $width));
        }

        return $this->disk()->path($copy);
    }

    /**
     * Draws the copies the photo lacks and says how many there were.
     *
     * @throws UndrawablePhoto when the photo cannot be read
     * @throws RuntimeException when a copy cannot be drawn or written for another reason
     */
    public function make(?string $disk, ?string $path): int
    {
        $photo = $this->photo($disk, $path);
        $made = 0;
        foreach ($photo === null ? [] : self::WIDTHS as $width) {
            $copy = $this->copyPath($photo, $width);
            if ($this->has($photo, $width) && ! $this->disk()->exists($copy)) {
                $this->write($copy, $this->drawn($photo, $width));
                $made++;
            }
        }

        return $made;
    }

    /** Deletes every copy no page names any more and says how many there were. A copy deleted too much is drawn again. */
    public function prune(): int
    {
        $root = $this->disk()->path(self::FOLDER);
        if (! is_dir($root)) {
            return 0;
        }
        $deleted = 0;
        // Links are not followed: what they lead to is not in the folder.
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($entries as $entry) {
            if ($entry->isLink()) {
                continue;
            }
            if ($entry->isDir()) {
                // Only an empty one goes: rmdir refuses the others.
                @rmdir($entry->getPathname());

                continue;
            }
            if (! $this->isWanted(str_replace('\\', '/', substr($entry->getPathname(), strlen($root) + 1)), $entry->getPathname())
                && @unlink($entry->getPathname())) {
                $deleted++;
            }
        }

        return $deleted;
    }

    private function isWanted(string $copy, string $file): bool
    {
        if (str_ends_with($copy, self::UNFINISHED)) {
            return (int) @filemtime($file) > time() - 3600;
        }
        [$width, $stamp, $path] = [...explode('/', $copy, 3), '', ''];

        return $this->asked($width, $stamp, $path) !== null;
    }

    /** @return array{path: string, file: string, width: int, height: int, type: int, turn: int, stamp: string}|null */
    private function asked(string $width, string $stamp, string $path): ?array
    {
        // As text: «0480» is not the address of a copy, though it is the same number.
        if (! in_array($width, array_map(strval(...), self::WIDTHS), true)) {
            return null;
        }
        $photo = $this->photo(self::DISK, $path);

        return $photo !== null && $photo['path'] === $path && $photo['stamp'] === $stamp && $this->has($photo, (int) $width) ? $photo : null;
    }

    /**
     * What is known of a stored photo from its file, nothing decoded; null when it is not one this server can redraw
     * as it looks, or it is no wider than the smallest copy.
     *
     * @return array{path: string, file: string, width: int, height: int, type: int, turn: int, stamp: string}|null
     */
    private function photo(?string $disk, ?string $path): ?array
    {
        if ($disk !== self::DISK || $path === null) {
            return null;
        }
        $path = str_replace('\\', '/', $path);
        if (! self::isPhotoPath($path)) {
            return null;
        }
        $file = $this->disk()->path($path);
        // A worker lives longer than a photo: PHP remembers what it last knew of a file.
        clearstatcache(true, $file);
        $size = is_file($file) ? @getimagesize($file) : false;
        if ($size === false || $size[0] < 1 || $size[1] < 1 || ! self::redraws($size[2])) {
            return null;
        }
        $turn = CameraTurn::of($file);
        if (! $this->isDrawable($size[0], $size[1], CameraTurn::drawsAnew($turn))) {
            return null;
        }
        [$width, $height] = CameraTurn::swapsSides($turn) ? [$size[1], $size[0]] : [$size[0], $size[1]];
        $stamp = substr(hash('sha256', implode('-', [self::DRAWING, filemtime($file), filesize($file)])), 0, 12);
        // The one question that opens the file once more is asked last, and once for a photo shown twice on a page.
        if ($width <= self::WIDTHS[0] || ! ($this->keepsColours[$path.'/'.$stamp] ??= ! ColourProfile::isNotSrgb($file, $size[2]))) {
            return null;
        }

        return ['path' => $path, 'file' => $file, 'width' => $width, 'height' => $height, 'type' => $size[2], 'turn' => $turn, 'stamp' => $stamp];
    }

    /**
     * Whether a picture of this size can be drawn here: the one judgement, for the address and for the drawing. It is
     * asked in one process and drawn in another, so it comes from the settings and not from what happens to be free: an
     * address given must not be refused a moment later. What the request itself holds is within the encoder's reserve;
     * taken off once more, it would leave a server that fixes its limit at 128M no copy of any photo.
     *
     * A photo that is turned is held twice while it turns, and running out of memory is no error a request can catch
     * and answer with the original: so it is counted as two.
     */
    private function isDrawable(int $width, int $height, bool $twice): bool
    {
        return $this->encoder->isSafeToDecode($width, $height)
            && $this->encoder->fitsWithin(WorkerMemory::reachable($this->memory), $width * ($twice ? 2 : 1), $height);
    }

    private static function isPhotoPath(string $path): bool
    {
        return str_starts_with($path, self::ORIGINALS)
            // A colon is a drive or a hidden stream on Windows.
            && preg_match('/[\x00-\x1f\x7f:]/', $path) === 0
            && array_intersect(['', '.', '..'], explode('/', $path)) === []
            && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
    }

    /** Whether this build of PHP reads and writes pictures of the type. */
    private static function redraws(int $type): bool
    {
        if (! function_exists('imagetypes')) {
            return false;
        }

        return match ($type) {
            IMAGETYPE_WEBP => (imagetypes() & IMG_WEBP) !== 0,
            IMAGETYPE_PNG => (imagetypes() & IMG_PNG) !== 0,
            // Without EXIF a photo a phone took on its side would be drawn lying.
            IMAGETYPE_JPEG => (imagetypes() & IMG_JPG) !== 0 && function_exists('exif_read_data'),
            IMAGETYPE_AVIF => (imagetypes() & IMG_AVIF) !== 0,
            default => false,
        };
    }

    /** @param  array{width: int}  $photo */
    private function has(array $photo, int $width): bool
    {
        return in_array($width, self::WIDTHS, true) && $photo['width'] > $width;
    }

    /** @param  array{path: string, stamp: string}  $photo */
    private function copyPath(array $photo, int $width): string
    {
        return self::FOLDER.'/'.$width.'/'.$photo['stamp'].'/'.$photo['path'];
    }

    /** @param  array{path: string, stamp: string}  $photo */
    private function addressOf(array $photo, int $width): string
    {
        return '/storage/'.self::encoded($this->copyPath($photo, $width));
    }

    /** A space or a comma in a name would end the address inside a `srcset`. */
    public static function encoded(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $path)));
    }

    /** @param  array{file: string, width: int, height: int, type: int, turn: int}  $photo */
    private function drawn(array $photo, int $width): string
    {
        // That it fits was asked in photo(), for the address and for this alike.
        WorkerMemory::raise($this->memory);
        $original = @file_get_contents($photo['file']);
        $image = ImageDecoder::fromString($original);
        if ($image === false) {
            throw new UndrawablePhoto('A product photo could not be read.');
        }
        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        $image = CameraTurn::applied($image, $photo['turn']);
        $small = imagecreatetruecolor($width, max(1, (int) round($width * imagesy($image) / imagesx($image))));
        // The clear parts are copied as they are, not laid over black.
        imagealphablending($small, false);
        imagesavealpha($small, true);
        // Every pixel is the mean of all it covers. imagescale() reads a few of them, and thin lines and letters break up.
        imagecopyresampled($small, $image, 0, 0, 0, 0, imagesx($small), imagesy($small), imagesx($image), imagesy($image));

        $copy = $this->encodedAs($photo['type'], $small);

        // Few colours packed tightly - a screenshot, a diagram - grow when they are blended: nobody is sent more than before.
        return strlen($copy) < strlen($original) ? $copy : $original;
    }

    private function encodedAs(int $type, GdImage $image): string
    {
        ob_start();
        try {
            $done = match ($type) {
                IMAGETYPE_WEBP => imagewebp($image, null, self::QUALITY),
                IMAGETYPE_JPEG => imagejpeg($image, null, self::QUALITY),
                IMAGETYPE_PNG => imagepng($image),
                IMAGETYPE_AVIF => imageavif($image),
                default => false,
            };
        } finally {
            $bytes = (string) ob_get_clean();
        }

        return $done && $bytes !== '' ? $bytes : throw new RuntimeException('A small copy of a product photo could not be encoded.');
    }

    /** Whole or not at all: the web server must never give half a picture. */
    private function write(string $copy, string $bytes): void
    {
        $unfinished = dirname($copy).'/'.Str::random(20).self::UNFINISHED;
        if (! $this->disk()->put($unfinished, $bytes)) {
            throw new RuntimeException('A small copy of a product photo could not be written.');
        }
        if (! @rename($this->disk()->path($unfinished), $this->disk()->path($copy))) {
            $this->disk()->delete($unfinished);
            // Windows does not rename onto a file that is there: somebody drew the same copy meanwhile, and it stays.
            clearstatcache();
            if (! $this->disk()->exists($copy)) {
                throw new RuntimeException('A small copy of a product photo could not be put in its place.');
            }
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }
}
