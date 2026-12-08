<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramOperatorAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * A laptop that serves the shop lives on its battery when the charger loses power, and switches
 * itself off when the battery is nearly empty - the site and the bot go with it, and nobody knew
 * until the site was gone (2026-12-05 and 2026-12-06: about seven hours on battery each time, then
 * off). This tells the operators in Telegram while there is still time: when the charger is gone,
 * when the charge falls to 20 and to 5 percent, and when the charger is back.
 *
 * It reads the Linux power supply folder and does nothing where there is none, or where there is
 * no charger or no battery in it (a desktop, Windows).
 */
class WatchServerPower extends Command
{
    protected $signature = 'server:power-watch';

    protected $description = 'Tell the operators in Telegram when the server runs on its battery, when the charge runs low and when the charger is back.';

    /** Remembers the time the server went on battery and the levels already told; survives a restart. */
    private const STATE = 'server-power:on-battery';

    /** @var list<int> */
    private const LEVELS = [20, 5];

    /** Most laptops switch themselves off here (UPower's default action level); the time left is counted to it. */
    private const OFF_AT_PERCENT = 2;

    public function handle(TelegramClient $telegram, TelegramOperatorAccess $operators): int
    {
        $power = $this->read((string) config('services.server_power.path'));
        if ($power === null) {
            return self::SUCCESS;
        }

        // Two schedulers running at once must not tell the same thing twice.
        Cache::lock('server-power:watch', 30)->get(function () use ($power, $telegram, $operators): void {
            $state = Cache::get(self::STATE);

            if ($power['on_mains']) {
                if (is_array($state)) {
                    Cache::forget(self::STATE);
                    $this->tell($telegram, $operators, '🔌 Зарядка сервера вернулась после '.$this->duration(now()->timestamp - (int) $state['since'])
                        .' на батарее. Заряд '.$power['percent'].'%.');
                }

                return;
            }

            if (! is_array($state)) {
                // A level already passed when the charger went is not news of its own.
                $passed = array_values(array_filter(self::LEVELS, fn (int $level): bool => $power['percent'] <= $level));
                Cache::forever(self::STATE, ['since' => now()->timestamp, 'told' => $passed]);
                $this->tell($telegram, $operators, '🔋 Сервер работает от батареи: зарядка не подключена или в розетке нет тока. Заряд '
                    .$power['percent'].'%'.$this->timeLeft($power).'. Когда батарея сядет, сервер выключится, а с ним сайт и бот. Проверьте зарядку ноутбука.');

                return;
            }

            $due = array_values(array_filter(self::LEVELS, fn (int $level): bool => $power['percent'] <= $level && ! in_array($level, $state['told'], true)));
            if ($due === []) {
                return;
            }
            Cache::forever(self::STATE, ['since' => $state['since'], 'told' => [...$state['told'], ...$due]]);
            $this->tell($telegram, $operators, '🪫 Батарея сервера: '.$power['percent'].'%'.$this->timeLeft($power)
                .'. Сервер без зарядки уже '.$this->duration(now()->timestamp - (int) $state['since']).'. Подключите зарядку, иначе сайт и бот выключатся.');
        });

        return self::SUCCESS;
    }

    /**
     * The charger and the battery as the kernel shows them: `null` when one of them is not there.
     *
     * @return array{on_mains: bool, percent: int, hours_left: ?float}|null
     */
    private function read(string $path): ?array
    {
        if ($path === '' || ! is_dir($path)) {
            return null;
        }
        $mains = null;
        $battery = null;
        foreach (glob(rtrim($path, '/').'/*') ?: [] as $supply) {
            $type = $this->value($supply, 'type');
            if ($type === 'Mains' && ($online = $this->value($supply, 'online')) !== null) {
                $mains = ($mains ?? false) || $online === '1';
            } elseif ($type === 'Battery' && $battery === null && is_numeric($this->value($supply, 'capacity'))) {
                $battery = $supply;
            }
        }
        if ($mains === null || $battery === null) {
            return null;
        }

        return ['on_mains' => $mains, 'percent' => (int) $this->value($battery, 'capacity'), 'hours_left' => $this->hoursLeft($battery)];
    }

    /** Hours to the level where the laptop switches itself off, at the present draw; `null` while the draw is not known yet. */
    private function hoursLeft(string $battery): ?float
    {
        // Batteries report either energy and power (µWh, µW) or charge and current (µAh, µA); the ratio is hours either way.
        foreach ([['energy_now', 'energy_full', 'power_now'], ['charge_now', 'charge_full', 'current_now']] as [$now, $full, $draw]) {
            $left = $this->value($battery, $now);
            $rate = $this->value($battery, $draw);
            if (is_numeric($left) && is_numeric($rate) && abs((float) $rate) > 0) {
                $reserve = is_numeric($capacity = $this->value($battery, $full)) ? (float) $capacity * self::OFF_AT_PERCENT / 100 : 0.0;

                return max(0.0, ((float) $left - $reserve) / abs((float) $rate));
            }
        }

        return null;
    }

    private function value(string $supply, string $name): ?string
    {
        $file = $supply.'/'.$name;
        $value = is_readable($file) ? @file_get_contents($file) : false;

        return $value === false ? null : trim($value);
    }

    /** @param array{hours_left: ?float} $power */
    private function timeLeft(array $power): string
    {
        return $power['hours_left'] === null ? '' : ', хватит примерно на '.$this->duration((int) round($power['hours_left'] * 3600));
    }

    private function duration(int $seconds): string
    {
        $minutes = max(1, intdiv($seconds, 60));

        return $minutes < 60 ? $minutes.' мин' : intdiv($minutes, 60).' ч'.($minutes % 60 === 0 ? '' : ' '.($minutes % 60).' мин');
    }

    private function tell(TelegramClient $telegram, TelegramOperatorAccess $operators, string $text): void
    {
        foreach ($operators->ids() as $chatId) {
            try {
                $telegram->sendMessage($chatId, $text);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
