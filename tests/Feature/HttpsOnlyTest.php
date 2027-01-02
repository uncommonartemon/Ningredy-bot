<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Services\Buyout\BuyoutSite;
use App\Services\Support\SiteHttps;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

/**
 * The site is https only (decision of 2026-12-30). The world reaches it through a proxy on this machine that speaks plain
 * http to it and names the visitor's scheme in a header; what comes without that word is a check made on the machine itself.
 */
class HttpsOnlyTest extends TestCase
{
    use RefreshDatabase;

    private const PLAIN = ['X-Forwarded-Proto' => 'http', 'X-Forwarded-For' => '203.0.113.7'];

    private const SECURE = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '203.0.113.7'];

    protected function setUp(): void
    {
        parent::setUp();
        // Everything these tests stand on, whatever the .env of the machine says of it.
        config(['app.url' => 'https://shop.example', 'https.only' => null, 'https.remember_seconds' => 86400, 'session.secure' => null]);
    }

    /** @return array<string, array{string, string}> */
    public static function addresses(): array
    {
        return [
            'the start page' => ['http://shop.example/', 'https://shop.example/'],
            'the path and the query as they were written' => ['http://shop.example/catalog?q=a%20b&attributes%5Bram%5D=16', 'https://shop.example/catalog?q=a%20b&attributes%5Bram%5D=16'],
            'the customers\' sign-in' => ['http://shop.example/account/login', 'https://shop.example/account/login'],
            'the admin\'s sign-in' => ['http://shop.example/admin/login', 'https://shop.example/admin/login'],
            'an address that leads nowhere' => ['http://shop.example/no-such-page', 'https://shop.example/no-such-page'],
            'another name of the shop' => ['http://www.shop.example/catalog', 'https://www.shop.example/catalog'],
            'a port of plain http' => ['http://shop.example:8080/catalog', 'https://shop.example/catalog'],
            'the buyout page' => ['http://buyout.test/uk?a=1', 'https://buyout.test/uk?a=1'],
            'nothing of the buyout page' => ['http://buyout.test/admin/login', 'https://buyout.test/admin/login'],
        ];
    }

    #[DataProvider('addresses')]
    public function test_a_visit_marked_as_plain_http_is_led_to_the_same_address_over_https(string $asked, string $led): void
    {
        foreach (['GET', 'HEAD'] as $method) {
            $answer = $this->call($method, $asked, server: $this->transformHeadersToServerVars(self::PLAIN))->assertStatus(301);
            $this->assertSame($led, $answer->headers->get('Location'));
            // Kept by nobody, or the switch would not stop a loop; and no cookie goes out over plain http.
            $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
            $this->assertSame([], $answer->headers->getCookies());
            $this->assertNull($answer->headers->get('Strict-Transport-Security'));
        }
    }

    public function test_a_form_sent_over_plain_http_goes_along_with_the_redirect(): void
    {
        $this->post('http://shop.example/account/login', ['email' => 'a@b.cz'], self::PLAIN)
            ->assertStatus(308)->assertHeader('Location', 'https://shop.example/account/login');
        $this->put('http://shop.example/cart/abc/items/1', [], self::PLAIN)->assertStatus(308);
        $this->post('http://buyout.test/?lang=uk', [], self::PLAIN)->assertStatus(308)->assertHeader('Location', 'https://buyout.test/?lang=uk');
        // The method it was sent by counts, not the one a field of the form claims.
        $this->post('http://shop.example/account/login', ['_method' => 'GET'], self::PLAIN)->assertStatus(308);
    }

    /** A page opened over http before asks by Inertia; the browser blocks a redirect of that to another origin, and the page stops answering clicks. */
    public function test_a_page_opened_over_plain_http_is_told_to_leave_for_the_address_it_asked_for(): void
    {
        $answer = $this->get('http://shop.example/catalog?q=a%20b&page=2', [...self::PLAIN, 'X-Inertia' => 'true', 'Referer' => 'http://shop.example/'])->assertStatus(409);
        $this->assertSame('https://shop.example/catalog?q=a%20b&page=2', $answer->headers->get('X-Inertia-Location'));
        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        // Neither a redirect nor a page of Inertia's own: either would be read before the address to leave for.
        $this->assertSame([null, null, ''], [$answer->headers->get('Location'), $answer->headers->get('X-Inertia'), $answer->getContent()]);
    }

    public function test_what_such_a_page_sends_is_not_carried_out_and_the_page_opens_anew_over_https(): void
    {
        $cart = Cart::query()->create([]);
        $line = $cart->items()->create(['product_variant_id' => $this->laptop()->variants()->value('id'), 'quantity' => 1]);
        $sent = fn (string $method, string $path, string $from): TestResponse => $this->call($method, 'http://shop.example'.$path,
            server: $this->transformHeadersToServerVars([...self::PLAIN, 'X-Inertia' => 'true', 'Referer' => $from]))->assertStatus(409)->assertHeaderMissing('Location');

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $sent($method, '/cart/'.$cart->code.'/items/'.$line->product_variant_id, 'http://shop.example/cart/'.$cart->code.'?from=a%20b')
                ->assertHeader('X-Inertia-Location', 'https://shop.example/cart/'.$cart->code.'?from=a%20b');
        }
        $this->assertSame(1, $line->fresh()?->quantity);
        // The page's own port of plain http has no https behind it either, and a host is the same in any letters.
        $sent('POST', '/account/login', 'http://SHOP.example:8080/account/login')->assertHeader('X-Inertia-Location', 'https://shop.example/account/login');
        $sent('POST', '/account/login', 'http://shop.example')->assertHeader('X-Inertia-Location', 'https://shop.example/');
    }

    public function test_a_page_that_does_not_say_where_it_stands_opens_the_start_page_over_https(): void
    {
        foreach (['', 'http://evil.example/account', 'http://shop.example.evil.example/account', 'http://shop.example@evil.example/account', '/account', 'http:///'] as $from) {
            $this->post('http://shop.example/account/login', [], [...self::PLAIN, 'X-Inertia' => 'true', 'Referer' => $from])
                ->assertStatus(409)->assertHeader('X-Inertia-Location', 'https://shop.example/');
        }
    }

    /** The redirect repeats the address, so an address with a key in it is guarded there as on the page itself. */
    public function test_the_redirect_of_a_secret_address_is_guarded_like_its_page(): void
    {
        $answer = $this->get('http://buyout.test/nabidka/'.str_repeat('a', 32), self::PLAIN)->assertStatus(301);
        $this->assertSame(['no-referrer', 'noindex, nofollow, noarchive'], [$answer->headers->get('Referrer-Policy'), $answer->headers->get('X-Robots-Tag')]);
        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $this->assertSame('DENY', $answer->headers->get('X-Frame-Options'));
    }

    /** What the buyout host answers is that site's own, the redirect too. */
    public function test_an_ordinary_redirect_of_the_buyout_host_is_guarded_like_its_pages(): void
    {
        $page = $this->get('http://buyout.test/', self::SECURE)->assertOk()->headers;
        $moved = $this->get('http://buyout.test/uk', self::PLAIN)->assertStatus(301)->headers;
        foreach (['Content-Security-Policy', 'X-Content-Type-Options', 'X-Frame-Options', 'Referrer-Policy'] as $name) {
            $this->assertNotNull($page->get($name), $name);
            $this->assertSame($page->all($name), $moved->all($name), $name);
        }
    }

    public function test_a_visitor_cannot_have_the_redirect_lead_to_another_site(): void
    {
        $this->get('http://shop.example/catalog', [...self::PLAIN, 'X-Forwarded-Host' => 'evil.example'])
            ->assertStatus(301)->assertHeader('Location', 'https://shop.example/catalog');
    }

    public function test_a_request_without_the_mark_is_served_as_it_came(): void
    {
        foreach (['http://localhost/up', 'http://127.0.0.1/robots.txt', 'http://127.0.0.1/admin/login', 'http://shop.example/account/login', 'http://buyout.test/robots.txt'] as $asked) {
            $this->assertNull($this->get($asked)->assertOk()->headers->get('Strict-Transport-Security'), $asked);
        }
        // The word of somebody who is no proxy of ours is no mark.
        $this->call('GET', 'http://shop.example/robots.txt', server: ['REMOTE_ADDR' => '203.0.113.9', ...$this->transformHeadersToServerVars(self::PLAIN)])->assertOk();
    }

    public function test_an_https_answer_tells_the_browser_to_keep_to_https(): void
    {
        foreach (['http://shop.example/robots.txt' => 200, 'http://shop.example/admin/login' => 200, 'http://shop.example/no-such-page' => 404, 'http://buyout.test/robots.txt' => 200] as $asked => $status) {
            $this->get($asked, self::SECURE)->assertStatus($status)->assertHeader('Strict-Transport-Security', 'max-age=86400');
        }
        config(['https.remember_seconds' => 604800]);
        $this->get('http://shop.example/robots.txt', self::SECURE)->assertHeader('Strict-Transport-Security', 'max-age=604800');
    }

    public function test_the_switch_stops_the_redirect_and_the_word_to_browsers(): void
    {
        foreach ([false, 'false', '0', 'off'] as $off) {
            config(['https.only' => $off]);
            $this->get('http://shop.example/robots.txt', self::PLAIN)->assertOk();
            $this->post('http://shop.example/account/login', [], self::PLAIN)->assertRedirect()->assertStatus(302);
            $this->get('http://shop.example/robots.txt', self::SECURE)->assertOk()->assertHeaderMissing('Strict-Transport-Security');
        }
        // A blank line in .env is no answer.
        config(['https.only' => '']);
        $this->get('http://shop.example/robots.txt', self::PLAIN)->assertStatus(301);
    }

    /** The way out of a loop is a line in .env, so the names of the lines are held here, not only what the configuration does. */
    public function test_the_switch_and_the_time_are_read_from_their_lines_in_env(): void
    {
        // Nothing said: the switch follows the own address, and a browser remembers for one day.
        $this->assertSame(['only' => null, 'remember_seconds' => 86400], $this->configured('https', ['HTTPS_ONLY' => null, 'HTTPS_REMEMBER_SECONDS' => null]));

        config(['https' => $this->configured('https', ['HTTPS_ONLY' => 'false', 'HTTPS_REMEMBER_SECONDS' => null])]);
        $this->get('http://shop.example/robots.txt', self::PLAIN)->assertOk();
        $this->get('http://shop.example/robots.txt', self::SECURE)->assertOk()->assertHeaderMissing('Strict-Transport-Security');

        config(['https' => $this->configured('https', ['HTTPS_ONLY' => 'true', 'HTTPS_REMEMBER_SECONDS' => '604800'])]);
        $this->get('http://shop.example/robots.txt', self::SECURE)->assertHeader('Strict-Transport-Security', 'max-age=604800');
        // Said outright, it holds whatever the own address is.
        config(['app.url' => 'http://localhost']);
        $this->get('http://shop.example/robots.txt', self::PLAIN)->assertStatus(301);
    }

    public function test_where_the_own_address_is_plain_http_nothing_is_forced(): void
    {
        config(['app.url' => 'http://localhost']);
        $this->get('http://localhost/robots.txt', self::PLAIN)->assertOk()->assertSee('Sitemap: http://localhost/sitemap.xml');
        $this->get('http://localhost/robots.txt', self::SECURE)->assertOk()->assertHeaderMissing('Strict-Transport-Security');
        config(['https.only' => true]);
        $this->get('http://localhost/robots.txt', self::PLAIN)->assertStatus(301);
    }

    /** With the redirect off a visit marked as http is served, and still no address for the world is an http one. */
    public function test_the_addresses_written_for_the_world_are_https_whatever_the_visit_was(): void
    {
        config(['https.only' => false]);
        BuyoutSite::save(['legal_name' => 'Jan Test', 'email' => 'vykup@example.com']);
        $this->laptop();

        foreach ([self::PLAIN, []] as $headers) {
            $this->get('http://shop.example/robots.txt', $headers)->assertSee('Sitemap: https://shop.example/sitemap.xml');
            foreach (['/sitemap.xml', '/', '/catalog', '/catalog?category=laptops', '/products/https-laptop', '/cart'] as $path) {
                $page = html_entity_decode(stripslashes((string) $this->get('http://shop.example'.$path, $headers)->assertOk()->getContent()));
                $this->assertStringContainsString('https://shop.example', $page, $path);
                $this->assertStringNotContainsString('http://shop.example', $this->headOf($page), $path);
            }
            foreach (['/', '/sitemap.xml', '/robots.txt'] as $path) {
                $page = (string) $this->get('http://buyout.test'.$path, $headers)->assertOk()->getContent();
                $this->assertStringContainsString('https://buyout.test/', $page, $path);
                $this->assertStringNotContainsString('http://buyout.test', $page, $path);
            }
        }

        // What is sent to somebody, while the shop has no public address of its own set.
        config(['services.telegram.proxy_url' => null]);
        $this->assertStringStartsWith('https://', Cart::query()->create([])->url());
        $this->assertStringStartsWith('https://', CustomerGroup::query()->create(['name' => 'Wholesale'])->inviteUrl());
    }

    /** What a messenger draws under a cart's link: the photo of its goods, and the shop's own picture where they have none. */
    public function test_the_picture_of_a_sent_cart_is_https_whatever_the_visit_was(): void
    {
        config(['https.only' => false]);
        $product = $this->laptop();
        $cart = Cart::query()->create([]);
        $cart->items()->create(['product_variant_id' => $product->variants()->value('id'), 'quantity' => 1]);
        $pictures = function (string $path) use ($cart): void {
            foreach ([self::PLAIN, []] as $headers) {
                $page = (string) $this->get('http://shop.example/cart/'.$cart->code, $headers)->assertOk()->assertSee('Https laptop')->getContent();
                $this->assertStringContainsString('<meta property="og:image" content="https://shop.example'.$path.'">', $page);
                $this->assertStringNotContainsString('http://shop.example', $this->headOf(stripslashes($page)));
            }
        };
        $pictures('/storage/products/https.jpg');
        $product->media()->delete();
        $pictures('/apple-touch-icon.png');
    }

    public function test_the_session_cookie_is_secure_wherever_the_own_address_is_https(): void
    {
        $configured = fn (string $address): mixed => $this->configured('session', ['APP_URL' => $address, 'SESSION_SECURE_COOKIE' => null])['secure'];
        $this->assertNull($configured('http://localhost'));
        $this->assertTrue($configured('https://shop.example'));

        config(['session.driver' => 'database', 'session.secure' => $configured('https://shop.example'), 'https.only' => false]);
        foreach (['cookie', 'cookie.store', 'session', 'session.store', EncryptCookies::class, AddQueuedCookiesToResponse::class] as $made) {
            $this->app->forgetInstance($made);
        }
        foreach (['/account/login', '/admin/login'] as $path) {
            $cookies = $this->get('http://shop.example'.$path, self::PLAIN)->assertOk()->headers->getCookies();
            $session = array_filter($cookies, fn (Cookie $cookie): bool => $cookie->getName() === config('session.cookie'));
            $this->assertCount(1, $session, $path);
            $this->assertTrue(reset($session)->isSecure(), $path);
        }
    }

    public function test_every_answer_is_guarded_and_the_sign_in_is_not_drawn_in_another_site(): void
    {
        foreach (['/', '/robots.txt', '/no-such-page', '/admin/login', '/admin/no-such-page', '/account/login', '/up'] as $path) {
            $headers = $this->get('http://shop.example'.$path, self::SECURE)->headers;
            $this->assertSame(['nosniff', 'strict-origin-when-cross-origin'], [$headers->get('X-Content-Type-Options'), $headers->get('Referrer-Policy')], $path);
            $this->assertSame(str_starts_with($path, '/a') ? 'SAMEORIGIN' : null, $headers->get('X-Frame-Options'), $path);
            $this->assertNull($headers->get('Content-Security-Policy'), $path);
        }
        // What leads to the sign-in, and the page an invitation opens.
        foreach (['/admin', '/account', '/account/join/abcdefgh12'] as $path) {
            $this->get('http://shop.example'.$path, self::SECURE)->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        }
        // The buyout page guards itself more strictly and keeps its own.
        $own = $this->get('http://buyout.test/', self::SECURE)->headers;
        $this->assertSame(['DENY', 'same-origin'], [$own->get('X-Frame-Options'), $own->get('Referrer-Policy')]);
        // So it does where the address is one of the admin or of the account: there is neither on that host.
        foreach (['/admin/login', '/account/login'] as $path) {
            $this->assertSame(['DENY'], $this->get('http://buyout.test'.$path, self::SECURE)->assertNotFound()->headers->all('X-Frame-Options'), $path);
        }
    }

    public function test_only_the_word_of_the_proxy_is_a_mark(): void
    {
        $asked = fn (array $server): bool => SiteHttps::isMarkedPlain(Request::create('http://shop.example/', server: ['REMOTE_ADDR' => '127.0.0.1', ...$server]));
        $this->get('http://shop.example/up');
        $this->assertTrue($asked(['HTTP_X_FORWARDED_PROTO' => 'http']));
        $this->assertFalse($asked(['HTTP_X_FORWARDED_PROTO' => 'https']));
        $this->assertFalse($asked([]));
        $this->assertFalse($asked(['HTTP_X_FORWARDED_PROTO' => 'http', 'REMOTE_ADDR' => '203.0.113.9']));
    }

    /**
     * A file of the configuration as it reads with these lines in the environment; null is a line that is not there.
     *
     * @param  array<string, string|null>  $lines
     * @return array<string, mixed>
     */
    private function configured(string $file, array $lines): array
    {
        // The three places a line of .env is read from, the process's own environment last.
        [$server, $env, $own] = [$_SERVER, $_ENV, array_map(getenv(...), array_combine(array_keys($lines), array_keys($lines)))];
        $put = fn (string $name, string|false|null $value): bool => putenv(is_string($value) ? $name.'='.$value : $name);
        foreach ($lines as $name => $value) {
            unset($_SERVER[$name], $_ENV[$name]);
            $put($name, $value);
            if ($value !== null) {
                $_SERVER[$name] = $_ENV[$name] = $value;
            }
        }
        try {
            return require config_path($file.'.php');
        } finally {
            [$_SERVER, $_ENV] = [$server, $env];
            array_map($put, array_keys($own), $own);
        }
    }

    /** One laptop on the site, with a photo. */
    private function laptop(): Product
    {
        $product = Product::query()->create(['category_id' => Category::query()->where('slug', 'laptops')->value('id'), 'canonical_key' => 'https-laptop', 'product_type' => 'laptop',
            'status' => 'published', 'slug' => 'https-laptop', 'title' => 'Https laptop', 'is_active' => true, 'published_at' => now()]);
        $product->variants()->create(['quantity' => 1, 'fingerprint' => 'https-laptop', 'condition' => 'new', 'price' => 1000, 'currency' => 'CZK',
            'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true]);
        $product->media()->create(['type' => 'image', 'role' => 'gallery', 'disk' => 'public', 'path' => 'products/https.jpg', 'is_primary' => true, 'verification_status' => 'manual']);

        return $product;
    }

    /** The head and its structured data; the page's own data may name the address of the visit. */
    private function headOf(string $page): string
    {
        return str_contains($page, '</head>') ? strstr($page, '</head>', true) : $page;
    }
}
