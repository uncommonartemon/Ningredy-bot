<?php

namespace Tests\Unit;

use App\Services\Support\ImageDecoder;
use Tests\Support\AvifSample;
use Tests\TestCase;

class ImageDecoderTest extends TestCase
{
    public function test_formats_gd_reads_are_decoded_as_before(): void
    {
        foreach (['png' => 'imagepng', 'jpeg' => 'imagejpeg', 'webp' => 'imagewebp'] as $format => $write) {
            $image = ImageDecoder::fromString($this->written($write));

            $this->assertNotFalse($image, $format);
            $this->assertSame([20, 10], [imagesx($image), imagesy($image)], $format);
        }
    }

    public function test_what_is_not_a_picture_is_refused_without_an_error(): void
    {
        foreach (['', 'not an image', str_repeat("\0", 64), null, false, 42, substr(AvifSample::bytes(), 0, 40)] as $bytes) {
            $this->assertFalse(ImageDecoder::fromString($bytes));
        }
    }

    public function test_an_avif_file_is_recognised_by_its_own_first_box_and_nothing_else_is(): void
    {
        $this->assertTrue(ImageDecoder::isAvif(AvifSample::bytes()));
        $this->assertTrue(ImageDecoder::isAvif("\0\0\0\x1cftypavis\0\0\0\0avismsf1iso8"));
        // A HEIC photograph has the same kind of first box and another brand.
        $this->assertFalse(ImageDecoder::isAvif("\0\0\0\x18ftypheic\0\0\0\0mif1heic"));
        $this->assertFalse(ImageDecoder::isAvif($this->written('imagepng')));
        $this->assertFalse(ImageDecoder::isAvif($this->written('imagewebp')));
        $this->assertFalse(ImageDecoder::isAvif('ftyp'));
        $this->assertFalse(ImageDecoder::isAvif(''));
    }

    public function test_an_avif_photograph_is_decoded_whichever_way_this_php_can(): void
    {
        if (ImageDecoder::avifReader() === null) {
            $this->markTestSkipped('This PHP has neither GD with AVIF nor ImageMagick.');
        }
        $image = ImageDecoder::fromString(AvifSample::bytes());

        $this->assertNotFalse($image);
        $this->assertSame([AvifSample::WIDTH, AvifSample::HEIGHT], [imagesx($image), imagesy($image)]);
        $this->assertBlue(imagecolorsforindex($image, imagecolorat($image, 16, 8)));
    }

    public function test_image_magick_alone_turns_an_avif_photograph_into_one_gd_reads(): void
    {
        if (! extension_loaded('imagick') || \Imagick::queryFormats('AVIF') === []) {
            $this->markTestSkipped('ImageMagick with AVIF is not installed here.');
        }
        $png = ImageDecoder::avifThroughImageMagick(AvifSample::bytes());

        $this->assertNotNull($png);
        $this->assertSame('image/png', getimagesizefromstring($png)['mime']);
        $image = imagecreatefromstring($png);
        $this->assertSame([AvifSample::WIDTH, AvifSample::HEIGHT], [imagesx($image), imagesy($image)]);
        $this->assertBlue(imagecolorsforindex($image, imagecolorat($image, 16, 8)));
        $this->assertNull(ImageDecoder::avifThroughImageMagick('not an image'));
    }

    public function test_the_reader_named_is_one_that_exists(): void
    {
        $reader = ImageDecoder::avifReader();

        $this->assertContains($reader, ['gd', 'imagick', null]);
        if ($reader === 'gd') {
            $this->assertTrue(function_exists('imagecreatefromavif'));
        }
        if ($reader === 'imagick') {
            $this->assertTrue(extension_loaded('imagick'));
        }
    }

    /** The sample is one blue; a lossy codec may move a channel by a few steps. */
    private function assertBlue(array $colour): void
    {
        $this->assertEqualsWithDelta(40, $colour['red'], 6);
        $this->assertEqualsWithDelta(90, $colour['green'], 6);
        $this->assertEqualsWithDelta(140, $colour['blue'], 6);
    }

    private function written(string $write): string
    {
        $image = imagecreatetruecolor(20, 10);
        imagefill($image, 0, 0, imagecolorallocate($image, 40, 90, 140));
        ob_start();
        $write($image);

        return (string) ob_get_clean();
    }
}
