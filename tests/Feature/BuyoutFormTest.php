<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\BuyoutRequest;
use App\Services\Buyout\BuyoutPhotos;
use App\Services\Buyout\BuyoutSite;
use App\Services\Buyout\BuyoutStamp;
use Illuminate\Console\Scheduling\Event as ScheduledTask;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/** What the buyout form takes, what it refuses and in which words, and whom it tells (decision of 2026-12-23). */
class BuyoutFormTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = 'http://buyout.test/';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => 'test-token', 'services.telegram.allowed_user_ids' => ['111', '222']]);
        AppSetting::put(AppSetting::TELEGRAM_PROXY_URL, 'https://shop.example.com');
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        BuyoutSite::save(['legal_name' => 'Jan Test', 'email' => 'vykup@example.com', 'visits' => 'Testovací 1, Praha']);
    }

    public function test_a_script_gets_the_number_of_the_request_it_sent(): void
    {
        $this->postJson(self::PAGE, $this->form(['price' => '12 000', 'phone' => '+420 777 000 111', 'lang' => 'uk']))
            ->assertStatus(201)->assertJson(['ok' => true, 'number' => 'V-000001'])->assertJsonStructure(['ok', 'number', 'link', 'letter']);

        $kept = BuyoutRequest::query()->sole();
        $this->assertSame(['V-000001', 'new', 'uk', 'notebook', 'Lenovo ThinkPad T14', 'defects', 12000, 'post', 'Eva Zkouška', '+420 777 000 111', 'eva@example.com'],
            [$kept->number, $kept->status, $kept->lang, $kept->kind, $kept->model, $kept->condition, $kept->price, $kept->handover, $kept->name, $kept->phone, $kept->email]);
        $this->assertNull($kept->city);
    }

    public function test_a_browser_without_scripts_is_led_to_the_thank_you_with_the_number(): void
    {
        $answer = $this->post(self::PAGE, $this->form(['lang' => 'en']))->assertStatus(303);
        $address = (string) $answer->headers->get('Location');
        $key = BuyoutRequest::query()->sole()->link_key;
        $this->assertStringStartsWith('http://buyout.test/hotovo/'.$key.'?', $address);

        // The thank-you stands in place of the form, far below the top of the page.
        $this->assertStringEndsWith('#formular', $address);

        $this->get($address)->assertOk()->assertSee(trans('buyout.sent.title', [], 'en'))->assertSee('V-000001')->assertSee('noindex')
            ->assertDontSee('<form', false)->assertDontSee('Lenovo')->assertDontSee('eva@example.com');
        // The number alone opens nothing.
        $this->get('http://buyout.test/hotovo/V-000001')->assertNotFound();
    }

    /** The link is what a person has to keep: the address itself with scripts off, and a letter with it to nobody yet. */
    public function test_the_seller_gets_the_link_of_the_request_at_once(): void
    {
        $answer = $this->postJson(self::PAGE, $this->form(['lang' => 'uk']))->assertStatus(201);
        $link = 'http://buyout.test/uk/nabidka/'.BuyoutRequest::query()->sole()->link_key;
        $this->assertSame($link, $answer->json('link'));
        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $this->assertStringStartsWith('mailto:?subject=', $answer->json('letter'));
        $this->assertStringContainsString($link, rawurldecode($answer->json('letter')));
        $this->assertStringNotContainsString('eva@', rawurldecode($answer->json('letter')));
        $this->get($link)->assertOk()->assertSee('V-000001');

        $page = $this->get((string) $this->post(self::PAGE, $this->form(['lang' => 'cs']))->headers->get('Location'))->assertOk()->getContent();
        $link = 'http://buyout.test/nabidka/'.BuyoutRequest::query()->latest('id')->first()->link_key;
        $this->assertMatchesRegularExpression('~href="'.preg_quote($link, '~').'"\s*>'.preg_quote($link, '~').'</a>~', $page);
        $this->assertStringContainsString('href="mailto:?subject=', $page);
        // What needs a script is not shown until the script shows it.
        $this->assertMatchesRegularExpression('/data-copy[^>]*hidden/', $page);
        $this->assertMatchesRegularExpression('/data-share[^>]*hidden/', $page);
    }

    public function test_a_refused_form_comes_back_with_what_was_typed_and_what_is_wrong(): void
    {
        $form = $this->form(['model' => '', 'price' => 'dva tisíce', 'description' => 'Prasklý <b>displej</b>', 'email' => '']);
        $page = $this->post(self::PAGE, [...$form, 'photos' => [UploadedFile::fake()->image('a.jpg')]])->assertStatus(422)
            ->assertSee(trans('buyout.errors.model', [], 'cs'))->assertSee(trans('buyout.errors.price', [], 'cs'))->assertSee(trans('buyout.errors.contact', [], 'cs'))
            ->assertSee(trans('buyout.form.errors_title', [], 'cs'))
            ->assertSee('Prasklý &lt;b&gt;displej&lt;/b&gt;', false)->assertSee('value="dva tisíce"', false)
            ->assertSee(trans('buyout.form.photos_again', [], 'cs'))->assertSee('action="/?lang=cs#formular"', false)->getContent();

        $this->assertMatchesRegularExpression('/value="notebook" required\s+checked/', $page);
        // Without scripts the marks are the server's: on the fields that are wrong and on no other.
        preg_match_all('/class="[^"]*\bbad\b[^"]*" data-field="(\w+)"/', $page, $marked);
        $this->assertSame(['model', 'price', 'phone'], $marked[1]);
        // The good stamp stays: a corrected form is sent within seconds.
        $this->assertStringContainsString('name="started" value="'.$form['started'].'"', $page);
        $this->assertSame(0, BuyoutRequest::query()->count());
        Http::assertNothingSent();
    }

    public function test_each_field_is_refused_in_the_language_of_the_page(): void
    {
        foreach ([
            [['kind' => 'car'], 'kind', 'kind'], [['kind' => ['notebook']], 'kind', 'kind'], [['model' => str_repeat('x', 161)], 'model', 'model_long'], [['condition' => ''], 'condition', 'condition'],
            [['description' => str_repeat('x', 2001)], 'description', 'description_long'], [['price' => '-5'], 'price', 'price'],
            [['price' => '10.5'], 'price', 'price'], [['price' => '999999999999'], 'price', 'price'], [['handover' => 'pigeon'], 'handover', 'handover'], [['name' => ' '], 'name', 'name'],
            [['quantity' => '0'], 'quantity', 'quantity'], [['quantity' => '1000'], 'quantity', 'quantity'], [['quantity' => 'dva'], 'quantity', 'quantity'],
            [['specs' => str_repeat('x', 201)], 'specs', 'specs_long'], [['age' => 'old'], 'age', 'choice'], [['extras' => ['cat']], 'extras', 'choice'],
            [['accounts' => 'maybe'], 'accounts', 'choice'], [['reply' => 'pigeon'], 'reply', 'choice'], [['reply' => 'call'], 'phone', 'reply_phone'],
            [['reply' => 'message', 'email' => ''], 'phone', 'reply_phone'], [['reply' => 'email', 'email' => '', 'phone' => '+420 777 000 111'], 'email', 'reply_email'],
            [['reply' => 'email', 'email' => ''], 'email', 'reply_email'],
            [['email' => 'eva@'], 'email', 'email'], [['phone' => 'call me'], 'phone', 'phone'], [['email' => ''], 'phone', 'contact'], [['city' => str_repeat('x', 121)], 'city', 'city_long'],
        ] as [$change, $field, $message]) {
            // Dozens of forms from one address: the limiter has its own test.
            Cache::flush();
            foreach (['cs', 'uk', 'en'] as $lang) {
                $this->postJson(self::PAGE, $this->form([...$change, 'lang' => $lang]))->assertStatus(422)
                    ->assertExactJson(['errors' => [$field => [trans('buyout.errors.'.$message, [], $lang)]]]);
            }
        }
        $this->assertSame(0, BuyoutRequest::query()->count());
    }

    public function test_what_a_valuation_asks_further_is_kept_and_none_of_it_is_needed(): void
    {
        $this->postJson(self::PAGE, $this->form())->assertStatus(201);
        $kept = BuyoutRequest::query()->latest('id')->first();
        $this->assertSame([1, null, null], [$kept->quantity, $kept->details, $kept->reply]);

        $more = ['quantity' => '12', 'age' => '3_5', 'extras' => ['receipt', 'charger'], 'accounts' => 'no', 'specs' => " Core i5,\n16 GB ", 'reply' => 'message', 'phone' => '+420 777 000 111'];
        $this->postJson(self::PAGE, $this->form($more))->assertStatus(201);
        $kept = BuyoutRequest::query()->latest('id')->first();
        $this->assertEquals(['age' => '3_5', 'extras' => ['charger', 'receipt'], 'accounts' => 'no', 'specs' => 'Core i5, 16 GB'], $kept->details);
        $this->assertSame([12, 'message'], [$kept->quantity, $kept->reply]);

        // The question about accounts was answered for a phone and the kind changed after it; an emptied count is one.
        $this->postJson(self::PAGE, $this->form(['kind' => 'monitor', 'accounts' => 'yes', 'quantity' => '']))->assertStatus(201);
        $kept = BuyoutRequest::query()->latest('id')->first();
        $this->assertSame([1, null], [$kept->quantity, $kept->details]);
    }

    public function test_a_refused_form_keeps_what_was_said_further(): void
    {
        $page = $this->post(self::PAGE, $this->form(['model' => '', 'quantity' => '12', 'age' => '3_5', 'extras' => ['charger'], 'accounts' => 'no', 'specs' => 'Core "i5"', 'reply' => 'email']))
            ->assertStatus(422)->getContent();

        foreach (['name="age" value="3_5"', 'name="extras\[\]" value="charger"', 'name="accounts" value="no"', 'name="reply" value="email"'] as $chosen) {
            $this->assertMatchesRegularExpression('/'.$chosen.'\s+checked/', $page);
        }
        $this->assertDoesNotMatchRegularExpression('/value="box"\s+checked/', $page);
        $this->assertStringContainsString('value="Core &quot;i5&quot;"', $page);
        $this->assertMatchesRegularExpression('/id="quantity"[^>]+value="12"/', $page);
    }

    public function test_a_kind_that_is_not_bought_now_is_refused_in_the_page_s_words(): void
    {
        BuyoutSite::save(['kinds_off' => ['notebook']]);
        foreach (['cs', 'uk', 'en'] as $lang) {
            $this->postJson(self::PAGE, $this->form(['lang' => $lang]))->assertStatus(422)
                ->assertExactJson(['errors' => ['kind' => [trans('buyout.errors.kind_off', [], $lang)]]]);
        }
        $this->postJson(self::PAGE, $this->form(['kind' => 'phone']))->assertStatus(201);
    }

    public function test_bringing_a_thing_is_refused_while_there_is_nowhere_to_bring_it(): void
    {
        $this->postJson(self::PAGE, $this->form(['handover' => 'person']))->assertStatus(201);
        BuyoutSite::save(['visits' => '']);
        $this->postJson(self::PAGE, $this->form(['handover' => 'person']))->assertStatus(422)
            ->assertExactJson(['errors' => ['handover' => [trans('buyout.errors.handover_person', [], 'cs')]]]);
    }

    public function test_a_closed_form_takes_nothing_even_when_it_is_sent(): void
    {
        BuyoutSite::save(['closed' => true]);

        $this->postJson(self::PAGE, $this->form())->assertStatus(422)->assertJsonPath('errors.form.0', trans('buyout.errors.closed', [], 'cs'));
        $this->post(self::PAGE, $this->form())->assertStatus(422)->assertSee(trans('buyout.form.closed', [], 'cs'))->assertDontSee('<form', false);
        $this->assertSame(0, BuyoutRequest::query()->count());
    }

    public function test_a_machine_is_told_apart_by_the_trap_and_by_the_time(): void
    {
        $refused = fn (array $form, string $why) => $this->postJson(self::PAGE, $form)->assertStatus(422)->assertExactJson(['errors' => ['form' => [trans('buyout.errors.'.$why, [], 'cs')]]]);

        $refused($this->form(['website' => 'https://example.com']), 'trap');
        $refused([...$this->form(), 'started' => BuyoutStamp::make()], 'too_soon');
        $refused($this->form(['started' => '']), 'stale_script');
        $refused($this->form(['started' => (now()->timestamp - 60).'.'.str_repeat('a', 64)]), 'stale_script');
        $old = $this->form();
        $this->travel(25)->hours();
        $refused($old, 'stale_script');

        // The plain form comes back with a new stamp and what was typed: it is enough to send it again.
        $page = $this->post(self::PAGE, $old)->assertStatus(422)->assertSee(trans('buyout.errors.stale', [], 'cs'))->assertSee('Lenovo ThinkPad T14')->getContent();
        $this->assertSame(1, preg_match('/name="started" value="([^"]+)"/', $page, $stamp));
        $this->travel(10)->seconds();
        $this->post(self::PAGE, [...$old, 'started' => $stamp[1]])->assertStatus(303);
    }

    public function test_one_address_may_send_a_few_forms_a_minute_and_a_few_dozen_a_day(): void
    {
        $form = $this->form();
        for ($sent = 0; $sent < 6; $sent++) {
            $this->postJson(self::PAGE, $form)->assertStatus(201);
        }
        $this->postJson(self::PAGE, [...$form, 'lang' => 'en'])->assertStatus(429)->assertExactJson(['message' => trans('buyout.errors.limited', [], 'en')]);
        // A person keeps what they typed.
        $this->post(self::PAGE, $form)->assertStatus(429)->assertSee(trans('buyout.errors.limited', [], 'cs'))->assertSee('Lenovo ThinkPad T14');
        // Somebody else is not held up.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->postJson(self::PAGE, $form)->assertStatus(201);

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        for ($minute = 0; $minute < 40; $minute++) {
            $this->travel(61)->seconds();
            $last = $this->postJson(self::PAGE, $this->form())->status();
        }
        $this->assertSame(429, $last);
        $this->assertLessThanOrEqual(41, BuyoutRequest::query()->count());
    }

    /** The tunnel adds the visitor's address at the end of X-Forwarded-For; what stands before it is the visitor's own writing. */
    public function test_the_limit_counts_the_address_the_tunnel_names_and_not_one_a_visitor_writes(): void
    {
        $form = $this->form();
        for ($sent = 1; $sent <= 6; $sent++) {
            $this->postJson(self::PAGE, $form, ['X-Forwarded-For' => "198.51.100.{$sent}, 203.0.113.9"])->assertStatus(201);
        }
        $this->postJson(self::PAGE, $form, ['X-Forwarded-For' => '198.51.100.7, 203.0.113.9'])->assertStatus(429);
        // The address written in is somebody's: it is not used up.
        $this->postJson(self::PAGE, $form, ['X-Forwarded-For' => '198.51.100.1'])->assertStatus(201);

        // Past the tunnel nobody is believed at all.
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.5']);
        for ($sent = 1; $sent <= 6; $sent++) {
            $this->postJson(self::PAGE, $form, ['X-Forwarded-For' => "198.51.100.1{$sent}"])->assertStatus(201);
        }
        $this->postJson(self::PAGE, $form, ['X-Forwarded-For' => '198.51.100.20'])->assertStatus(429);
    }

    /** One line with IPv6 is given a whole /64: the next address of it is the same sender. */
    public function test_the_limit_holds_a_sender_with_a_whole_network_of_addresses(): void
    {
        $form = $this->form();
        for ($sent = 1; $sent <= 6; $sent++) {
            $this->postJson(self::PAGE, $form, ['X-Forwarded-For' => "2001:db8:aaaa:1::{$sent}"])->assertStatus(201);
        }
        $this->postJson(self::PAGE, $form, ['X-Forwarded-For' => '2001:db8:aaaa:1:9:9:9:9'])->assertStatus(429);
        $this->postJson(self::PAGE, $form, ['X-Forwarded-For' => '2001:db8:aaaa:2::1'])->assertStatus(201);
    }

    public function test_a_counter_that_has_run_out_does_not_stay_in_the_cache_table(): void
    {
        config(['cache.stores.database.connection' => null]);
        $cache = Cache::store('database');
        $cache->put('ran-out', 1, 60);
        $cache->put('still-counts', 1, 86400);
        $this->travel(2)->minutes();

        $events = array_filter(app(Schedule::class)->events(), fn (ScheduledTask $task): bool => $task->description === 'cache:clear-expired');
        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', reset($events)->expression);
        reset($events)->run(app());

        $this->assertSame(1, DB::table('cache')->where('key', 'like', '%still-counts')->count());
        $this->assertSame(0, DB::table('cache')->where('key', 'like', '%ran-out')->count());
    }

    public function test_a_price_is_taken_the_way_people_write_it(): void
    {
        foreach (['12 000' => 12000, "12\u{00A0}000 Kč" => 12000, '12.000' => 12000, '12 000,-' => 12000, '1.250.000,– Kč' => 1250000, '900 czk' => 900, '0' => 0] as $typed => $crowns) {
            Cache::flush();
            $this->postJson(self::PAGE, $this->form(['price' => (string) $typed]))->assertStatus(201);
            $this->assertSame($crowns, BuyoutRequest::query()->latest('id')->first()->price, (string) $typed);
        }
        foreach (['12,5', '1.5', '12.00', 'Kč', ',-', '100 EUR', '0.500'] as $typed) {
            Cache::flush();
            $this->postJson(self::PAGE, $this->form(['price' => $typed]))->assertStatus(422)->assertJsonPath('errors.price.0', trans('buyout.errors.price', [], 'cs'));
        }
    }

    public function test_pictures_are_drawn_anew_smaller_upright_and_without_what_the_camera_wrote(): void
    {
        $this->postJson(self::PAGE, [...$this->form(), 'photos' => [$this->photoOfAPhone(), UploadedFile::fake()->image('b.png', 300, 200)]])->assertStatus(201);

        $names = BuyoutRequest::query()->sole()->photoNames();
        $this->assertCount(2, $names);
        $disk = Storage::disk(BuyoutPhotos::DISK);
        foreach ($names as $name) {
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}\.jpg$/', $name);
            $bytes = $disk->get($name);
            $this->assertStringStartsWith("\xFF\xD8\xFF", $bytes);
            $this->assertStringNotContainsString('Exif', $bytes);
            $this->assertStringNotContainsString('SECRET-PLACE', $bytes);
        }
        // 3000 by 1000 lying on its side: turned upright, the long side at most 2400.
        [$width, $height] = getimagesizefromstring($disk->get($names[0]));
        $this->assertSame([800, 2400], [$width, $height]);
        // The red end of the lying picture, its left, is on top once it is turned.
        $image = imagecreatefromstring($disk->get($names[0]));
        $this->assertGreaterThan(200, (imagecolorat($image, 400, 100) >> 16) & 0xFF);
        $this->assertLessThan(60, (imagecolorat($image, 400, 2300) >> 16) & 0xFF);
        // Outside public/, and no address of a disk gives them out.
        $this->assertFalse(config('filesystems.disks.buyout.serve'));
        $this->assertStringNotContainsString('public', (require config_path('filesystems.php'))['disks']['buyout']['root']);
    }

    public function test_a_picture_that_cannot_be_kept_is_refused_with_its_reason(): void
    {
        $picture = fn (): UploadedFile => UploadedFile::fake()->image('a.jpg', 40, 30);
        $header = fn (int $side): string => "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', $side, $side)."\x08\x02\x00\x00\x00";
        foreach ([
            'photos_many' => array_map(fn (): UploadedFile => $picture(), range(1, 7)),
            'photo_type' => [$this->sent('a.jpg', '<?php echo 1;')],
            'photo_big' => [UploadedFile::fake()->image('a.jpg', 40, 30)->size(8193)],
            // A small file that would open into gigabytes.
            'photo_unreadable' => [$this->sent('a.png', $header(30000).'broken')],
        ] as $why => $photos) {
            $this->postJson(self::PAGE, [...$this->form(), 'photos' => $photos])->assertStatus(422)
                ->assertExactJson(['errors' => ['photos' => [trans('buyout.errors.'.$why, [], 'cs')]]]);
        }
        // Its header is right and the rest is cut off: found out only while it is opened, and the good one is not left behind.
        $this->postJson(self::PAGE, [...$this->form(), 'photos' => [$picture(), $this->sent('b.png', $header(30).'broken')]])
            ->assertStatus(422)->assertExactJson(['errors' => ['photos' => [trans('buyout.errors.photo_unreadable', [], 'cs')]]]);
        $this->assertSame([], Storage::disk(BuyoutPhotos::DISK)->allFiles());
        $this->assertSame(0, BuyoutRequest::query()->count());
    }

    /** PHP's own limit does not see the memory opened pictures take, so only a few requests open them at a time. */
    public function test_pictures_wait_for_their_turn_and_a_request_without_one_keeps_what_was_typed(): void
    {
        config(['buyout.photos_at_once' => 1, 'buyout.photos_wait_seconds' => 0]);
        $form = fn (): array => [...$this->form(), 'photos' => [UploadedFile::fake()->image('a.jpg', 40, 30)]];
        $failed = trans('buyout.form.failed', [], 'cs');

        Cache::funnel('buyout-photos')->limit(1)->block(0)->then(function () use ($form, $failed): void {
            $this->postJson(self::PAGE, $form())->assertStatus(503)->assertExactJson(['message' => $failed])->assertHeader('Retry-After', '10');
            $this->post(self::PAGE, $form())->assertStatus(503)->assertSee($failed)->assertSee('Lenovo ThinkPad T14')
                ->assertSee(trans('buyout.form.photos_again', [], 'cs'));
            $this->assertSame([], Storage::disk(BuyoutPhotos::DISK)->allFiles());
            $this->assertSame(0, BuyoutRequest::query()->count());
            // Without pictures there is nothing to wait for.
            $this->postJson(self::PAGE, $this->form())->assertStatus(201);
        });

        // A turn is given back, also by a request whose picture could not be opened.
        $broken = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 30, 30)."\x08\x02\x00\x00\x00broken";
        $this->postJson(self::PAGE, [...$this->form(), 'photos' => [$this->sent('b.png', $broken)]])->assertStatus(422);
        $this->postJson(self::PAGE, $form())->assertStatus(201);
        $this->postJson(self::PAGE, $form())->assertStatus(201);
    }

    public function test_pictures_are_not_left_behind_when_the_request_could_not_be_kept(): void
    {
        Exceptions::fake();
        Event::listen('eloquent.creating: '.BuyoutRequest::class, fn () => throw new RuntimeException('no room'));

        $this->postJson(self::PAGE, [...$this->form(), 'photos' => [UploadedFile::fake()->image('a.jpg')]])->assertStatus(500);
        $this->assertSame([], Storage::disk(BuyoutPhotos::DISK)->allFiles());
    }

    /** The log is kept past the daily deletion and goes into the report for the developer. */
    public function test_a_failed_save_does_not_write_the_person_into_the_log(): void
    {
        Exceptions::fake();
        DB::statement("CREATE TRIGGER no_room BEFORE INSERT ON buyout_requests BEGIN SELECT RAISE(ABORT, 'database is locked'); END");

        $this->postJson(self::PAGE, $this->form(['phone' => '+420 777 000 111', 'city' => 'Brno']))->assertStatus(500);

        Exceptions::assertReported(function (RuntimeException $told): bool {
            $said = (string) $told;
            $this->assertStringContainsString('database is locked', $said);
            foreach (['Eva', '777', 'eva@example.com', 'Brno', 'nabíječky'] as $private) {
                $this->assertStringNotContainsString($private, $said);
            }

            return true;
        });
    }

    public function test_more_than_the_server_takes_is_said_about_the_pictures(): void
    {
        $much = ['CONTENT_LENGTH' => 1 << 40, 'HTTP_REFERER' => 'http://buyout.test/en'];

        $this->call('POST', self::PAGE, server: [...$much, 'HTTP_ACCEPT' => 'application/json'])->assertStatus(422)
            ->assertExactJson(['errors' => ['photos' => [trans('buyout.errors.photos_heavy', [], 'en')]]]);
        $this->call('POST', self::PAGE, server: $much)->assertStatus(422)->assertSee(trans('buyout.errors.photos_heavy', [], 'en'));
    }

    public function test_the_operators_are_told_what_is_offered_and_not_by_whom(): void
    {
        $this->postJson(self::PAGE, $this->form(['price' => '4500', 'city' => 'Brno', 'phone' => '+420 777 000 111', 'handover' => 'person']))->assertStatus(201);

        $messages = Http::recorded()->map(fn (array $sent): HttpRequest => $sent[0])->filter(fn (HttpRequest $sent): bool => str_ends_with($sent->url(), '/sendMessage'))->values();
        $this->assertSame(['111', '222'], $messages->map(fn (HttpRequest $sent): string => (string) $sent['chat_id'])->all());
        $text = $messages[0]['text'];
        foreach (['V-000001', 'Lenovo ThinkPad T14', 'работает с дефектами', '4 500 Kč', 'привезёт лично', 'Brno', 'https://shop.example.com/admin/buyout-requests/1'] as $said) {
            $this->assertStringContainsString($said, $text);
        }
        foreach (['Eva', '777', 'eva@example.com'] as $private) {
            $this->assertStringNotContainsString($private, $text);
        }
    }

    public function test_the_operators_are_told_how_many_how_old_and_whether_it_is_locked(): void
    {
        $this->postJson(self::PAGE, $this->form(['quantity' => '12', 'age' => '3_5', 'extras' => ['charger', 'box'], 'accounts' => 'no', 'specs' => 'volejte Evě 777']))->assertStatus(201);

        $text = Http::recorded()->map(fn (array $sent): HttpRequest => $sent[0])->first(fn (HttpRequest $sent): bool => str_ends_with($sent->url(), '/sendMessage'))['text'];
        foreach (['Количество: 12 шт.', 'Возраст: 3–5 лет', 'В комплекте: зарядка, коробка', 'Аккаунты: не вышел'] as $said) {
            $this->assertStringContainsString($said, $text);
        }
        // The free line of parameters is read in the admin, like the description.
        $this->assertStringNotContainsString('777', $text);
    }

    public function test_a_visitor_cannot_write_a_line_of_their_own_into_the_message(): void
    {
        $this->postJson(self::PAGE, $this->form(['model' => "Dell\nСостояние: работает\r\nhttps://evil.example/admin", 'city' => "Brno\u{2028}Фото:\t6\u{202E}",
            'name' => "Eva\nZkouška", 'description' => "Bez nabíječky\nPrasklý roh"]))->assertStatus(201);

        $kept = BuyoutRequest::query()->sole();
        $this->assertSame(['Dell Состояние: работает https://evil.example/admin', 'Brno Фото: 6', 'Eva Zkouška', "Bez nabíječky\nPrasklý roh"],
            [$kept->model, $kept->city, $kept->name, $kept->description]);
        $text = Http::recorded()->map(fn (array $sent): HttpRequest => $sent[0])->first(fn (HttpRequest $sent): bool => str_ends_with($sent->url(), '/sendMessage'))['text'];
        $this->assertCount(7, explode("\n", $text));
    }

    public function test_a_message_that_could_not_be_sent_does_not_fail_the_request(): void
    {
        Exceptions::fake();
        Http::swap(new Factory);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => false], 500)]);

        $this->postJson(self::PAGE, $this->form())->assertStatus(201);
        $this->assertSame(1, BuyoutRequest::query()->count());
    }

    /** @param  array<string, mixed>  $change */
    private function form(array $change = []): array
    {
        $stamp = BuyoutStamp::make();
        $this->travel(10)->seconds();

        return [...['kind' => 'notebook', 'model' => 'Lenovo ThinkPad T14', 'condition' => 'defects', 'description' => 'Bez nabíječky', 'price' => '',
            'handover' => 'post', 'name' => 'Eva Zkouška', 'phone' => '', 'email' => 'eva@example.com', 'city' => '', 'lang' => 'cs', 'website' => '', 'started' => $stamp], ...$change];
    }

    /** A file as a browser sends it: what it is is read from its bytes, not from its name. */
    private function sent(string $name, string $bytes): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'buyout');
        file_put_contents($path, $bytes);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return new UploadedFile($path, $name, test: true);
    }

    /** 3000 by 1000, red on its left end, with a camera's note: turn it a quarter clockwise, and where it was taken. */
    private function photoOfAPhone(): UploadedFile
    {
        $image = imagecreatetruecolor(3000, 1000);
        imagefilledrectangle($image, 0, 0, 1000, 1000, imagecolorallocate($image, 255, 0, 0));
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        $place = "SECRET-PLACE\0";
        // TIFF, little end first: two fields - ImageDescription and Orientation 6.
        $tiff = "II*\0".pack('V', 8).pack('v', 2).pack('vvVV', 0x010E, 2, strlen($place), 38).pack('vvVvv', 0x0112, 3, 1, 6, 0).pack('V', 0).$place;
        $note = "Exif\0\0".$tiff;

        return UploadedFile::fake()->createWithContent('photo.jpg', "\xFF\xD8\xFF\xE1".pack('n', strlen($note) + 2).$note.substr($jpeg, 2));
    }
}
