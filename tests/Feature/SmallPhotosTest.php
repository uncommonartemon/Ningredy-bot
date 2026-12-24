<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\ProductCardPayload;
use App\Services\Photos\SmallPhotos;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Small copies of the products' photos (decision of 2026-12-24): drawn on the first request where the web server then
 * finds them, never more of them than photos times widths, and never in the way of a photo that has none.
 */
class SmallPhotosTest extends TestCase
{
    use RefreshDatabase;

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

    private function address(string $path, int $width): string
    {
        return (string) app(SmallPhotos::class)->address('public', $path, $width);
    }

    /** The address a photo would have, for one that has none: the stamp is right, only the photo is not. */
    private function guess(int $width, string $path): string
    {
        $file = Storage::disk('public')->path($path);

        return $width.'/'.substr(hash('sha256', '1-'.filemtime($file).'-'.filesize($file)), 0, 12).'/'.$path;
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
