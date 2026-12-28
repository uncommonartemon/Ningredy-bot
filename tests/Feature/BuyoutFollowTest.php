<?php

namespace Tests\Feature;

use App\Jobs\TellOfSellerAnswer;
use App\Models\AppSetting;
use App\Models\BuyoutRequest;
use App\Services\Buyout\BuyoutLink;
use App\Services\Buyout\BuyoutProgress;
use App\Services\Buyout\BuyoutSite;
use App\Services\Buyout\BuyoutStamp;
use App\Services\Buyout\SellerAnswer;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/**
 * The page a seller follows a request by (decision of 2026-12-24): what it shows at each stage, what may be answered there,
 * and that its secret address is the only way in and goes nowhere by itself.
 */
class BuyoutFollowTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://buyout.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => 'test-token', 'services.telegram.allowed_user_ids' => ['111']]);
        AppSetting::put(AppSetting::TELEGRAM_PROXY_URL, 'https://shop.example.com');
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        BuyoutSite::save(['legal_name' => 'Jan Test', 'email' => 'vykup@example.com']);
    }

    public function test_every_request_gets_a_key_of_its_own_and_the_number_opens_nothing(): void
    {
        [$one, $two] = [$this->offer(), $this->offer()];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $one->link_key);
        $this->assertNotSame($one->link_key, $two->link_key);
        $this->assertSame(hash('sha256', $one->link_key), $one->link_hash);

        $this->page($one)->assertOk()->assertSee('V-000001')->assertDontSee('V-000002');
        foreach (['V-000001', '1', $one->link_hash] as $guess) {
            $this->get(self::HOST.'/nabidka/'.$guess)->assertNotFound();
            $this->get(self::HOST.'/hotovo/'.$guess)->assertNotFound();
        }
    }

    public function test_requests_from_before_the_link_get_a_key_and_no_new_date(): void
    {
        $old = $this->offer(['status' => BuyoutRequest::OFFERED, 'offer_price' => 3500]);
        $new = $this->offer();
        $migration = require database_path('migrations/2026_12_24_200000_add_the_sellers_link_to_buyout_requests.php');
        $migration->down();
        DB::table('buyout_requests')->update(['updated_at' => '2026-12-01 10:00:00']);
        $migration->up();

        $this->assertNotSame($old->refresh()->link_key, $new->refresh()->link_key);
        foreach ([$old, $new] as $request) {
            $this->assertSame($request->id, BuyoutLink::find((string) $request->link_key)?->id);
            $this->assertSame('2026-12-01 10:00:00', $request->updated_at->format('Y-m-d H:i:s'));
        }
        $this->assertSame('2026-12-01', $old->offered_at->format('Y-m-d'));
        $this->assertNull($new->offered_at);
    }

    /** A near miss, a far one and a text that is no key: one answer, and the same work behind it. */
    public function test_a_wrong_key_is_the_ordinary_404_however_near_it_is(): void
    {
        $key = $this->offer()->link_key;
        $asked = [];
        DB::listen(function (QueryExecuted $query) use (&$asked): void {
            if (str_contains($query->sql, 'buyout_requests')) {
                $asked[] = [$query->sql, $query->bindings];
            }
        });
        $answers = [];
        foreach ([substr($key, 0, -1).($key[31] === '0' ? '1' : '0'), str_repeat('0', 32), strtoupper($key).'x', 'x', $key.'%00', '%ff%fe', '%3Cscript%3E', str_repeat('a', 5000)] as $guess) {
            $answer = $this->get(self::HOST.'/nabidka/'.$guess)->assertNotFound();
            $answers[] = $answer->getContent();
            $this->assertSecret($answer);
        }
        $this->assertCount(1, array_unique($answers));
        $this->assertSame($this->get(self::HOST.'/no-such-page')->assertNotFound()->getContent(), $answers[0]);
        // Looked up by the hash alone, so neither the time nor a failed query tells of the key.
        // Bytes that are no text fit no route at all, so one of the eight asks for nothing.
        $this->assertCount(7, $asked);
        $this->assertCount(1, array_unique(array_column($asked, 0)));
        foreach ($asked as [, $bindings]) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $bindings[0]);
        }
        $this->assertStringNotContainsString($key, (string) json_encode($asked));
    }

    public function test_keys_cannot_be_tried_in_bulk_from_one_network(): void
    {
        $offer = $this->offer();
        for ($try = 1; $try <= 30; $try++) {
            $this->from6('2001:db8:aaaa:1::'.dechex($try))->get(self::HOST.'/nabidka/'.BuyoutLink::make())->assertNotFound();
        }
        // Even the right key waits then, in the page's own words, and the refusal keeps the secret headers.
        $refused = $this->from6('2001:db8:aaaa:1::ffff')->get(self::HOST.BuyoutLink::path('en', $offer->link_key))->assertStatus(429)
            ->assertSee(trans('buyout.error.limited.title', [], 'en'));
        $this->assertSecret($refused);
        $this->from6('2001:db8:aaaa:1::ffff')->get(self::HOST.'/hotovo/'.$offer->link_key)->assertStatus(429);
        $this->from6('2001:db8:aaaa:2::1')->get(self::HOST.'/nabidka/'.$offer->link_key)->assertOk();
    }

    public function test_answers_have_a_smaller_count(): void
    {
        $offer = $this->offer();
        for ($try = 1; $try <= 8; $try++) {
            $this->answer($offer, ['do' => 'withdraw', 'started' => 'x'])->assertStatus(422);
        }
        $this->answer($offer, ['do' => 'withdraw'])->assertStatus(429);
        $this->assertSame(BuyoutRequest::NEW, $offer->refresh()->status);
    }

    public function test_no_answer_with_a_key_in_its_address_is_kept_indexed_or_told_on(): void
    {
        $offer = $this->offer(['status' => BuyoutRequest::OFFERED, 'offer_price' => 3500]);
        foreach (['/nabidka/', '/uk/nabidka/', '/en/nabidka/', '/hotovo/'] as $place) {
            $page = $this->get(self::HOST.$place.$offer->link_key)->assertOk()->assertSee('noindex');
            $this->assertSecret($page);
            $this->assertNull($page->headers->get('Set-Cookie'));
        }
        $this->assertSecret($this->answer($offer, ['do' => 'agree', 'price' => '3500.00'])->assertStatus(422));
        $this->assertSecret($this->answer($offer, ['do' => 'withdraw'])->assertStatus(303));
        // Too much sent, and a failure of the server itself.
        $this->assertSecret($this->call('POST', self::HOST.'/nabidka/'.$offer->link_key, server: ['CONTENT_LENGTH' => 1024 ** 4])->assertStatus(413)->assertDontSee('<form', false));
        Schema::drop('buyout_requests');
        Exceptions::fake();
        $this->assertSecret($this->get(self::HOST.'/nabidka/'.$offer->link_key)->assertStatus(500));

        foreach (['/robots.txt', '/sitemap.xml'] as $public) {
            $this->assertStringNotContainsString('nabidka', $this->get(self::HOST.$public)->getContent());
        }
        // The public page keeps its own headers.
        $this->assertSame('same-origin', $this->get(self::HOST.'/')->headers->get('Referrer-Policy'));
    }

    public function test_the_web_server_writes_no_line_with_a_key(): void
    {
        $server = (string) file_get_contents(base_path('deploy/nginx/buyout.conf'));
        $this->assertSame(substr_count($server, "\nserver {"), substr_count($server, "\n    access_log off;"));
        $this->assertSame(1, preg_match('/^    location ~ (\S+) \{\n(.+?)^    \}/ms', $server, $place));
        $this->assertStringContainsString('error_log /dev/null crit;', $place[2]);
        $this->assertStringContainsString('fastcgi_pass', $place[2]);
        foreach (['/nabidka/', '/uk/nabidka/', '/en/nabidka/', '/hotovo/'] as $address) {
            $this->assertSame(1, preg_match('~'.$place[1].'~', $address.BuyoutLink::make()), $address);
        }
        $this->assertSame(0, preg_match('~'.$place[1].'~', '/uk'));
    }

    public function test_the_page_names_no_person_and_a_preview_of_the_link_no_offer(): void
    {
        $offer = $this->offer(['status' => BuyoutRequest::OFFERED, 'offer_price' => 3500, 'city' => 'Ukázkov', 'phone' => '+420 777 000 111', 'description' => 'volejte Evě',
            'details' => ['specs' => 'byt 12'], 'note' => 'nedávat víc', 'quantity' => 3]);
        foreach (BuyoutSite::LANGUAGES as $lang) {
            $page = $this->page($offer, $lang)->assertOk()->getContent();
            // The key of the link and the stamp of the page are random letters and digits: any short number may stand in them.
            $read = (string) preg_replace('/(name="started" value=")[^"]*/', '$1', str_replace($offer->link_key, '', $page));
            $this->assertNotSame($page, $read);
            foreach (['Eva', 'Evě', 'eva@', '777', 'Ukázkov', 'byt 12', 'nedávat', '5000', "5\u{00A0}000"] as $private) {
                $this->assertStringNotContainsString($private, $read, $private);
            }
            foreach (['V-000001', 'Lenovo ThinkPad T14', trans('buyout.form.kinds.notebook', [], $lang), trans('buyout.form.conditions.defects', [], $lang), "3\u{00A0}500\u{00A0}Kč",
                trans_choice('buyout.follow.pieces', 3, [], $lang), BuyoutProgress::day(now(), $lang), '<html lang="'.$lang.'">'] as $said) {
                $this->assertStringContainsString($said, $page, $lang.': '.$said);
            }
            // What a messenger reads for its preview: the title, and in it neither the number nor the price.
            $head = (string) strstr($page, '</head>', true);
            $this->assertDoesNotMatchRegularExpression('/og:|description|canonical|V-000001|3.500|ThinkPad|'.$offer->link_key.'/u', $head);
            $this->assertStringNotContainsString(' style=', $page);
        }
        // The language is the address's, whatever page it was opened from.
        $this->get(self::HOST.'/nabidka/'.$offer->link_key, ['Referer' => self::HOST.'/uk'])->assertSee('<html lang="cs">', false);
    }

    public function test_each_stage_says_what_comes_next_and_marks_its_step(): void
    {
        $offered = ['offer_price' => 3500, 'offered_at' => now()];
        foreach ([
            ['new', ['status' => BuyoutRequest::NEW], 'looking', ['withdraw']],
            ['offered', ['status' => BuyoutRequest::OFFERED, ...$offered], 'offered', ['agree', 'decline', 'withdraw']],
            ['again', ['status' => BuyoutRequest::OFFERED, ...$offered, 'arrived_at' => now()], 'again', ['agree', 'decline']],
            ['agreed', ['status' => BuyoutRequest::AGREED, ...$offered], 'agreed', ['withdraw']],
            ['arrived', ['status' => BuyoutRequest::ARRIVED, ...$offered], 'arrived', []],
            ['bought', ['status' => BuyoutRequest::BOUGHT, ...$offered], 'bought', []],
            ['declined', ['status' => BuyoutRequest::DECLINED], 'declined', []],
            ['refused', ['status' => BuyoutRequest::WITHDRAWN, 'seller_answer' => BuyoutRequest::SAID_NO, ...$offered], 'refused', []],
            ['withdrawn', ['status' => BuyoutRequest::WITHDRAWN, 'seller_answer' => BuyoutRequest::TOOK_BACK], 'withdrawn', []],
            // Marked as offered with no price: nothing to agree to.
            ['new', ['status' => BuyoutRequest::OFFERED], 'looking', ['withdraw']],
        ] as [$stage, $change, $step, $answers]) {
            $offer = $this->offer($change);
            foreach (BuyoutSite::LANGUAGES as $lang) {
                Cache::flush();
                $page = html_entity_decode((string) $this->page($offer, $lang)->assertOk()->getContent(), ENT_QUOTES | ENT_HTML5);
                $this->assertStringContainsString('data-stage="'.$stage.'"', $page);
                $this->assertStringContainsString(trans("buyout.follow.states.{$stage}.title", [], $lang), $page);
                $this->assertStringContainsString(trans("buyout.follow.states.{$stage}.text", [], $lang), $page);
                preg_match_all('/<li class="\w+"\s+aria-current="step"\s*>([^<]+)</', $page, $current);
                $this->assertSame([trans('buyout.follow.steps.'.$step, [], $lang)], $current[1], $stage);
                preg_match_all('/name="do" value="(\w+)"/', $page, $offers);
                $this->assertSame($answers, $offers[1], $stage);
                // Every form works without a script: sent by POST, with the stamp.
                $this->assertSame(count($answers), preg_match_all('/<form[^>]*method="post"/', $page));
                $this->assertSame(count($answers), substr_count($page, 'name="started"'));
            }
        }
    }

    public function test_terms_and_addresses_are_said_where_they_belong_and_only_when_set(): void
    {
        $offer = $this->offer();
        $says = fn (): string => html_entity_decode((string) $this->page($offer->refresh())->getContent(), ENT_QUOTES | ENT_HTML5);
        $this->assertStringNotContainsString('class="facts"', $says());
        BuyoutSite::save(['reply_hours' => 24, 'offer_days' => 14, 'postage' => 'shop', 'payout' => ['transfer'], 'payout_days' => 3, 'return_cost' => 'shop', 'parcels' => 'Balíková 3, Brno']);
        $this->assertStringContainsString("Odpovíme do 24\u{00A0}hodin", $says());

        $offer->update(['offer_price' => 3500]);
        $last = 'Cena platí do '.BuyoutProgress::day(now()->addDays(14), 'cs').'.';
        $this->assertStringContainsString($last, $says());
        $this->assertStringNotContainsString('Balíková', $says());

        $offer->update(['status' => BuyoutRequest::AGREED]);
        foreach (['Balíková 3, Brno', 'Na balík napište číslo V-000001', trans('buyout.terms.postage.shop', [], 'cs'), trans('buyout.terms.payout.transfer', [], 'cs')] as $said) {
            $this->assertStringContainsString($said, $says());
        }
        $this->assertStringNotContainsString($last, $says());
        // The public page never names that address.
        $this->get(self::HOST.'/')->assertOk()->assertDontSee('Balíková');

        BuyoutSite::save(['parcels' => '', 'postage' => null, 'payout' => []]);
        $this->assertStringContainsString(trans('buyout.follow.where.post_later', [], 'cs'), $says());
        $this->assertStringNotContainsString(trans('buyout.terms.postage.shop', [], 'cs'), $says());

        // Who brings the thing in person is given that address, and not the one for parcels.
        BuyoutSite::save(['parcels' => 'Balíková 3, Brno', 'visits' => 'Testovací 1, Praha']);
        $offer->update(['handover' => BuyoutRequest::PERSON]);
        $this->assertStringContainsString('Testovací 1, Praha', strstr($says(), '<footer', true));
        $this->assertStringNotContainsString('Balíková', $says());

        $offer->update(['status' => BuyoutRequest::ARRIVED]);
        $this->assertStringContainsString(trans('buyout.terms.return.shop', [], 'cs'), $says());
    }

    public function test_a_seller_agrees_to_the_price_and_the_operators_hear_of_it(): void
    {
        $offer = $this->offer(['status' => BuyoutRequest::OFFERED, 'offer_price' => 3500]);
        $this->answer($offer, ['do' => 'agree', 'price' => '3500.00', 'agreed' => '1'], 'en')->assertStatus(303)
            ->assertHeader('Location', self::HOST.'/en/nabidka/'.$offer->link_key);

        $this->assertSame([BuyoutRequest::AGREED, BuyoutRequest::SAID_YES], [$offer->refresh()->status, $offer->seller_answer]);
        $this->assertSame(["✅ V-000001: продавец согласен с ценой\nНаша цена: 3\u{00A0}500\u{00A0}Kč\nhttps://shop.example.com/admin/buyout-requests/1"], $this->told());

        // The same press once more, from a double click or a second tab: nothing new happens and nobody is told twice.
        $this->answer($offer, ['do' => 'agree', 'price' => '3500.00', 'agreed' => '1'])->assertStatus(303);
        $this->assertCount(1, $this->told());
    }

    public function test_opening_the_page_or_a_stray_press_agrees_to_nothing(): void
    {
        $offer = $this->offer(['status' => BuyoutRequest::OFFERED, 'offer_price' => 3500]);
        $this->get(self::HOST.'/nabidka/'.$offer->link_key.'?do=agree&agreed=1&price=3500.00&started='.$this->stamp($offer))->assertOk();
        $this->call('HEAD', self::HOST.'/nabidka/'.$offer->link_key.'?do=agree&agreed=1')->assertOk();
        $this->answer($offer, ['do' => 'agree', 'price' => '3500.00'])->assertStatus(422)->assertSee(trans('buyout.follow.errors.tick', [], 'cs'));
        $this->answer($offer, ['do' => ['agree']])->assertStatus(422);
        $this->answer($offer, [])->assertStatus(422);
        $this->put(self::HOST.'/nabidka/'.$offer->link_key)->assertNotFound();

        $this->assertSame(BuyoutRequest::OFFERED, $offer->refresh()->status);
        $this->assertSame([], $this->told());
    }

    /** Another site can post here only by the secret address, and then it still has no stamp of this very page. */
    public function test_a_post_without_the_page_s_own_fresh_stamp_changes_nothing(): void
    {
        [$offer, $other] = [$this->offer(['status' => BuyoutRequest::OFFERED, 'offer_price' => 3500]), $this->offer()];
        $agree = ['do' => 'agree', 'price' => '3500.00', 'agreed' => '1'];
        $public = BuyoutStamp::make();
        $fresh = BuyoutStamp::make(SellerAnswer::stampOf($offer));
        $this->answer($offer, [...$agree, 'started' => $fresh])->assertStatus(422)->assertSee(trans('buyout.errors.too_soon', [], 'cs'))->assertSee($fresh);
        $this->travel(10)->seconds();
        foreach (['', 'made up', $public, $this->stamp($other), ['x']] as $forged) {
            $this->answer($offer, [...$agree, 'started' => $forged])->assertStatus(422)->assertSee(trans('buyout.errors.stale', [], 'cs'));
        }
        $this->travel(25)->hours();
        Cache::flush();
        $this->answer($offer, [...$agree, 'started' => $fresh])->assertStatus(422)->assertSee(trans('buyout.errors.stale', [], 'cs'))->assertDontSee($fresh);
        $this->assertSame(BuyoutRequest::OFFERED, $offer->refresh()->status);

        // Nor is a stamp of this page one for the public form.
        $this->postJson(self::HOST.'/', ['kind' => 'phone', 'started' => $this->stamp($offer)])->assertStatus(422)->assertJsonPath('errors.form.0', trans('buyout.errors.stale_script', [], 'cs'));
        $this->post(self::HOST.'/nabidka/'.BuyoutLink::make(), [...$agree, 'started' => $this->stamp($offer)])->assertNotFound();
    }

    public function test_a_price_that_ran_out_is_not_agreed_to(): void
    {
        BuyoutSite::save(['offer_days' => 14]);
        $offer = $this->offer(['status' => BuyoutRequest::OFFERED, 'offer_price' => 3500]);
        $agree = ['do' => 'agree', 'price' => '3500.00', 'agreed' => '1'];
        // The last day is whole.
        $this->travelTo($offer->offered_at->copy()->addDays(14)->setTime(23, 50));
        $this->page($offer)->assertSee('data-stage="offered"', false);
        $stamp = $this->stamp($offer);
        $this->travel(11)->minutes();

        $this->page($offer)->assertSee('data-stage="expired"', false)->assertDontSee('value="agree"', false)->assertSee(trans('buyout.follow.states.expired.text', [], 'cs'), false);
        foreach (['agree', 'decline'] as $do) {
            $this->answer($offer, [...$agree, 'do' => $do, 'started' => $stamp])->assertStatus(409)->assertSee(trans('buyout.follow.errors.expired', [], 'cs'));
        }
        $this->assertSame(BuyoutRequest::OFFERED, $offer->refresh()->status);
        // The same price named again stands for its whole term again.
        $offer->update(['offered_at' => now()]);
        $this->answer($offer, $agree)->assertStatus(303);
        $this->assertSame(BuyoutRequest::AGREED, $offer->refresh()->status);
    }

    public function test_the_price_agreed_to_is_the_one_that_was_seen(): void
    {
        $offer = $this->offer(['status' => BuyoutRequest::OFFERED, 'offer_price' => 3500]);
        $stamp = $this->stamp($offer);
        BuyoutRequest::query()->find($offer->id)->update(['offer_price' => 3000]);
        foreach (['agree', 'decline'] as $do) {
            $this->answer($offer, ['do' => $do, 'price' => '3500.00', 'agreed' => '1', 'started' => $stamp])->assertStatus(409)
                ->assertSee(trans('buyout.follow.errors.price_changed', [], 'cs'))->assertSee("3\u{00A0}000\u{00A0}Kč")->assertSee('name="price" value="3000.00"', false);
        }
        foreach (['', '3000', '0', ['3000.00']] as $named) {
            $this->answer($offer, ['do' => 'agree', 'price' => $named, 'agreed' => '1'])->assertStatus(409);
        }
        $this->assertSame([BuyoutRequest::OFFERED, null], [$offer->refresh()->status, $offer->seller_answer]);
    }

    /** The shop writes between the moment the page read the row and the moment it writes: the answer is not laid over it. */
    public function test_a_change_in_the_very_moment_of_the_answer_wins(): void
    {
        foreach ([[['offer_price' => 3000], 'price_changed'], [['status' => BuyoutRequest::DECLINED], 'changed'], [['offered_at' => '2026-01-01 00:00:00'], 'changed']] as [$meanwhile, $said]) {
            $offer = $this->offer(['status' => BuyoutRequest::OFFERED, 'offer_price' => 3500]);
            $stamp = $this->stamp($offer);
            $done = false;
            BuyoutRequest::retrieved(function (BuyoutRequest $read) use ($offer, $meanwhile, &$done): void {
                if (! $done && $read->id === $offer->id) {
                    $done = true;
                    DB::table('buyout_requests')->where('id', $offer->id)->update($meanwhile);
                }
            });
            $this->answer($offer, ['do' => 'agree', 'price' => '3500.00', 'agreed' => '1', 'started' => $stamp])->assertStatus(409)->assertSee(trans('buyout.follow.errors.'.$said, [], 'cs'));
            $this->assertTrue($done);
            $this->assertNotSame(BuyoutRequest::AGREED, $offer->refresh()->status);
            $this->assertNull($offer->seller_answer);
        }
        $this->assertSame([], $this->told());
    }

    public function test_two_tabs_do_not_answer_over_each_other(): void
    {
        $offer = $this->offer(['status' => BuyoutRequest::OFFERED, 'offer_price' => 3500]);
        $this->answer($offer, ['do' => 'agree', 'price' => '3500.00', 'agreed' => '1'])->assertStatus(303);
        $this->answer($offer, ['do' => 'decline', 'price' => '3500.00'])->assertStatus(409)->assertSee(trans('buyout.follow.errors.changed', [], 'cs'))->assertSee('data-stage="agreed"', false);
        $this->answer($offer, ['do' => 'withdraw'])->assertStatus(303);
        $this->answer($offer, ['do' => 'agree', 'price' => '3500.00', 'agreed' => '1'])->assertStatus(409)->assertSee('data-stage="withdrawn"', false);
        $this->assertSame([BuyoutRequest::WITHDRAWN, BuyoutRequest::TOOK_BACK], [$offer->refresh()->status, $offer->seller_answer]);
        $this->assertCount(2, $this->told());
    }

    public function test_a_price_is_declined_and_the_reason_stays_in_the_admin(): void
    {
        $offer = $this->offer(['status' => BuyoutRequest::OFFERED, 'offer_price' => 3500, 'note' => 'naše poznámka']);
        $this->answer($offer, ['do' => 'decline', 'price' => '3500.00', 'reason' => str_repeat('x', 501)])->assertStatus(422)
            ->assertSee(trans('buyout.follow.errors.reason_long', [], 'cs'))->assertSee(str_repeat('x', 501));
        $this->answer($offer, ['do' => 'decline', 'price' => '3500.00', 'reason' => "Málo,\r\nEva 777\u{202E} <b>"])->assertStatus(303);

        $this->assertSame([BuyoutRequest::WITHDRAWN, BuyoutRequest::SAID_NO, "Málo,\nEva 777 <b>", 'naše poznámka'],
            [$offer->refresh()->status, $offer->seller_answer, $offer->seller_reason, $offer->note]);
        $this->assertStringContainsString("❌ V-000001: продавец отказался от цены\nНаша цена: 3\u{00A0}500\u{00A0}Kč\nОставил причину", $this->told()[0]);
        $this->assertDoesNotMatchRegularExpression('/Eva|777|Málo|'.$offer->link_key.'/u', $this->told()[0]);
    }

    public function test_an_offer_is_withdrawn_only_until_the_thing_is_with_the_shop(): void
    {
        foreach ([['status' => BuyoutRequest::NEW], ['status' => BuyoutRequest::OFFERED, 'offer_price' => 3500], ['status' => BuyoutRequest::AGREED, 'offer_price' => 3500]] as $change) {
            $offer = $this->offer($change);
            $this->answer($offer, ['do' => 'withdraw', 'reason' => 'not asked for'])->assertStatus(303);
            $this->assertSame([BuyoutRequest::WITHDRAWN, null], [$offer->refresh()->status, $offer->seller_reason]);
        }
        Cache::flush();
        foreach ([[['status' => BuyoutRequest::ARRIVED], 'arrived'], [['status' => BuyoutRequest::OFFERED, 'offer_price' => 3000, 'arrived_at' => now()], 'arrived'],
            [['status' => BuyoutRequest::DECLINED], 'changed'], [['status' => BuyoutRequest::BOUGHT], 'changed']] as [$change, $said]) {
            $offer = $this->offer($change);
            $this->answer($offer, ['do' => 'withdraw'])->assertStatus(409)->assertSee(trans('buyout.follow.errors.'.$said, [], 'cs'));
            $this->assertSame($change['status'], $offer->refresh()->status);
        }
    }

    public function test_another_price_after_the_check_is_agreed_to_again_and_the_thing_stays_here(): void
    {
        $offer = $this->offer(['status' => BuyoutRequest::ARRIVED, 'offer_price' => 3500, 'seller_answer' => BuyoutRequest::SAID_YES]);
        $offer->update(['offer_price' => 2500]);
        $this->assertSame(BuyoutRequest::OFFERED, $offer->refresh()->status);
        $this->assertNotNull($offer->arrived_at);

        $this->answer($offer, ['do' => 'agree', 'price' => '2500.00', 'agreed' => '1'])->assertStatus(303);
        $this->assertSame(BuyoutRequest::ARRIVED, $offer->refresh()->status);
        $this->assertStringContainsString('Техника у нас.', $this->told()[0]);

        $offer->update(['offer_price' => 2000]);
        $this->answer($offer, ['do' => 'decline', 'price' => '2000.00'])->assertStatus(303);
        $this->assertStringContainsString('её надо вернуть', $this->told()[1]);
    }

    /** Whoever writes a price - the admin, the chat - an agreement to another one does not stand for it. */
    public function test_the_shop_s_changes_date_the_steps(): void
    {
        $offer = $this->offer(['status' => BuyoutRequest::OFFERED, 'offer_price' => 3500]);
        $this->assertNotNull($first = $offer->offered_at);
        $this->travel(2)->days();
        $offer->update(['note' => 'x']);
        $this->assertTrue($first->equalTo($offer->refresh()->offered_at));

        $offer->update(['status' => BuyoutRequest::AGREED]);
        $offer->update(['offer_price' => 3000]);
        $this->assertSame(BuyoutRequest::OFFERED, $offer->refresh()->status);
        $this->assertTrue($offer->offered_at->greaterThan($first));

        $offer->update(['status' => BuyoutRequest::ARRIVED]);
        $this->assertNotNull($offer->refresh()->arrived_at);
        $offer->update(['status' => BuyoutRequest::NEW]);
        $this->assertSame([null, null], [$offer->refresh()->offered_at, $offer->arrived_at]);
    }

    public function test_what_people_wrote_is_shown_as_text(): void
    {
        $offer = $this->offer(['model' => '<img src=x onerror=alert(1)>', 'status' => BuyoutRequest::OFFERED, 'offer_price' => 3500,
            'seller_message' => "Ahoj <script>alert(2)</script>\nřádek"]);
        $this->page($offer)->assertSee('&lt;img src=x onerror=alert(1)&gt;', false)->assertDontSee('<img src=x', false)
            ->assertSee("Ahoj &lt;script&gt;alert(2)&lt;/script&gt;<br />\nřádek", false)->assertDontSee('<script>alert', false);
        // A reason that comes back into its field is text as well.
        $this->answer($offer, ['do' => 'decline', 'price' => '3500.00', 'reason' => '</textarea><script>'.str_repeat('y', 600)])->assertStatus(422)->assertDontSee('</textarea><script>', false);
        // Begun anew, the page says nothing of an older price.
        $offer->update(['status' => BuyoutRequest::NEW]);
        $this->page($offer)->assertDontSee('Ahoj')->assertDontSee("3\u{00A0}500");
    }

    public function test_a_failed_answer_writes_neither_the_reason_nor_the_key_into_the_log(): void
    {
        Exceptions::fake();
        $offer = $this->offer(['status' => BuyoutRequest::OFFERED, 'offer_price' => 3500]);
        $stamp = $this->stamp($offer);
        DB::statement("CREATE TRIGGER no_answers BEFORE UPDATE ON buyout_requests BEGIN SELECT RAISE(ABORT, 'locked'); END");
        $this->assertSecret($this->answer($offer, ['do' => 'decline', 'price' => '3500.00', 'reason' => 'Eva 777', 'started' => $stamp])->assertStatus(500));
        Exceptions::assertReported(fn (RuntimeException $told): bool => ! preg_match('/Eva|777|'.$offer->link_key.'/', $told->getMessage().$told->getPrevious()?->getMessage()));
    }

    public function test_the_key_is_in_no_copy_of_the_row_and_no_message(): void
    {
        $offer = $this->offer();
        $this->assertSame([], array_intersect(['link_key', 'link_hash'], array_keys($offer->refresh()->toArray())));
        $this->assertStringNotContainsString($offer->link_key, serialize(new TellOfSellerAnswer($offer->id, 'agree', 3500)));
        // Nor can a form of the site or a plan of the chat choose one.
        $this->assertNotContains('link_key', $offer->getFillable());
    }

    public function test_every_sentence_of_the_page_stands_in_the_three_dictionaries(): void
    {
        foreach (BuyoutSite::LANGUAGES as $lang) {
            $said = (array) trans('buyout.follow', [], $lang);
            $this->assertSame(array_keys(Arr::dot((array) trans('buyout.follow', [], 'cs'))), array_keys(Arr::dot($said)));
            foreach (SellerAnswer::MOVED as $error) {
                $this->assertArrayHasKey($error, $said['errors']);
            }
        }
        $this->assertSame("15.\u{00A0}ledna\u{00A0}2027", BuyoutProgress::day(now()->setDate(2027, 1, 15), 'cs'));
        $this->assertSame("15\u{00A0}січня\u{00A0}2027", BuyoutProgress::day(now()->setDate(2027, 1, 15), 'uk'));
        $this->assertSame(["3\u{00A0}500\u{00A0}Kč", "3\u{00A0}500,50\u{00A0}Kč"], [BuyoutProgress::crowns(3500), BuyoutProgress::crowns(3500.5)]);
    }

    /** @param  array<string, mixed>  $change */
    private function offer(array $change = []): BuyoutRequest
    {
        return BuyoutRequest::query()->create([...['kind' => 'notebook', 'model' => 'Lenovo ThinkPad T14', 'condition' => 'defects', 'price' => 5000,
            'handover' => 'post', 'name' => 'Eva Zkouška', 'email' => 'eva@example.com'], ...$change]);
    }

    private function page(BuyoutRequest $offer, string $lang = 'cs'): TestResponse
    {
        return $this->get(self::HOST.BuyoutLink::path($lang, $offer->link_key));
    }

    /** A stamp of the request's page, old enough to be a person's. */
    private function stamp(BuyoutRequest $offer): string
    {
        $stamp = BuyoutStamp::make(SellerAnswer::stampOf($offer));
        $this->travel(10)->seconds();

        return $stamp;
    }

    /** @param  array<string, mixed>  $fields */
    private function answer(BuyoutRequest $offer, array $fields, string $lang = 'cs'): TestResponse
    {
        return $this->post(self::HOST.BuyoutLink::path($lang, $offer->link_key), [...$fields, 'started' => $fields['started'] ?? $this->stamp($offer)]);
    }

    private function from6(string $address): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $address]);
    }

    /** @return list<string> */
    private function told(): array
    {
        return Http::recorded()->map(fn (array $sent): HttpRequest => $sent[0])->filter(fn (HttpRequest $sent): bool => str_ends_with($sent->url(), '/sendMessage'))
            ->map(fn (HttpRequest $sent): string => (string) $sent['text'])->values()->all();
    }

    private function assertSecret(TestResponse $answer): void
    {
        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $answer->headers->get('Referrer-Policy'));
        $this->assertStringContainsString('noindex', (string) $answer->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString("default-src 'none'", (string) $answer->headers->get('Content-Security-Policy'));
    }
}
