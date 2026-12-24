<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\BuyoutRequest;
use App\Models\User;
use App\Services\Buyout\BuyoutKindPages;
use App\Services\Buyout\BuyoutPage;
use App\Services\Buyout\BuyoutSite;
use App\Services\Buyout\BuyoutStamp;
use App\Services\Catalog\Carts;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route as RouteOfApp;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * The shop and the buyout page live in one application on two domains and never mix (decision of 2026-12-23): on the page's
 * domain nothing of the shop answers and nothing names it, and on any other domain the page does not exist.
 */
class BuyoutSiteApartTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://buyout.test';

    /** What would tell whose neighbour the page is: the shop's name, its faces and files, the packages it stands on. */
    private const FOREIGN = '/ningre|sofia|manrope|favicon|apple-touch|livewire|filament|inertia|laravel|telegram|\/build\/assets/i';

    public function test_no_address_of_the_shop_answers_on_the_buyout_host(): void
    {
        $asked = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->getDomain() !== null || in_array($route->uri(), ['/', 'robots.txt', 'sitemap.xml'], true)) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $address = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
                $this->assertOwn404($this->call($method, self::HOST.$address), $method.' '.$address);
                $asked++;
            }
        }
        $this->assertGreaterThan(80, $asked);

        // Named outright as well: these must stay closed whatever the walk above finds.
        foreach (['/admin', '/admin/login', '/admin/adminer', '/catalog', '/cart', '/account', '/account/login', '/products/some-laptop', '/search/suggest?q=dell',
            '/up', '/livewire/update', '/storage/products/1.webp', '/favicon.svg', '/index', '/no-such-page', '/uk/admin', '/hotovo/V-000001', '/nabidka', '/uk/nabidka', '/cs/nabidka/1', '/cs'] as $address) {
            $this->assertOwn404($this->get(self::HOST.$address), $address);
        }
        $this->assertOwn404($this->post(self::HOST.'/api/telegram/webhook', ['update_id' => 1]), 'the webhook');
        $this->assertOwn404($this->get(self::HOST.'/catalog', ['X-Inertia' => 'true']), 'a visit of the shop\'s script');
        $this->assertOwn404($this->getJson(self::HOST.'/cart/state'), 'an answer to a script');
    }

    /**
     * The pages of the shop carry more with every module - the kinds in the header, the cart, the signed-in customer - and
     * none of it is read for a visitor of this domain: only the page's own settings are asked for, and no session begins.
     */
    public function test_nothing_of_the_shop_runs_for_a_request_to_the_buyout_host(): void
    {
        $read = [];
        DB::listen(function (QueryExecuted $query) use (&$read): void {
            $read[$query->sql] = true;
        });
        // By reference: an arrow function would keep the empty list it was made with.
        $ofTheShop = function () use (&$read): array {
            return array_values(array_filter(array_keys($read), fn (string $sql): bool => ! str_contains($sql, '"app_settings"')));
        };
        $asked = ['/', '/uk', '/en', '/robots.txt', '/sitemap.xml', '/index', ...$this->kindPages()];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->getDomain() === null && in_array('GET', $route->methods(), true)) {
                $asked[] = '/'.ltrim((string) preg_replace('/\{[^}]+\}/', '1', $route->uri()), '/');
            }
        }
        foreach (array_unique($asked) as $address) {
            $this->get(self::HOST.$address);
            $this->get(self::HOST.$address, ['X-Inertia' => 'true']);
        }
        $this->assertNotEmpty($read);
        $this->assertSame([], $ofTheShop());
        foreach ([StartSession::class, HandleInertiaRequests::class, Carts::class] as $part) {
            $this->assertFalse(app()->resolved($part), $part);
        }

        // The same look at the shop's own host sees all of it, so the silence above means something.
        $this->get('http://localhost/catalog')->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->has('board.kinds')->has('board.products'));
        $this->assertStringContainsString('"products"', implode("\n", $ofTheShop()));
        $this->assertTrue(app()->resolved(StartSession::class));
        $this->assertTrue(app()->resolved(HandleInertiaRequests::class));
    }

    public function test_the_page_s_own_addresses_answer_and_carry_nothing_of_the_shop(): void
    {
        foreach (['/', '/uk', '/en', '/robots.txt', '/sitemap.xml', ...$this->kindPages()] as $address) {
            $answer = $this->get(self::HOST.$address)->assertOk();
            $this->assertNothingForeign($answer, $address);
        }
        $offer = BuyoutRequest::query()->create(['kind' => 'phone', 'model' => 'Nokia 3310', 'condition' => 'works', 'handover' => 'post', 'name' => 'Eva', 'email' => 'eva@example.com']);
        foreach (['/nabidka/', '/uk/nabidka/', '/en/nabidka/', '/hotovo/'] as $place) {
            $this->assertNothingForeign($this->get(self::HOST.$place.$offer->link_key)->assertOk(), $place);
            $this->assertOwn404($this->get(self::HOST.$place.'nothing'), $place);
            // On the shop's domain there is no such page, right key or not.
            $this->get('http://localhost'.$place.$offer->link_key)->assertNotFound()->assertDontSee('V-000001');
        }
        // robots.txt and the sitemap name this host, not the shop's; while nothing is set, the start pages alone.
        $this->assertStringContainsString('Sitemap: http://buyout.test/sitemap.xml', $this->get(self::HOST.'/robots.txt')->getContent());
        $sitemap = $this->get(self::HOST.'/sitemap.xml')->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->getContent();
        $this->assertSame(['http://buyout.test/', 'http://buyout.test/uk', 'http://buyout.test/en'],
            array_map(strval(...), array_column(iterator_to_array(simplexml_load_string($sitemap)->url, false), 'loc')));
    }

    /** The word for the messenger is on the page only as the shop's own button to it; nothing else of the list ever is. */
    public function test_the_page_with_every_term_set_names_no_neighbour(): void
    {
        BuyoutSite::save(['legal_name' => 'Jan Test', 'phone' => '+420 777 000 111', 'visits' => 'Testovací 1, Praha', 'whatsapp' => '+420 777 000 111', 'reply_hours' => 24, 'offer_days' => 14,
            'postage' => 'shop', 'return_cost' => 'shop', 'payout' => ['cash', 'transfer'], 'payout_days' => 3, 'kinds_off' => ['tablet'],
            'examples' => array_fill(0, 3, ['model' => 'Dell 5420', 'price' => 5400])]);
        foreach (['/', '/uk', '/en', ...$this->kindPages()] as $address) {
            $this->assertNothingForeign($this->get(self::HOST.$address)->assertOk(), $address);
        }
    }

    public function test_a_signed_in_admin_of_the_shop_is_nobody_on_the_buyout_host(): void
    {
        config(['services.admin.name' => 'admin']);
        $this->actingAs(User::factory()->create(['name' => 'admin', 'is_admin' => true]));

        $this->assertOwn404($this->get(self::HOST.'/admin'), '/admin');
        $this->assertOwn404($this->get(self::HOST.'/admin/buyout-preview'), 'the preview');
        $this->assertOwn404($this->get(self::HOST.'/admin/buyout-preview/cs/notebooks'), 'the preview of a page');
        $this->assertOwn404($this->get(self::HOST.'/admin/buyout-requests/1/photos/0'), 'a picture');
    }

    public function test_every_answer_allows_only_the_site_s_own_files(): void
    {
        foreach (['/', '/admin', '/robots.txt'] as $address) {
            $policy = (string) $this->get(self::HOST.$address)->headers->get('Content-Security-Policy');
            $this->assertStringContainsString("default-src 'none'", $policy, $address);
            $this->assertStringContainsString("script-src 'self';", $policy, $address);
            $this->assertDoesNotMatchRegularExpression('/unsafe|blob:|data:/', $policy, $address);
            $this->assertDoesNotMatchRegularExpression('/https?:|\*/', $policy, $address);
        }
        // Every script of the page is a file; the blocks written into it are data, not scripts.
        BuyoutSite::save(['legal_name' => 'Jan Test', 'email' => 'vykup@example.com']);
        preg_match_all('/<script\b([^>]*)>/', $this->get(self::HOST.'/')->getContent(), $scripts);
        $this->assertNotEmpty($scripts[1]);
        foreach ($scripts[1] as $attributes) {
            $this->assertMatchesRegularExpression('/\bsrc=|type="application\/(ld\+)?json"/', $attributes);
        }
        $this->assertStringNotContainsString(' style=', $this->get(self::HOST.'/')->getContent());
    }

    public function test_a_question_before_a_request_from_another_site_learns_nothing(): void
    {
        $answer = $this->call('OPTIONS', self::HOST.'/api/telegram/webhook', server: ['HTTP_ORIGIN' => 'https://example.com', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST']);

        $this->assertOwn404($answer, 'a preflight');
        $this->assertNull($answer->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_an_unknown_method_of_its_own_address_is_its_own_404(): void
    {
        $this->assertOwn404($this->put(self::HOST.'/'), 'PUT /');
        $this->assertOwn404($this->post(self::HOST.'/uk'), 'POST /uk');
        $this->assertOwn404($this->post(self::HOST.'/vykup-notebooku'), 'POST to a page of a kind');
    }

    public function test_the_host_is_the_one_the_proxy_in_front_was_asked_for(): void
    {
        $this->assertOwn404($this->get('http://127.0.0.1/admin/login', ['X-Forwarded-Host' => 'buyout.test', 'X-Forwarded-Proto' => 'https']), 'behind a proxy');
        BuyoutSite::save(['legal_name' => 'Jan Test', 'email' => 'vykup@example.com']);
        $page = $this->get('http://127.0.0.1/', ['X-Forwarded-Host' => 'buyout.test', 'X-Forwarded-Proto' => 'https'])->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="https://buyout.test/">', $page);
    }

    /** The tunnel passes this header on as a visitor wrote it: it must not turn the page's domain into the shop. */
    public function test_a_visitor_cannot_call_the_shop_up_on_the_buyout_domain(): void
    {
        BuyoutSite::save(['legal_name' => 'Jan Test', 'email' => 'vykup@example.com']);
        foreach (['localhost', 'shop.example.com', 'not a host'] as $claimed) {
            foreach (['/admin/login', '/catalog', '/up'] as $address) {
                $this->assertOwn404($this->get(self::HOST.$address, ['X-Forwarded-Host' => $claimed]), $address.' as '.$claimed);
            }
            $page = $this->get(self::HOST.'/', ['X-Forwarded-Host' => $claimed])->assertOk();
            $this->assertNothingForeign($page, 'the page as '.$claimed);
            $this->assertStringContainsString('<link rel="canonical" href="http://buyout.test/">', $page->getContent());
        }
        $this->assertOwn404($this->get('http://www.buyout.test/admin/login', ['X-Forwarded-Host' => 'localhost']), 'www');
    }

    /** The other way round: asked for by a header on the shop's domain, the page is not there, and the shop is. */
    public function test_a_visitor_cannot_call_the_page_up_on_another_domain(): void
    {
        foreach (['shop.example.com', 'www.shop.example.com:8080', 'machine'] as $asked) {
            foreach (['buyout.test', 'www.buyout.test', 'buyout.test, localhost'] as $claimed) {
                $page = $this->get('http://'.$asked.'/', ['X-Forwarded-Host' => $claimed])->assertOk();
                $this->assertStringNotContainsString('buyout.test', (string) $page->getContent(), $asked.' as '.$claimed);
                $this->assertNull($page->headers->get('Content-Security-Policy'), $asked.' as '.$claimed);
                $this->get('http://'.$asked.'/hotovo/V-000001', ['X-Forwarded-Host' => $claimed])->assertNotFound()->assertDontSee('data-page="error"', false);
            }
        }
    }

    /** Where nginx answers without the application, it shows three files: they are there, and say what the page would say. */
    public function test_what_the_web_server_says_by_itself_is_the_site_s_own(): void
    {
        $server = (string) file_get_contents(base_path('deploy/nginx/buyout.conf'));
        foreach (['413' => ['heavy', 'errors.photos_heavy'], '400 405 412 494' => ['lost', 'error.missing.text'], '500 502 503 504' => ['away', 'error.broken.text']] as $codes => [$file, $text]) {
            $this->assertStringContainsString("error_page {$codes} /vykup/{$file}.html;", $server);
            $page = (string) file_get_contents(public_path("vykup/{$file}.html"));
            foreach (BuyoutSite::LANGUAGES as $lang) {
                $this->assertStringContainsString(trans('buyout.'.$text, [], $lang), $page);
            }
            $this->assertDoesNotMatchRegularExpression(self::FOREIGN, $page);
            preg_match_all('~(?:src|href)="(/vykup/[^"]+)"~', $page, $named);
            $this->assertCount(3, $named[1]);
            foreach ($named[1] as $needed) {
                $this->assertFileExists(public_path($needed));
            }
        }
        // What nginx gives out carries the same headers as the application's answers, on its error pages too.
        preg_match_all('/^    location \^~ \S+ \{(.+?)^    \}/ms', $server, $places);
        $this->assertCount(2, $places[1]);
        $guarded = BuyoutPage::guarded(new Response)->headers;
        foreach ($places[1] as $place) {
            foreach (['Content-Security-Policy', 'X-Content-Type-Options', 'X-Frame-Options', 'Referrer-Policy'] as $header) {
                $this->assertMatchesRegularExpression('/add_header '.$header.' "?'.preg_quote((string) $guarded->get($header), '/').'"? always;/', $place);
            }
        }
        // More than PHP takes has to reach the application: it answers in the visitor's language.
        preg_match('/client_max_body_size (\d+)m;/', $server, $taken);
        preg_match('/post_max_size\] = (\d+)M/', (string) file_get_contents(base_path('deploy/php-fpm/ningredy.conf')), $read);
        $this->assertGreaterThan((int) $read[1], (int) $taken[1]);
    }

    public function test_other_spellings_of_the_domain_never_show_the_shop(): void
    {
        foreach (['http://www.buyout.test/', 'http://BUYOUT.test/catalog', 'http://buyout.test./', 'http://buyout.test:8080/admin/login'] as $address) {
            $this->assertOwn404($this->get($address), $address);
        }
    }

    public function test_the_buyout_addresses_do_not_exist_on_the_shop_s_host(): void
    {
        foreach (['/uk', '/en', '/hotovo/V-000001', ...$this->kindPages()] as $address) {
            $this->get('http://localhost'.$address)->assertNotFound();
        }
        $this->post('http://localhost/', ['kind' => 'notebook'])->assertStatus(405);
        $this->assertStringNotContainsString('/hotovo/', $this->get('http://localhost/robots.txt')->assertOk()->getContent());
        $this->assertStringNotContainsString('buyout', $this->get('http://localhost/sitemap.xml')->assertOk()->getContent());
        $this->get('http://localhost/')->assertOk()->assertDontSee(trans('buyout.brand', [], 'cs'));
    }

    public function test_without_a_configured_host_there_is_no_such_site(): void
    {
        config(['buyout.host' => '']);
        $router = new Router(app('events'), app());
        Route::swap($router);
        require base_path('routes/buyout.php');

        $this->assertSame([], array_map(fn (RouteOfApp $route): string => $route->uri(), $router->getRoutes()->getRoutes()));
        $this->assertFalse(BuyoutSite::serves(Request::create(self::HOST.'/')));
        $this->assertFalse(BuyoutSite::serves(Request::create('http://www./')));
    }

    public function test_a_failure_on_the_page_is_told_in_its_own_words(): void
    {
        // Even where the shop shows its developers what broke.
        config(['app.debug' => true]);
        Exceptions::fake();
        Event::listen('eloquent.creating: '.BuyoutRequest::class, fn () => throw new RuntimeException('a secret of the shop'));
        BuyoutSite::save(['legal_name' => 'Jan Test', 'email' => 'vykup@example.com']);
        $form = ['lang' => 'en', 'started' => BuyoutStamp::make(), 'kind' => 'phone', 'model' => 'Nokia 3310', 'condition' => 'works',
            'handover' => 'post', 'name' => 'Eva', 'email' => 'eva@example.com'];
        $this->travel(10)->seconds();

        $answer = $this->post(self::HOST.'/', $form)->assertStatus(500)->assertSee('Something went wrong')->assertDontSee('secret');
        $this->assertNothingForeign($answer, 'a failure');

        // With the settings themselves out of reach there is still an answer, and still not the shop's.
        Schema::drop('app_settings');
        $this->assertNothingForeign($this->get(self::HOST.'/')->assertStatus(500), 'no database');
    }

    public function test_maintenance_is_told_by_the_page_and_not_by_the_shop(): void
    {
        // Not `artisan down`: its mark is a file, and tests running beside this one would find the shop closed.
        $this->mock(MaintenanceMode::class, function (MockInterface $mode): void {
            $mode->shouldReceive('active')->andReturn(true);
            $mode->shouldReceive('data')->andReturn(['status' => 503]);
        });

        $answer = $this->get(self::HOST.'/')->assertStatus(503)->assertSee(trans('buyout.error.away.title', [], 'cs'));
        $this->assertNothingForeign($answer, 'maintenance');
    }

    public function test_an_error_page_speaks_the_language_of_its_address(): void
    {
        $this->get(self::HOST.'/en/nothing')->assertNotFound()->assertSee(trans('buyout.error.missing.title', [], 'en'))->assertSee('href="/en"', false);
        $this->get(self::HOST.'/uk/nothing')->assertNotFound()->assertSee(trans('buyout.error.missing.title', [], 'uk'));
        $this->get(self::HOST.'/nothing')->assertNotFound()->assertSee(trans('buyout.error.missing.title', [], 'cs'));
    }

    /** @return list<string> the pages of a kind each, in every language */
    private function kindPages(): array
    {
        return array_merge(...array_map(fn (string $page): array => array_map(fn (string $lang): string => BuyoutKindPages::path($lang, $page), BuyoutSite::LANGUAGES), BuyoutKindPages::keys()));
    }

    private function assertOwn404(TestResponse $answer, string $what): void
    {
        $this->assertSame(404, $answer->getStatusCode(), $what);
        $this->assertStringContainsString('data-page="error"', (string) $answer->getContent(), $what);
        $this->assertNothingForeign($answer, $what);
    }

    private function assertNothingForeign(TestResponse $answer, string $what): void
    {
        $this->assertNull($answer->headers->get('Set-Cookie'), $what);
        $this->assertSame([], $answer->headers->getCookies(), $what);
        $this->assertDoesNotMatchRegularExpression(self::FOREIGN, (string) $answer->getContent(), $what);
        $this->assertDoesNotMatchRegularExpression(self::FOREIGN, (string) $answer->headers, $what);
    }
}
