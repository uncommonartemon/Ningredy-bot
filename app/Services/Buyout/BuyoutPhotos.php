<?php

namespace App\Services\Buyout;

use App\Services\Products\ProductImageEncoder;
use App\Services\Support\ImageDecoder;
use App\Services\Support\WorkerMemory;
use GdImage;
use Illuminate\Cache\Limiters\LimiterTimeoutException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The pictures of a request. Each is drawn anew as a JPEG: what the camera wrote beside it - the place, the time, the
 * phone - does not reach the disk, and neither does anything hidden in the file. The disk is private and the names
 * cannot be guessed; only the admin shows them.
 */
final class BuyoutPhotos
{
    public const string DISK = 'buyout';

    public const int LONG_SIDE = 2400;

    private const int QUALITY = 85;

    public function __construct(private readonly ProductImageEncoder $encoder) {}

    public function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /** Whether the file is a picture of a size this server can open; read from its header, nothing is decoded. */
    public function isSafe(UploadedFile $file): bool
    {
        $size = @getimagesize($file->getRealPath());

        return $size !== false && $size[0] > 0 && $size[1] > 0 && $this->encoder->isSafeToDecode($size[0], $size[1]);
    }

    /**
     * Keeps every picture or none of them. Only a few requests at a time (config/buyout.php): nothing else bounds the
     * memory opened pictures take.
     *
     * @param  list<UploadedFile>  $files
     * @return list<string> their names on the disk
     *
     * @throws LimiterTimeoutException when no turn came
     */
    public function keep(array $files): array
    {
        return $files === [] ? [] : Cache::funnel('buyout-photos')
            ->limit((int) config('buyout.photos_at_once'))
            // Longer than php-fpm lets a request live: the turn of a worker that died comes back by itself.
            ->releaseAfter(120)
            ->block((int) config('buyout.photos_wait_seconds'))
            ->then(fn (): array => $this->drawn($files));
    }

    /**
     * @param  list<UploadedFile>  $files
     * @return list<string>
     */
    private function drawn(array $files): array
    {
        WorkerMemory::raise('512M');
        $names = [];
        try {
            foreach ($files as $file) {
                $name = Str::random(40).'.jpg';
                if (! $this->disk()->put($name, $this->jpeg($file))) {
                    throw new RuntimeException('A picture of a buyout request could not be written.');
                }
                $names[] = $name;
            }
        } catch (Throwable $exception) {
            $this->delete($names);

            throw $exception;
        }

        return $names;
    }

    /** @param  list<string>  $names */
    public function delete(array $names): void
    {
        if ($names !== []) {
            $this->disk()->delete($names);
        }
    }

    private function jpeg(UploadedFile $file): string
    {
        $image = ImageDecoder::fromString($file->getContent());
        if ($image === false) {
            throw new UnreadablePhoto;
        }
        $image = $this->smaller($image);
        // The turn is written in the metadata that is about to be lost, so the picture itself is turned.
        $image = $this->upright($image, $file);
        // JPEG has no transparency: what was clear becomes white, not black.
        $page = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($page, 0, 0, (int) imagecolorallocate($page, 255, 255, 255));
        imagecopy($page, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
        ob_start();
        imagejpeg($page, null, self::QUALITY);
        $bytes = (string) ob_get_clean();

        return $bytes !== '' ? $bytes : throw new RuntimeException('GD could not encode a picture of a buyout request.');
    }

    private function smaller(GdImage $image): GdImage
    {
        $ratio = self::LONG_SIDE / max(imagesx($image), imagesy($image));
        if ($ratio >= 1) {
            return $image;
        }
        $scaled = imagescale($image, max(1, (int) round(imagesx($image) * $ratio)), max(1, (int) round(imagesy($image) * $ratio)));

        return $scaled !== false ? $scaled : throw new RuntimeException('GD could not scale a picture of a buyout request.');
    }

    private function upright(GdImage $image, UploadedFile $file): GdImage
    {
        if (! function_exists('exif_read_data') || $file->getMimeType() !== 'image/jpeg') {
            return $image;
        }
        $exif = @exif_read_data($file->getRealPath());
        $turn = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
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
