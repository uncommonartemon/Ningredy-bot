<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WatchServerPowerTest extends TestCase
{
    use RefreshDatabase;

    private string $supplies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->supplies = storage_path('framework/testing/power-'.uniqid());
        config([
            'services.server_power.path' => $this->supplies,
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.allowed_user_ids' => ['111', '222'],
        ]);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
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

    private function lastText(): string
    {
        $last = Http::recorded()->last();
        $this->assertNotNull($last);
        $this->assertInstanceOf(HttpRequest::class, $last[0]);

        return (string) $last[0]['text'];
    }
}
