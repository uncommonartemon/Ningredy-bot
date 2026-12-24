<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\Login;
use App\Services\Support\MailLink;
use App\Services\Support\VisitorNetwork;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\TestCase;

/** Every limit counts an IPv6 visitor by the /64 one line is given, and an IPv4 one by the address. */
class VisitorNetworkTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_address_is_counted_by_the_line_it_belongs_to(): void
    {
        foreach (['203.0.113.9' => '203.0.113.9', '::ffff:203.0.113.9' => '203.0.113.9', '2001:db8:aaaa:1::1' => '2001:db8:aaaa:1::/64',
            '2001:DB8:aaaa:1:ffff:ffff:ffff:ffff' => '2001:db8:aaaa:1::/64', '2001:db8:aaaa:2::1' => '2001:db8:aaaa:2::/64', '' => ''] as $address => $counted) {
            $this->assertSame($counted, VisitorNetwork::ofAddress($address), $address);
        }
    }

    public function test_the_named_limits_of_the_shop_and_the_page_hold_a_whole_network(): void
    {
        $keys = function (string $limiter, string $address): array {
            $limits = RateLimiter::limiter($limiter)(Request::create('/', server: ['REMOTE_ADDR' => $address]));

            return array_map(fn (object $limit): string => $limit->key, is_array($limits) ? $limits : [$limits]);
        };
        foreach (['suggest', 'cart', 'buyout', 'buyout-link'] as $limiter) {
            $this->assertSame($keys($limiter, '2001:db8:aaaa:1::1'), $keys($limiter, '2001:db8:aaaa:1::2'), $limiter);
            $this->assertNotSame($keys($limiter, '2001:db8:aaaa:1::1'), $keys($limiter, '2001:db8:aaaa:2::1'), $limiter);
            $this->assertNotSame($keys($limiter, '203.0.113.1'), $keys($limiter, '203.0.113.2'), $limiter);
        }
    }

    public function test_a_password_is_not_guessed_from_the_next_address_of_the_same_network(): void
    {
        $try = fn (string $address) => $this->withServerVariables(['REMOTE_ADDR' => $address])
            ->post('/account/login', ['email' => 'nobody@example.test', 'password' => 'wrong-password']);
        // More than any limit of the sign-in, each from an address of its own.
        for ($tries = 1; $tries <= 12; $tries++) {
            $answer = $try('2001:db8:aaaa:1::'.dechex($tries));
        }
        $answer->assertSessionHasErrors(['email' => 'throttled']);
        $try('2001:db8:aaaa:2::1')->assertSessionHasErrors(['email' => 'credentials']);
    }

    public function test_the_admin_s_sign_in_counts_the_network_too(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $page = Livewire::test(Login::class)->fillForm(['name' => 'admin', 'password' => 'wrong-password']);
        $key = function (string $address) use ($page): string {
            request()->server->set('REMOTE_ADDR', $address);

            return (fn (): string => $this->getRateLimitKey('authenticate'))->call($page->instance());
        };

        $this->assertSame($key('2001:db8:aaaa:1::1'), $key('2001:db8:aaaa:1::2'));
        $this->assertNotSame($key('2001:db8:aaaa:1::1'), $key('2001:db8:aaaa:2::1'));
    }

    public function test_a_mail_address_in_a_link_adds_nothing_to_the_letter(): void
    {
        foreach (['eva@example.com' => 'mailto:eva@example.com', 'eva+pc@example.com' => 'mailto:eva%2Bpc@example.com',
            'victim?bcc=evil%40evil.test&body=hello@x.test' => 'mailto:victim%3Fbcc%3Devil%2540evil.test%26body%3Dhello@x.test',
            '"a@b"@x.test' => 'mailto:%22a%40b%22@x.test'] as $address => $link) {
            $this->assertSame($link, MailLink::to($address));
        }
    }
}
