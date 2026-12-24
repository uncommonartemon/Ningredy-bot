<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\ProductCardPayload;
use App\Services\Photos\ColourProfile;
use App\Services\Photos\SmallPhotos;
use App\Services\Products\ProductImageEncoder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Small copies of the products' photos (decision of 2026-12-24): drawn on the first request where the web server then
 * finds them, never more of them than photos times widths, never in the way of a photo that has none, and never worse than
 * the photo itself: not heavier, and not in other colours.
 */
class SmallPhotosTest extends TestCase
{
    use RefreshDatabase;

    /** The red, the green and the blue of each space as profiles hold them, adapted to D50. */
    private const array PRIMARIES = [
        'sRGB' => [[0.4361, 0.2225, 0.0139], [0.3851, 0.7169, 0.0971], [0.1431, 0.0606, 0.7141]],
        'Display P3' => [[0.5151, 0.2412, -0.0011], [0.2920, 0.6922, 0.0419], [0.1571, 0.0666, 0.7841]],
        'Adobe RGB' => [[0.6097, 0.3111, 0.0195], [0.2053, 0.6257, 0.0609], [0.1492, 0.0632, 0.7446]],
        'ProPhoto' => [[0.7977, 0.2880, 0.0], [0.1352, 0.7119, 0.0], [0.0313, 0.0001, 0.8249]],
        'Rec. 2020' => [[0.6735, 0.2790, -0.0019], [0.1657, 0.6753, 0.0300], [0.1250, 0.0456, 0.7969]],
        'television' => [[0.4163, 0.2217, 0.0136], [0.3932, 0.7033, 0.0913], [0.1547, 0.0750, 0.7199]],
    ];

    private const string PHOTO = 'products/1/photo.webp';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Queue::fake();
    }

    public function test_the_first_request_draws_the_copy_where_the_web_server_looks_for_it(): void
    {
        $this->store(self::PHOTO, 1200, 900);
        $address = $this->address(self::PHOTO, 480);
        $this->assertMatchesRegularExpression('~^/storage/small/480/[0-9a-f]{12}/products/1/photo\.webp$~', $address);
        $this->assertSame([], $this->copies());

        $answer = $this->get($address)->assertOk()->assertHeader('Content-Type', 'image/webp');
        foreach (['public', 'max-age=31536000', 'immutable'] as $word) {
            $this->assertStringContainsString($word, $answer->headers->get('Cache-Control'));
        }

        // The disk is what /storage shows: the address without it is the file.
        $file = substr($address, strlen('/storage/'));
        $this->assertSame([$file], $this->copies());
        $this->assertSame([480, 360, IMAGETYPE_WEBP], array_slice(getimagesize(Storage::disk('public')->path($file)), 0, 3));

        // Asked once more before the web server knows of it, it is given as it lies, not drawn again.
        Storage::disk('public')->put($file, 'as it lies');
        $this->assertSame('as it lies', $this->get($address)->assertOk()->streamedContent());
    }

    public function test_the_answer_starts_no_session_and_sets_no_cookie(): void
    {
        $this->store(self::PHOTO, 1200, 900);
        foreach ([$this->address(self::PHOTO, 480) => 200, '/storage/small/480/wrong/'.self::PHOTO => 404] as $address => $status) {
            $answer = $this->get($address)->assertStatus($status);
            $this->assertSame([], $answer->headers->getCookies());
            $this->assertFalse(app()->resolved(StartSession::class));
        }
    }

    /** The web server gives a copy that is there with the same headers, and asks the application for one that is not. */
    public function test_the_web_server_keeps_a_copy_for_good_and_hands_a_missing_one_on(): void
    {
        $server = (string) file_get_contents(base_path('deploy/nginx/ningredy.conf'));
        $this->assertSame(1, preg_match('~location /storage/small/ \{([^}]*)\}~', $server, $block));
        $this->assertStringContainsString('add_header Cache-Control "public, max-age=31536000, immutable";', $block[1]);
        $this->assertStringContainsString('try_files $uri /index.php?$query_string;', $block[1]);
    }

    public function test_a_copy_keeps_the_format_and_the_clear_parts_of_its_original(): void
    {
        foreach (['png' => IMAGETYPE_PNG, 'webp' => IMAGETYPE_WEBP] as $extension => $type) {
            $this->store("products/1/clear.{$extension}", 1000, 500, clear: true);
            $address = $this->address("products/1/clear.{$extension}", 480);
            $this->get($address)->assertOk();
            $file = Storage::disk('public')->path(substr($address, strlen('/storage/')));
            $this->assertSame([480, 240, $type], array_slice(getimagesize($file), 0, 3));
            $image = imagecreatefromstring(file_get_contents($file));
            $this->assertSame(127, imagecolorsforindex($image, imagecolorat($image, 5, 5))['alpha'], $extension);
            $this->assertSame(0, imagecolorsforindex($image, imagecolorat($image, 240, 120))['alpha'], $extension);
        }
    }

    /** A phone writes the turn beside the picture, and a copy carries nothing beside it. */
    public function test_a_photo_taken_on_its_side_stands_upright_in_its_copy(): void
    {
        if (! function_exists('exif_read_data')) {
            $this->markTestSkipped('Without EXIF a JPEG has no small copies.');
        }
        $this->store('products/1/side.jpg', 1200, 600);
        $disk = Storage::disk('public');
        // «Turn it right by a quarter», as a camera writes it: the marker, its length, one entry of the first directory.
        $exif = "Exif\0\0MM\0\x2A\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0";
        $disk->put('products/1/side.jpg', substr_replace($disk->get('products/1/side.jpg'), "\xFF\xE1".pack('n', strlen($exif) + 2).$exif, 2, 0));

        $set = app(SmallPhotos::class)->set('public', 'products/1/side.jpg');
        $this->assertSame([480, 600], array_column($set, 'width'));
        $this->get($set[0]['url'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame([480, 960], array_slice(getimagesize($disk->path(substr($set[0]['url'], strlen('/storage/')))), 0, 2));

        // A PNG says the same in a chunk of its own, in either order of bytes, and a browser obeys it.
        foreach (["MM\0\x2A\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0", "II\x2A\0\x08\0\0\0\x01\0\x12\x01\x03\0\x01\0\0\0\x06\0\0\0\0\0\0\0"] as $at => $written) {
            $this->store("products/1/side{$at}.png", 1200, 600);
            $disk->put("products/1/side{$at}.png", substr_replace($disk->get("products/1/side{$at}.png"), pack('N', strlen($written)).'eXIf'.$written.pack('N', crc32('eXIf'.$written)), 33, 0));
            $set = app(SmallPhotos::class)->set('public', "products/1/side{$at}.png");
            $this->assertSame([480, 600], array_column($set, 'width'));
            $this->get($set[0]['url'])->assertOk()->assertHeader('Content-Type', 'image/png');
            $this->assertSame([480, 960], array_slice(getimagesize($disk->path(substr($set[0]['url'], strlen('/storage/')))), 0, 2));
        }
        // A chunk that says nothing, or is cut short, turns nothing.
        foreach (['', 'MM', "MM\0\x2A\0\0\0\x08\0\x09"] as $written) {
            $disk->put('products/1/side0.png', substr_replace($disk->get('products/1/side1.png'), pack('N', strlen($written)).'eXIf'.$written.pack('N', crc32('eXIf'.$written)), 33, 12 + 26));
            app()->forgetScopedInstances();
            $this->assertSame([480, 960, 1200], array_column(app(SmallPhotos::class)->set('public', 'products/1/side0.png'), 'width'), bin2hex($written));
        }
    }

    public function test_a_name_with_spaces_and_commas_has_an_address_a_set_of_widths_can_carry(): void
    {
        $this->store('products/1/a, b & č.webp', 700, 700);
        $set = app(SmallPhotos::class)->set('public', 'products/1/a, b & č.webp');
        foreach ($set as $photo) {
            $this->assertDoesNotMatchRegularExpression('/[\s,]/', $photo['url']);
        }
        $this->get($set[0]['url'])->assertOk();
        $this->assertStringEndsWith('/products/1/a, b & č.webp', $this->copies()[0]);
    }

    public function test_an_address_nobody_was_given_is_refused_and_writes_nothing(): void
    {
        $this->store(self::PHOTO, 1200, 900);
        $this->store('products/1/narrow.webp', 480, 480);
        $this->store('drafts/1/photo.webp', 1200, 900);
        $this->store('products/1/moving.gif', 1200, 900);
        Storage::disk('public')->put('products/1/notes.webp', 'not a picture');
        $stamp = explode('/', $this->address(self::PHOTO, 480))[4];
        // The guesses below are refused for what they name, not for a stamp counted another way.
        $this->assertSame($this->address(self::PHOTO, 480), '/storage/small/'.$this->guess(480, self::PHOTO));
        $before = Storage::disk('public')->allFiles();

        foreach ([
            'an unknown width' => "481/{$stamp}/products/1/photo.webp",
            'a width written another way' => "0480/{$stamp}/products/1/photo.webp",
            'a wrong stamp' => '480/000000000000/products/1/photo.webp',
            'no stamp' => '480/products/1/photo.webp',
            'a foreign folder' => $this->guess(480, 'drafts/1/photo.webp'),
            'a way up' => "480/{$stamp}/products/../products/1/photo.webp",
            'a way up, sealed' => "480/{$stamp}/products/%2e%2e/products/1/photo.webp",
            'a doubled slash' => "480/{$stamp}/products//1/photo.webp",
            'a backslash' => "480/{$stamp}/products%5C1%5Cphoto.webp",
            'a zero byte' => "480/{$stamp}/products/1/photo.webp%00.webp",
            'a missing original' => "480/{$stamp}/products/1/gone.webp",
            'another kind of file' => $this->guess(480, 'products/1/moving.gif'),
            'a file that is no picture' => $this->guess(480, 'products/1/notes.webp'),
            'an original not wider' => $this->guess(480, 'products/1/narrow.webp'),
        ] as $case => $address) {
            $answer = $this->get('/storage/small/'.$address);
            $this->assertSame(404, $answer->getStatusCode(), $case);
            $this->assertStringNotContainsString('data-page', (string) $answer->getContent(), $case);
            $this->assertSame($before, Storage::disk('public')->allFiles(), $case);
        }
    }

    public function test_a_replaced_photo_has_a_new_address_and_the_old_one_draws_nothing(): void
    {
        $this->store(self::PHOTO, 1200, 900);
        $old = $this->address(self::PHOTO, 480);
        $this->store(self::PHOTO, 1000, 1000);
        $new = $this->address(self::PHOTO, 480);

        $this->assertNotSame($old, $new);
        $this->get($old)->assertNotFound();
        $this->assertSame([], $this->copies());
        $this->get($new)->assertOk();
        $this->assertSame([480, 480], array_slice(getimagesize(Storage::disk('public')->path($this->copies()[0])), 0, 2));
    }

    /** Its head is whole, so its size is known, and the rest of it is not there. */
    public function test_a_photo_that_cannot_be_drawn_is_shown_as_it_is(): void
    {
        $this->store('products/1/broken.png', 1200, 900);
        Storage::disk('public')->put('products/1/broken.png', substr(Storage::disk('public')->get('products/1/broken.png'), 0, 60));

        $answer = $this->get($this->address('products/1/broken.png', 480))->assertStatus(302);
        $this->assertSame('/storage/products/1/broken.png', $answer->headers->get('Location'));
        $this->assertStringContainsString('no-store', $answer->headers->get('Cache-Control'));
        $this->assertSame([], $this->copies());
    }

    /** Its size is written in its head, so nothing is decoded to know it: a phone's 48 megapixels are within 8 MB. */
    public function test_a_photo_too_large_to_be_drawn_is_offered_in_no_small_copy(): void
    {
        $product = $this->product('Large');
        $path = $this->photo($product, 'large.png', 1200);
        $bytes = Storage::disk('public')->get($path);
        // The ceiling as it is, and a ceiling raised over what the memory holds.
        foreach ([[8000, 6000, 40_000_000], [12000, 10000, 200_000_000]] as [$width, $height, $ceiling]) {
            config(['product-images.decode_pixel_ceiling' => $ceiling]);
            Storage::disk('public')->put($path, substr_replace($bytes, pack('NN', $width, $height), 16, 8));
            $this->assertShownAsItIs($product, $path);
        }

        // The largest that is still drawn keeps its copies.
        Storage::disk('public')->put($path, substr_replace($bytes, pack('NN', 8000, 5000), 16, 8));
        $this->assertSame([480, 960, 8000], array_column(app(SmallPhotos::class)->set('public', $path), 'width'));
    }

    /**
     * A server may fix the limit where no copy can raise it. An ordinary photo is drawn there, so it is offered there: the
     * address and the drawing ask one question, and what the request holds is counted once.
     */
    public function test_a_server_that_fixes_its_memory_low_offers_every_copy_it_can_draw(): void
    {
        $this->store('products/1/photo.png', 1200, 900);
        $disk = Storage::disk('public');
        $bytes = $disk->get('products/1/photo.png');
        foreach ([
            '128M' => ['1200x900' => true, '1600x1600' => true, '4000x3000' => true, '8000x5000' => false],
            '192M' => ['1200x900' => true, '1600x1600' => true, '4000x3000' => true, '8000x5000' => false],
            '512M' => ['1200x900' => true, '1600x1600' => true, '4000x3000' => true, '8000x5000' => true],
        ] as $memory => $sizes) {
            // The memory a copy may be drawn in stands for the limit that cannot be passed.
            $photos = new SmallPhotos(app(ProductImageEncoder::class), $memory);
            foreach ($sizes as $size => $offered) {
                [$width, $height] = array_map(intval(...), explode('x', $size));
                $disk->put('products/1/photo.png', substr_replace($bytes, pack('NN', $width, $height), 16, 8));
                $this->assertSame($offered ? [480, 960, $width] : [], array_column($photos->set('public', 'products/1/photo.png'), 'width'), "{$memory}, {$size}");
            }
        }

        // And what is offered is drawn.
        $this->store(self::PHOTO, 1600, 1600);
        $photos = new SmallPhotos(app(ProductImageEncoder::class), '128M');
        [$width, $stamp, $path] = explode('/', substr((string) $photos->address('public', self::PHOTO, 480), strlen('/storage/small/')), 3);
        $this->assertSame([480, 480], array_slice(getimagesize((string) $photos->file($width, $stamp, $path)), 0, 2));
    }

    /**
     * GD turns a picture into a second one of the same size, and for that moment both are held. Running out of memory
     * ends the request with nothing to show, so a photo that will be turned is counted as two before its address is given.
     */
    public function test_a_photo_that_is_turned_needs_room_for_two_pictures(): void
    {
        if (! function_exists('exif_read_data')) {
            $this->markTestSkipped('Without EXIF a JPEG has no small copies.');
        }
        $this->store('products/1/side.jpg', 1200, 600);
        $disk = Storage::disk('public');
        $bytes = $disk->get('products/1/side.jpg');
        // The size of a phone's photo, where a JPEG says its size: the marker, a length, a precision, the height, the width.
        $upright = substr_replace($bytes, pack('nn', 3024, 4032), strpos($bytes, "\xFF\xC0") + 5, 4);
        $exif = "Exif\0\0MM\0\x2A\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0";
        $turned = substr_replace($upright, "\xFF\xE1".pack('n', strlen($exif) + 2).$exif, 2, 0);

        foreach (['128M' => [[480, 960, 4032], []], '192M' => [[480, 960, 4032], [480, 960, 3024]]] as $memory => [$asItIs, $onItsSide]) {
            foreach ([[$upright, $asItIs], [$turned, $onItsSide]] as [$photo, $widths]) {
                $disk->put('products/1/side.jpg', $photo);
                $photos = new SmallPhotos(app(ProductImageEncoder::class), $memory);
                $this->assertSame($widths, array_column($photos->set('public', 'products/1/side.jpg'), 'width'), $memory);
            }
        }
    }

    /**
     * Few colours packed tightly grow when a smaller picture blends them. «480» stays the width that was asked for, and the
     * file under that address is then wider: not being heavier comes before not being wider.
     */
    public function test_a_copy_that_would_be_heavier_than_its_photo_is_the_photo_itself(): void
    {
        $path = 'products/1/diagram.png';
        $disk = Storage::disk('public');
        $disk->put($path, $this->diagram());
        $this->assertSame([480, 960, 1000], array_column(app(SmallPhotos::class)->set('public', $path), 'width'));

        foreach (SmallPhotos::WIDTHS as $width) {
            $address = $this->address($path, $width);
            $this->get($address)->assertOk()->assertHeader('Content-Type', 'image/png');
            $this->assertSame($disk->get($path), $disk->get(substr($address, strlen('/storage/'))), (string) $width);
        }

        // Such a copy is a copy like the others: the daily command leaves it, and clears it when the photo is replaced.
        $this->artisan('catalog:small-photos')->assertSuccessful();
        $this->assertCount(2, $this->copies());
        $this->store($path, 1200, 900);
        $this->artisan('catalog:small-photos')->assertSuccessful();
        $this->assertSame([], $this->copies());
    }

    /** GD keeps the numbers and drops the profile that says which colours they are. */
    public function test_a_photo_in_other_colours_than_srgb_is_offered_in_no_small_copy(): void
    {
        $product = $this->product('Colours');
        foreach (['jpg', 'png', 'webp'] as $extension) {
            $path = $this->photo($product, "photo.{$extension}", 1200);
            $bytes = Storage::disk('public')->get($path);
            foreach ([['Adobe RGB (1998)', 'Adobe RGB', false], ['Display P3', 'Display P3', false], ['esRGB', 'sRGB', false],
                ['Linear sRGB', 'sRGB', false], ['', null, false], ['sRGB IEC61966-2.1', 'sRGB', true], ['sRGB built-in', 'sRGB', true],
                ['c2', 'sRGB', true], ['Display P3 Gamut with sRGB Transfer', 'Display P3', false]] as [$name, $primaries, $drawn]) {
                foreach (['desc', 'mluc'] as $kind) {
                    Storage::disk('public')->put($path, $this->withProfile($bytes, $extension, $this->profile($name, $kind, $primaries)));
                    $this->assertNotFalse(@imagecreatefromstring(Storage::disk('public')->get($path)));
                    // Another photo is another request: two of one size, written within a second, have one stamp.
                    app()->forgetScopedInstances();
                    $this->assertSame($drawn ? [480, 960, 1200] : [], array_column(app(SmallPhotos::class)->set('public', $path), 'width'), "{$extension}, {$name}, {$kind}");
                }
            }
            Storage::disk('public')->put($path, $this->withProfile($bytes, $extension, $this->profile('Display P3', 'mluc', 'Display P3')));
            $this->assertShownAsItIs($product, $path);
            $product->media()->delete();
        }
    }

    /**
     * A PNG may say its colours without a profile: by numbers (cICP), or with the white, the three colours and the power of
     * the curve written out (cHRM, gAMA). A browser believes them, and a copy would carry none of them.
     */
    public function test_a_png_says_its_colours_without_a_profile_too(): void
    {
        $this->store('products/1/photo.png', 1200, 900);
        $disk = Storage::disk('public');
        $bytes = $disk->get('products/1/photo.png');
        $chunk = fn (string $name, string $data): string => pack('N', strlen($data)).$name.$data.pack('N', crc32($name.$data));
        $srgb = $chunk('cHRM', pack('N8', 31270, 32900, 64000, 33000, 30000, 60000, 15000, 6000));
        $wide = $chunk('cHRM', pack('N8', 31270, 32900, 68000, 32000, 26500, 69000, 15000, 6000));
        $power = $chunk('gAMA', pack('N', 45455));
        foreach ([
            'numbers of sRGB' => [$chunk('cICP', "\x01\x0D\x00\x01"), true],
            'numbers of Display P3' => [$chunk('cICP', "\x0C\x0D\x00\x01"), false],
            'numbers of Rec. 2020' => [$chunk('cICP', "\x09\x10\x00\x01"), false],
            'numbers of Display P3 behind the word sRGB' => [$chunk('sRGB', "\0").$chunk('cICP', "\x0C\x0D\x00\x01"), false],
            'sRGB written out' => [$power.$srgb, true],
            'wide colours written out' => [$power.$wide, false],
            'wide colours and no power' => [$wide, false],
            'a straight curve' => [$chunk('gAMA', pack('N', 100000)), false],
            // The word outweighs what is written out beside it.
            'the word sRGB' => [$chunk('sRGB', "\0").$power.$wide, true],
            'a chunk cut short' => [substr($chunk('cHRM', pack('N8', 31270, 32900, 64000, 33000, 30000, 60000, 15000, 6000)), 0, 20), false],
            // A browser draws the curve of television a little darker than that of sRGB.
            'numbers with the curve of television' => [$chunk('cICP', "\x01\x01\x00\x01"), false],
            // A broken chunk is read as one that says nothing believed, and breaks no page.
            'empty numbers' => [$chunk('cICP', ''), false],
            'an empty power' => [$chunk('gAMA', ''), false],
            'empty colours' => [$chunk('cHRM', ''), false],
            'a word sRGB a browser drops' => [$chunk('sRGB', "\x09").$power.$wide, false],
            'an empty word sRGB' => [$chunk('sRGB', '').$power.$wide, false],
        ] as $case => [$said, $drawn]) {
            // Right behind the head of the file (the signature and IHDR), before the picture.
            $disk->put('products/1/photo.png', substr_replace($bytes, $said, 33, 0));
            app()->forgetScopedInstances();
            $this->assertSame($drawn ? [480, 960, 1200] : [], array_column(app(SmallPhotos::class)->set('public', 'products/1/photo.png'), 'width'), $case);
        }
    }

    /** Chromium names a wide space by its curve, «… with sRGB Transfer», and a small profile of sRGB need not name it at all. */
    public function test_a_profile_is_judged_by_its_primaries_and_not_by_its_name(): void
    {
        $this->store('products/1/photo.jpg', 1200, 900);
        $disk = Storage::disk('public');
        $bytes = $disk->get('products/1/photo.jpg');
        $curve = fn (int ...$points): string => "curv\0\0\0\0".pack('Nn*', count($points), ...$points);
        $sampled = fn (float $power): string => $curve(...array_map(fn (int $at): int => (int) round(65535 * ($at / 1023) ** $power), range(0, 1023)));
        $srgb = $this->profile('sRGB IEC61966-2.1', 'desc', 'sRGB');
        foreach ([
            'sRGB by its name and its primaries' => [$srgb, true],
            'sRGB under another name' => [$this->profile('Office monitor', 'desc', 'sRGB'), true],
            'sRGB without a name' => [$this->profile('', 'mluc', 'sRGB'), true],
            'Display P3 with the curve of sRGB' => [$this->profile('Display P3 Gamut with sRGB Transfer', 'mluc', 'Display P3'), false],
            'Adobe RGB with the curve of sRGB' => [$this->profile('AdobeRGB Gamut with sRGB Transfer', 'mluc', 'Adobe RGB'), false],
            'Rec. 2020 with the curve of sRGB' => [$this->profile('Rec2020 Gamut with sRGB Transfer', 'mluc', 'Rec. 2020'), false],
            'Adobe RGB' => [$this->profile('Adobe RGB (1998)', 'desc', 'Adobe RGB'), false],
            'ProPhoto called sRGB' => [$this->profile('sRGB', 'desc', 'ProPhoto'), false],
            'the nearest space there is' => [$this->profile('sRGB', 'desc', 'television'), false],
            'no colours, only the name' => [$this->profile('sRGB IEC61966-2.1', 'desc'), false],
            'cut short before the last colour' => [substr($srgb, 0, -8), false],
            'colours further than is read' => [$this->profile(str_repeat('sRGB ', 4000), 'desc', 'sRGB'), false],
            'greys' => [substr_replace($srgb, 'GRAY', 16, 4), false],
            'translated through Lab' => [substr_replace($srgb, 'Lab ', 20, 4), false],
            'a few bytes that are no profile' => ['sRGB', false],
            'a power of 2.2' => [$this->profile('Monitor', 'desc', 'sRGB', $curve(0x0233)), true],
            'a sampled curve' => [$this->profile('Monitor', 'desc', 'sRGB', $sampled(2.2)), true],
            'the formula of sRGB' => [$this->profile('Monitor', 'desc', 'sRGB', "para\0\0\0\0\0\3\0\0".pack('N5', 0x26666, 0xF2A7, 0xD59, 0x13D0, 0xA5B)), true],
            'linear by an empty curve' => [$this->profile('Scene', 'desc', 'sRGB', $curve()), false],
            'linear by a power of one' => [$this->profile('Scene', 'desc', 'sRGB', $curve(0x0100)), false],
            'linear by its two ends' => [$this->profile('Scene', 'desc', 'sRGB', $curve(0, 65535)), false],
            'linear by its points' => [$this->profile('Scene', 'desc', 'sRGB', $sampled(1)), false],
            'linear by a formula' => [$this->profile('Scene', 'desc', 'sRGB', "para\0\0\0\0\0\0\0\0".pack('N', 0x10000)), false],
        ] as $case => [$profile, $drawn]) {
            $disk->put('products/1/photo.jpg', $this->withProfile($bytes, 'jpg', $profile));
            app()->forgetScopedInstances();
            $this->assertSame($drawn ? [480, 960, 1200] : [], array_column(app(SmallPhotos::class)->set('public', 'products/1/photo.jpg'), 'width'), $case);
        }
    }

    /** APP2 is shared: a phone writes the list of its other pictures there too, and an editor pads what stands before. */
    public function test_a_profile_is_found_behind_the_other_parts_of_a_jpeg(): void
    {
        $this->store('products/1/phone.jpg', 1200, 900);
        $disk = Storage::disk('public');
        $bytes = $this->withProfile($disk->get('products/1/phone.jpg'), 'jpg', $this->profile('Display P3', 'desc', 'Display P3'));
        $other = "\xFF\xE1".pack('n', 60002).str_repeat('x', 60000)."\xFF\xE2".pack('n', 10)."MPF\0MM\0*"."\xFF\xFF";
        $disk->put('products/1/phone.jpg', substr_replace($bytes, $other, 2, 0));

        $this->assertSame([], app(SmallPhotos::class)->set('public', 'products/1/phone.jpg'));
    }

    /** Not every PHP writes AVIF, so only its head is made here: that is all that is read of it. */
    public function test_an_avif_says_its_colours_by_a_profile_or_by_numbers(): void
    {
        $box = fn (string $name, string $inside): string => pack('N', strlen($inside) + 8).$name.$inside;
        foreach ([
            'nothing said' => [$box('ispe', str_repeat("\0", 12)), false],
            'sRGB numbers' => [$box('colr', 'nclx'.pack('nnnC', 1, 13, 6, 128)), false],
            'numbers with the curve of television' => [$box('colr', 'nclx'.pack('nnnC', 1, 1, 1, 0)), true],
            'numbers of Display P3' => [$box('colr', 'nclx'.pack('nnnC', 12, 13, 6, 128)), true],
            'numbers of a brighter curve' => [$box('colr', 'nclx'.pack('nnnC', 1, 16, 6, 128)), true],
            'an sRGB profile' => [$box('colr', 'prof'.$this->profile('sRGB built-in', 'mluc', 'sRGB')), false],
            'a Display P3 profile after the numbers' => [$box('colr', 'nclx'.pack('nnnC', 1, 13, 6, 128)).$box('colr', 'prof'.$this->profile('Display P3', 'mluc', 'Display P3')), true],
        ] as $case => [$properties, $other]) {
            Storage::disk('public')->put('products/1/photo.avif', $box('ftyp', 'avif'."\0\0\0\0".'avifmif1')
                .$box('meta', "\0\0\0\0".$box('hdlr', str_repeat("\0", 24)).$box('iprp', $box('ipco', $properties))).$box('mdat', 'picture'));
            $this->assertSame($other, ColourProfile::isNotSrgb(Storage::disk('public')->path('products/1/photo.avif'), IMAGETYPE_AVIF), $case);
        }
    }

    public function test_a_card_carries_only_the_widths_narrower_than_its_photo(): void
    {
        $widths = [];
        foreach ([1600, 960, 700, 480] as $width) {
            $product = $this->product("Laptop {$width}");
            $path = $this->photo($product, 'photo.webp', $width);
            $card = app(ProductCardPayload::class)->for($product->fresh());
            $this->assertSame('/storage/'.$path, $card['image']);
            $widths[$width] = array_column($card['image_set'], 'width');
            if ($card['image_set'] !== []) {
                $this->assertSame($card['image'], end($card['image_set'])['url']);
                $this->assertSame($this->address($path, 480), $card['image_set'][0]['url']);
            }
        }

        $this->assertSame([1600 => [480, 960, 1600], 960 => [480, 960], 700 => [480, 700], 480 => []], $widths);
    }

    public function test_a_photo_that_is_no_stored_file_keeps_its_plain_address(): void
    {
        $elsewhere = $this->product('Elsewhere');
        $elsewhere->media()->create(['type' => 'image', 'url' => 'https://shop.example/photo.webp', 'verification_status' => 'manual']);
        $card = app(ProductCardPayload::class)->for($elsewhere->fresh());
        $this->assertSame(['https://shop.example/photo.webp', []], [$card['image'], $card['image_set']]);

        // Named in the catalog, and the file is not there.
        $gone = $this->product('Gone');
        $gone->media()->create(['type' => 'image', 'disk' => 'public', 'path' => "products/{$gone->id}/gone.webp", 'verification_status' => 'manual']);
        $card = app(ProductCardPayload::class)->for($gone->fresh());
        $this->assertSame(["/storage/products/{$gone->id}/gone.webp", []], [$card['image'], $card['image_set']]);

        $bare = app(ProductCardPayload::class)->for($this->product('Bare')->fresh());
        $this->assertSame([null, []], [$bare['image'], $bare['image_set']]);
    }

    public function test_every_place_with_a_small_picture_is_given_one_and_the_head_keeps_the_original(): void
    {
        $product = $this->product('Shown everywhere');
        $path = $this->photo($product, 'photo.webp', 1600);
        $small = $this->address($path, 480);

        $page = $this->get("/products/{$product->slug}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('product.media.0.thumb', $small)->where('product.media.0.url', '/storage/'.$path));
        $head = strstr($page->getContent(), '</head>', true);
        $this->assertStringContainsString('<link rel="preload" as="image" href="/storage/'.$path.'"', $head);
        $this->assertStringNotContainsString('/storage/small/', $head);

        $this->get('/catalog')->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('products.data.0.image_set.0.url', $small));
        $this->get('/')->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('arrivals.0.image_set.0.url', $small));
        $this->getJson('/search/suggest?q=shown')->assertJsonPath('items.0.image_set.0.url', $small);
        $this->getJson('/search/suggest?q=shown&offers=1')->assertJsonPath('items.0.image_set.0.url', $small);
        $this->postJson('/cart/items', ['variant_id' => $product->variants()->value('id'), 'quantity' => 1])
            ->assertSuccessful()->assertJsonPath('cart.lines.0.image_set.0.url', $small);
    }

    public function test_the_daily_command_clears_copies_of_deleted_and_replaced_photos_and_nothing_else(): void
    {
        foreach (['kept', 'deleted', 'replaced'] as $name) {
            $this->store("products/1/{$name}.webp", 1200, 900);
            $this->get($this->address("products/1/{$name}.webp", 480))->assertOk();
        }
        $kept = substr($this->address('products/1/kept.webp', 480), strlen('/storage/'));
        $disk = Storage::disk('public');
        $disk->delete('products/1/deleted.webp');
        $this->store('products/1/replaced.webp', 1000, 900);
        $disk->put('drafts/1/other.webp', 'not a copy');
        $disk->put('smaller/480/x/products/1/deleted.webp', 'a folder with a like name');
        $disk->put('small/320/x/products/1/kept.webp', 'a width there is no more');
        // A copy being written at this moment, and one whose writer died yesterday.
        $disk->put('small/480/now/products/1/a.part', 'half');
        $disk->put('small/480/then/products/1/b.part', 'half');
        touch($disk->path('small/480/then/products/1/b.part'), time() - 86400);
        $others = array_values(array_filter($disk->allFiles(), fn (string $file): bool => ! str_starts_with($file, 'small/')));

        $this->artisan('catalog:small-photos')->assertSuccessful();

        $this->assertEqualsCanonicalizing([$kept, 'small/480/now/products/1/a.part'], $this->copies());
        $this->assertSame($others, array_values(array_filter($disk->allFiles(), fn (string $file): bool => ! str_starts_with($file, 'small/'))));
        $this->assertDirectoryDoesNotExist($disk->path('small/320'));
        $this->assertTrue(collect(app(Schedule::class)->events())
            ->contains(fn ($event): bool => str_contains((string) $event->command, 'catalog:small-photos') && $event->expression === '0 0 * * *'));
    }

    public function test_the_command_follows_no_link_out_of_its_folder(): void
    {
        $disk = Storage::disk('public');
        $disk->put('products/1/original.txt', 'stays');
        $disk->makeDirectory('small/480');
        $link = $disk->path('small/480/out');
        if (! @symlink($disk->path('products'), $link)) {
            $this->markTestSkipped('No links can be made here.');
        }

        try {
            $this->artisan('catalog:small-photos')->assertSuccessful();

            $disk->assertExists('products/1/original.txt');
        } finally {
            // The link is taken away here: left behind, the next test's faked disk cannot be emptied or listed on
            // Windows, where a link to a folder is removed as a folder.
            @unlink($link) || @rmdir($link);
        }
    }

    public function test_the_command_draws_the_missing_copies_when_asked(): void
    {
        $product = $this->product('Drawn ahead');
        $wide = $this->photo($product, 'wide.webp', 1600);
        $middle = $this->photo($product, 'middle.webp', 700);
        $this->photo($product, 'narrow.webp', 400);

        $this->artisan('catalog:small-photos')->assertSuccessful();
        $this->assertSame([], $this->copies());
        $this->artisan('catalog:small-photos', ['--make' => true])->assertSuccessful();

        $expected = array_map(fn (string $address): string => substr($address, strlen('/storage/')),
            [$this->address($wide, 480), $this->address($wide, 960), $this->address($middle, 480)]);
        $this->assertEqualsCanonicalizing($expected, $this->copies());

        // Once more: nothing is left to do, and what is there is not drawn again.
        Storage::disk('public')->put($expected[0], 'as it lies');
        $this->artisan('catalog:small-photos', ['--make' => true])->assertSuccessful();
        $this->assertSame('as it lies', Storage::disk('public')->get($expected[0]));
    }

    /** No run will ever read it, so it does not make every run fail; what can be put right does. */
    public function test_the_command_names_a_photo_it_cannot_read_and_draws_the_others(): void
    {
        $product = $this->product('One is broken');
        $broken = $this->photo($product, 'broken.png', 1200);
        $disk = Storage::disk('public');
        $disk->put($broken, substr($disk->get($broken), 0, 60));
        $whole = $this->photo($product, 'whole.webp', 700);

        $this->artisan('catalog:small-photos', ['--make' => true])->expectsOutputToContain($broken)->assertSuccessful();
        $this->assertSame([substr($this->address($whole, 480), strlen('/storage/'))], $this->copies());

        // A file stands where the folder of the copies should be: nothing can be written.
        $disk->deleteDirectory('small');
        $disk->put('small', 'in the way');
        $this->artisan('catalog:small-photos', ['--make' => true])->assertFailed();
    }

    private function assertShownAsItIs(Product $product, string $path): void
    {
        $card = app(ProductCardPayload::class)->for($product->fresh());
        $this->assertSame(['/storage/'.$path, []], [$card['image'], $card['image_set']]);
        $this->get("/products/{$product->slug}")->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('product.media.0.url', '/storage/'.$path)->where('product.media.0.thumb', null));
        $this->get('/storage/small/'.$this->guess(480, $path))->assertNotFound();
        // The command has nothing to draw for it and nothing to complain of.
        $this->artisan('catalog:small-photos', ['--make' => true])->doesntExpectOutputToContain($path)->assertSuccessful();
        $this->assertSame([], $this->copies());
    }

    /** Lines and letters in sixty-four colours, as a shop's table or scheme is saved. */
    private function diagram(): string
    {
        $image = imagecreatetruecolor(1000, 1000);
        imagefill($image, 0, 0, 0xFFFFFF);
        for ($line = 0; $line < 60; $line++) {
            $colour = imagecolorallocate($image, $line * 4, 255 - $line * 4, $line * 37 % 256);
            imagestring($image, 5, 10, $line * 16 + 10, str_repeat("Line {$line}: 1920x1080 / 16 GB | ", 4), $colour);
            imageline($image, 0, $line * 16, 999, 999 - $line * 11, $colour);
        }
        imagetruecolortopalette($image, false, 64);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /**
     * The least of a profile: the head, the list of the tags, the description in the words of version 2 (desc) or 4 (mluc),
     * then the curve and the three colours, when they are given.
     */
    private function profile(string $name, string $kind, ?string $primaries = null, ?string $curve = null): string
    {
        $letters = $kind === 'desc' ? $name."\0" : mb_convert_encoding($name, 'UTF-16BE');
        $text = $kind === 'desc' ? "desc\0\0\0\0".pack('N', strlen($letters)).$letters
            : "mluc\0\0\0\0".pack('NN', 1, 12).'enUS'.pack('NN', strlen($letters), 28).$letters;
        $profile = str_pad("\0\0\0\0\0\0\0\0\4\0\0\0mntrRGB XYZ ", 36, "\0").'acsp';
        // The white the format asks for, or the PNG library complains.
        $profile = str_pad(str_pad($profile, 68, "\0").pack('NNN', 0xF6D6, 0x10000, 0xD32D), 128, "\0");
        $tags = ['desc' => $text];
        if ($curve !== null) {
            $tags += ['rTRC' => $curve, 'gTRC' => $curve, 'bTRC' => $curve];
        }
        foreach ($primaries === null ? [] : self::PRIMARIES[$primaries] as $at => $colour) {
            // Signed, with sixteen bits after the point.
            $tags[['rXYZ', 'gXYZ', 'bXYZ'][$at]] = "XYZ \0\0\0\0".pack('N3', ...array_map(fn (float $number): int => (int) round($number * 65536) & 0xFFFFFFFF, $colour));
        }
        $list = pack('N', count($tags));
        $held = '';
        foreach ($tags as $tag => $value) {
            $list .= $tag.pack('NN', 132 + 12 * count($tags) + strlen($held), strlen($value));
            $held .= $value.str_repeat("\0", -strlen($value) & 3);
        }
        $profile .= $list.$held;

        return pack('N', strlen($profile)).substr($profile, 4);
    }

    /** The picture with the profile where its format keeps one. */
    private function withProfile(string $bytes, string $extension, string $profile): string
    {
        if ($extension === 'jpg') {
            return substr_replace($bytes, "\xFF\xE2".pack('n', strlen($profile) + 16)."ICC_PROFILE\0\1\1".$profile, 2, 0);
        }
        if ($extension === 'png') {
            // Packed at level nought: the PNG library complains of a profile packed to a few bytes.
            $chunk = "iCCPICC Profile\0\0".gzcompress($profile, 0);

            return substr_replace($bytes, pack('N', strlen($chunk) - 4).$chunk.pack('N', crc32($chunk)), 33, 0);
        }
        // The extended head: the profile's flag, the sides less one, in three bytes each; then the profile, padded to even.
        [$width, $height] = getimagesizefromstring($bytes);
        $inside = 'WEBPVP8X'.pack('VV', 10, 0x20).substr(pack('V', $width - 1), 0, 3).substr(pack('V', $height - 1), 0, 3)
            .'ICCP'.pack('V', strlen($profile)).$profile.(strlen($profile) % 2 ? "\0" : '').substr($bytes, 12);

        return 'RIFF'.pack('V', strlen($inside)).$inside;
    }

    private function address(string $path, int $width): string
    {
        return (string) app(SmallPhotos::class)->address('public', $path, $width);
    }

    /** The address a photo would have, for one that has none: the stamp is right, only the photo is not. */
    private function guess(int $width, string $path): string
    {
        $file = Storage::disk('public')->path($path);

        return $width.'/'.substr(hash('sha256', '2-'.filemtime($file).'-'.filesize($file)), 0, 12).'/'.$path;
    }

    /** @return list<string> */
    private function copies(): array
    {
        return Storage::disk('public')->allFiles('small');
    }

    private function store(string $path, int $width, int $height, bool $clear = false): void
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 255, 255, $clear ? 127 : 0));
        imagefilledrectangle($image, intdiv($width, 4), intdiv($height, 4), intdiv($width * 3, 4), intdiv($height * 3, 4), imagecolorallocatealpha($image, 180, 40, 40, 0));
        ob_start();
        match (pathinfo($path, PATHINFO_EXTENSION)) {
            'png' => imagepng($image),
            'jpg' => imagejpeg($image),
            'gif' => imagegif($image),
            default => imagewebp($image),
        };
        Storage::disk('public')->put($path, (string) ob_get_clean());
    }

    private function photo(Product $product, string $name, int $width): string
    {
        $path = "products/{$product->id}/{$name}";
        $this->store($path, $width, 600);
        $product->media()->create(['type' => 'image', 'disk' => 'public', 'path' => $path, 'verification_status' => 'manual']);

        return $path;
    }

    private function product(string $title): Product
    {
        $product = Product::query()->create(['title' => $title, 'product_type' => 'laptop', 'status' => 'published', 'is_active' => true,
            'category_id' => Category::where('slug', 'laptops')->value('id'), 'published_at' => now()]);
        $product->variants()->create(['price' => 1000, 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true]);

        return $product->refresh();
    }
}
