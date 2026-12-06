<?php

namespace App\Filament\Support;

use App\Services\Catalog\StockBooks;
use Illuminate\Support\Carbon;

/**
 * The period the page of the books is read for (decision of 2026-12-06): one choice above the
 * page, and every number and chart that speaks of «the period» follows it.
 */
final class BooksPeriod
{
    public const string DEFAULT = '30';

    /** @return array<string, string> */
    public static function options(): array
    {
        return [
            '7' => __('Последние 7 дней'), '30' => __('Последние 30 дней'), '90' => __('Последние 90 дней'),
            'month' => __('Этот месяц'), 'last_month' => __('Прошлый месяц'), 'year' => __('Этот год'),
            'custom' => __('Свои даты'),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $filters  the page's filters: period, from, until
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function of(?array $filters): array
    {
        $period = (string) ($filters['period'] ?? self::DEFAULT);
        $date = fn (string $key): ?Carbon => filled($filters[$key] ?? null) ? Carbon::parse($filters[$key]) : null;

        return match (true) {
            $period === 'month' => StockBooks::period(now()->startOfMonth(), now()),
            $period === 'last_month' => StockBooks::period(now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth()),
            $period === 'year' => StockBooks::period(now()->startOfYear(), now()),
            $period === 'custom' => StockBooks::period($date('from'), $date('until')),
            default => StockBooks::period(now()->subDays(max(1, (int) $period ?: (int) self::DEFAULT)), now()),
        };
    }

    /** @param  array<string, mixed>|null  $filters */
    public static function label(?array $filters): string
    {
        [$from, $until] = self::of($filters);

        return $from->format('d.m.Y').' – '.$until->format('d.m.Y');
    }
}
