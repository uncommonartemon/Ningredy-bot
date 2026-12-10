<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class WatchServerPowerTest extends TestCase
{
    use RefreshDatabase;

    private string $supplies;

    /** The server has no connection: every message to Telegram fails. */
    private bool $offline = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->supplies = storage_path('framework/testing/power-'.uniqid());
        config([
            'services.server_power.path' => $this->supplies,
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.allowed_user_ids' => ['111', '222'],
        ]);
        Http::fake(['https://api.telegram.org/*' => fn () => $this->offline
            ? throw new ConnectionException('Could not resolve host: api.telegram.org')
            : Http::response(['ok' => true, 'result' => []])]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->supplies);
        parent::tearDown();
    }

    public function test_it_tells_every_operator_once_when_the_charger_goes_and_once_when_it_comes_back(): void
    {
        $this->power(mains: true, percent: 100);
        $this->artisan('server:power-watch')->assertSuccessful();
        Http::assertNothingSent();

        // About 6.7 W from a 55.9 Wh battery: some eight hours, less the last two percent.
        $this->power(mains: false, percent: 100, energy: 55_894_000, power: 6_700_000);
        $this->artisan('server:power-watch')->assertSuccessful();
        $this->assertSame(['111', '222'], $this->sentTo());
        $this->assertStringContainsString('от батареи', $this->lastText());
        $this->assertStringContainsString('Заряд 100%, хватит примерно на 8 ч 10 мин', $this->lastText());

        $this->artisan('server:power-watch')->assertSuccessful();
        Http::assertSentCount(2);

        $this->travel(95)->minutes();
        $this->power(mains: true, percent: 81);
        $this->artisan('server:power-watch')->assertSuccessful();
        Http::assertSentCount(4);
        $this->assertSame('🔌 Зарядка сервера вернулась после 1 ч 35 мин на батарее. Заряд 81%.', $this->lastText());

        $this->artisan('server:power-watch')->assertSuccessful();
        Http::assertSentCount(4);
    }

    public function test_it_warns_at_twenty_and_at_five_percent_only_once_each(): void
    {
        $this->power(mains: false, percent: 60);
        $this->artisan('server:power-watch')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertStringContainsString('Заряд 60%.', $this->lastText());

        $this->travel(4)->hours();
        $this->power(mains: false, percent: 19, energy: 10_000_000, power: 6_500_000);
        $this->artisan('server:power-watch')->assertSuccessful();
        $this->artisan('server:power-watch')->assertSuccessful();
        Http::assertSentCount(4);
        $this->assertStringContainsString('Батарея сервера: 19%', $this->lastText());
        $this->assertStringContainsString('без зарядки уже 4 ч', $this->lastText());

        $this->power(mains: false, percent: 5, charge: 200_000, current: 500_000);
        $this->artisan('server:power-watch')->assertSuccessful();
        Http::assertSentCount(6);
        $this->assertStringContainsString('Батарея сервера: 5%, хватит примерно на 14 мин', $this->lastText());

        $this->power(mains: false, percent: 3);
        $this->artisan('server:power-watch')->assertSuccessful();
        Http::assertSentCount(6);
    }

    public function test_a_level_already_passed_when_the_charger_goes_is_not_told_again(): void
    {
        $this->power(mains: false, percent: 15);
        $this->artisan('server:power-watch')->assertSuccessful();
        $this->power(mains: false, percent: 14);
        $this->artisan('server:power-watch')->assertSuccessful();
        Http::assertSentCount(2);

        $this->power(mains: false, percent: 4);
        $this->artisan('server:power-watch')->assertSuccessful();
        Http::assertSentCount(4);
    }

    /**
     * 2026-12-10: the charger went while the server had no connection for 38 hours. The message failed, the state
     * said it was told, and nobody heard of the battery after the connection came back.
     */
    public function test_a_message_that_could_not_be_sent_goes_out_when_the_connection_is_back(): void
    {
        Sleep::fake();
        Exceptions::fake();
        $this->offline = true;
        $this->power(mains: false, percent: 97);
        $this->artisan('server:power-watch')->assertSuccessful();
        $this->travel(1)->minutes();
        $this->artisan('server:power-watch')->assertSuccessful();
        $this->assertSame([], $this->delivered());
        // The log gets the failure once for each operator, not at every minute without a connection.
        Exceptions::assertReportedCount(2);

        $this->travel(74)->minutes();
        $this->offline = false;
        $this->power(mains: false, percent: 80);
        $this->artisan('server:power-watch')->assertSuccessful();
        $this->artisan('server:power-watch')->assertSuccessful();
        $this->assertCount(2, $this->delivered());
        $this->assertStringContainsString('Сервер работает от батареи уже 1 ч 15 мин:', $this->delivered()[0]);
        $this->assertStringContainsString('Заряд 80%.', $this->delivered()[0]);

        // A level reached without a connection waits the same way, and is told once.
        $this->offline = true;
        $this->power(mains: false, percent: 19);
        $this->artisan('server:power-watch')->assertSuccessful();
        $this->offline = false;
        $this->power(mains: false, percent: 18);
        $this->artisan('server:power-watch')->assertSuccessful();
        $this->artisan('server:power-watch')->assertSuccessful();
        $this->assertCount(4, $this->delivered());
        $this->assertStringContainsString('Батарея сервера: 18%', $this->delivered()[3]);

        // So does the charger's return; the time on battery ends when the charger was seen, not when the news went.
        $this->offline = true;
        $this->travel(45)->minutes();
        $this->power(mains: true, percent: 30);
        $this->artisan('server:power-watch')->assertSuccessful();
        $this->travel(20)->minutes();
        $this->offline = false;
        $this->power(mains: true, percent: 55);
        $this->artisan('server:power-watch')->assertSuccessful();
        $this->artisan('server:power-watch')->assertSuccessful();
        $this->assertCount(6, $this->delivered());
        $this->assertSame('🔌 Зарядка сервера вернулась после 2 ч на батарее. Заряд 55%.', $this->delivered()[5]);
    }

    public function test_a_message_that_reached_one_operator_is_not_sent_again(): void
    {
        Sleep::fake();
        Http::swap(new Factory);
        Http::fake(['https://api.telegram.org/*' => fn (HttpRequest $request) => $request['chat_id'] === '222'
            ? Http::response(['ok' => false, 'description' => 'Forbidden: bot was blocked by the user'], 403)
            : Http::response(['ok' => true, 'result' => []])]);
        $this->power(mains: false, percent: 60);

        $this->artisan('server:power-watch')->assertSuccessful();
        $this->artisan('server:power-watch')->assertSuccessful();

        $this->assertSame(['111', '222'], $this->sentTo());
        Http::assertSentCount(2);
    }

    /** The server went on battery under the code that marked a message told before sending it: that one is sent now. */
    public function test_a_time_on_battery_begun_before_this_rule_is_told_once(): void
    {
        $this->power(mains: false, percent: 77);
        Cache::forever('server-power:on-battery', ['since' => now()->subMinutes(100)->timestamp, 'told' => []]);

        $this->artisan('server:power-watch')->assertSuccessful();
        $this->artisan('server:power-watch')->assertSuccessful();

        $this->assertCount(2, $this->delivered());
        $this->assertStringContainsString('от батареи уже 1 ч 40 мин:', $this->delivered()[0]);
    }

    public function test_it_watches_nothing_without_a_charger_and_a_battery(): void
    {
        $this->artisan('server:power-watch')->assertSuccessful();

        File::makeDirectory($this->supplies.'/BAT0', recursive: true);
        File::put($this->supplies.'/BAT0/type', "Battery\n");
        File::put($this->supplies.'/BAT0/capacity', "40\n");
        $this->artisan('server:power-watch')->assertSuccessful();

        config(['services.server_power.path' => '']);
        $this->artisan('server:power-watch')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_without_operators_nobody_is_told(): void
    {
        config(['services.telegram.allowed_user_ids' => []]);
        $this->power(mains: false, percent: 50);

        $this->artisan('server:power-watch')->assertSuccessful();

        Http::assertNothingSent();
    }

    private function power(bool $mains, int $percent, ?int $energy = null, ?int $power = null, ?int $charge = null, ?int $current = null): void
    {
        File::deleteDirectory($this->supplies);
        File::makeDirectory($this->supplies.'/ADP1', recursive: true);
        File::makeDirectory($this->supplies.'/BAT0', recursive: true);
        File::put($this->supplies.'/ADP1/type', "Mains\n");
        File::put($this->supplies.'/ADP1/online', ($mains ? '1' : '0')."\n");
        $battery = ['type' => 'Battery', 'status' => $mains ? 'Charging' : 'Discharging', 'capacity' => $percent,
            'energy_now' => $energy, 'energy_full' => $energy === null ? null : 55_894_000, 'power_now' => $power,
            'charge_now' => $charge, 'charge_full' => $charge === null ? null : 4_000_000, 'current_now' => $current];
        foreach (array_filter($battery, fn ($value): bool => $value !== null) as $name => $value) {
            File::put($this->supplies.'/BAT0/'.$name, $value."\n");
        }
    }

    /** @return list<string> */
    private function sentTo(): array
    {
        return Http::recorded()->map(fn (array $pair): string => (string) $pair[0]['chat_id'])->unique()->sort()->values()->all();
    }

    /** @return list<string> the texts Telegram took, in order */
    private function delivered(): array
    {
        return Http::recorded()->filter(fn (array $pair): bool => $pair[1]?->successful() ?? false)
            ->map(fn (array $pair): string => (string) $pair[0]['text'])->values()->all();
    }

    private function lastText(): string
    {
        $last = Http::recorded()->last();
        $this->assertNotNull($last);
        $this->assertInstanceOf(HttpRequest::class, $last[0]);

        return (string) $last[0]['text'];
    }
}
