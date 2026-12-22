<?php

namespace App\Services\Ai;

use App\Models\AiRun;
use DateTimeInterface;
use Illuminate\Support\Collection;

class AiUsageReporter
{
    public function __construct(private readonly AiModelCatalog $models) {}

    /** @return array<string, mixed> */
    public function summary(): array
    {
        return [
            'last_24h' => $this->period(now()->subDay()),
            'last_7d' => $this->period(now()->subDays(7)),
            'last_30d' => $this->period(now()->subDays(30)),
            'all_time' => $this->period(null),
            'currency' => 'USD',
            'cost_note' => 'Estimated from the checked-in official standard-tier rate card; null means the provider/model is absent from the catalog.',
        ];
    }

    /**
     * Usage for one Telegram interaction - the top-level agent call plus
     * every nested tool-invoked AiRun it triggered, all sharing the same
     * telegram_update_id.
     *
     * @return array<string, mixed>
     */
    public function forTelegramUpdate(int $telegramUpdateId, ?DateTimeInterface $since = null): array
    {
        $billed = AiRun::query()->where('telegram_update_id', $telegramUpdateId)->whereNotNull('usage');
        // A failed request may have no usage payload even when the provider processed
        // part or all of it. Keep these attempts separate: their exact cost is unknown,
        // so they must never be presented as free or included as a confirmed zero.
        $unknownUsageFailures = AiRun::query()->where('telegram_update_id', $telegramUpdateId)
            ->whereNull('usage')->where('status', 'failed');

        if ($since !== null) {
            $billed->where('created_at', '>=', $since);
            $unknownUsageFailures->where('created_at', '>=', $since);
        }

        return [
            ...$this->summarizeRuns($billed->get(['provider', 'model', 'usage', 'created_at'])),
            'usage_unknown_failures' => $unknownUsageFailures->count(),
        ];
    }

    /** Usage and estimated cost of any set of runs, e.g. one search stage. @param Collection<int, AiRun> $runs @return array<string, mixed> */
    public function forRuns(Collection $runs): array
    {
        return $this->summarizeRuns($runs->filter(fn (AiRun $run): bool => $run->usage !== null)->values());
    }

    /** @return array<string, mixed> */
    private function period($from): array
    {
        $query = AiRun::query()->whereNotNull('usage');

        if ($from !== null) {
            $query->where('created_at', '>=', $from);
        }

        return $this->summarizeRuns($query->get(['provider', 'model', 'usage', 'created_at']));
    }

    /** @param Collection<int, AiRun> $runs @return array<string, mixed> */
    private function summarizeRuns(Collection $runs): array
    {
        $byModel = $runs
            ->groupBy(fn (AiRun $run): string => $run->provider.':'.$run->model)
            ->map(fn (Collection $items): array => $this->modelSummary($items))
            ->values()
            ->all();
        $totals = $this->totals($runs);
        $knownCosts = collect($byModel)->pluck('estimated_cost_usd')->filter(fn ($value): bool => $value !== null);

        return [
            'runs' => $runs->count(),
            'tokens' => $totals,
            'estimated_cost_usd' => $knownCosts->isNotEmpty() ? round((float) $knownCosts->sum(), 6) : null,
            'by_model' => $byModel,
        ];
    }

    /** @param Collection<int, AiRun> $runs @return array<string, mixed> */
    private function modelSummary(Collection $runs): array
    {
        $first = $runs->first();

        return [
            'provider' => $first?->provider,
            'model' => $first?->model,
            'runs' => $runs->count(),
            'tokens' => $this->totals($runs),
            'estimated_cost_usd' => $this->costOf($runs, (string) $first?->provider, (string) $first?->model),
        ];
    }

    /** What the calls of one model cost, each at the price of its own day. @param Collection<int, AiRun> $runs */
    private function costOf(Collection $runs, string $provider, string $model): ?float
    {
        $day = fn (AiRun $run): string => ($run->created_at ?? $run->started_at ?? now())->format('Y-m-d');
        $changes = $this->models->priceChanges($provider, $model);
        $costs = $runs->groupBy(fn (AiRun $run): string => collect($changes)->last(fn (string $change): bool => $day($run) >= $change, ''))
            ->map(fn (Collection $items): ?float => $this->estimateCost($provider, $model, $this->totals($items),
                $items->first()->created_at ?? $items->first()->started_at));

        return $costs->contains(null) ? null : round((float) $costs->sum(), 6);
    }

    /** @param Collection<int, AiRun> $runs @return array<string, int> */
    private function totals(Collection $runs): array
    {
        $totals = [
            'input' => 0,
            'cached_input' => 0,
            'output' => 0,
            'reasoning' => 0,
            'web_search_calls' => 0,
            'grounded_searches' => 0,
            'total' => 0,
        ];

        foreach ($runs as $run) {
            $usage = is_array($run->usage) ? $run->usage : [];
            $input = $this->integer($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0);
            $cachedInput = $this->integer($usage['cache_read_input_tokens'] ?? $usage['cached_input_tokens'] ?? 0);
            $output = $this->integer($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0);
            $reasoning = $this->integer($usage['reasoning_tokens'] ?? 0);
            $webSearchCalls = $this->integer($usage['web_search_calls'] ?? 0);
            // Searches a provider bills on their own (Gemini's grounding), already in its billing unit.
            $totals['grounded_searches'] += $this->integer($usage['grounded_searches'] ?? 0);

            // Laravel AI already removes cached input from OpenAI's promptTokens.
            // OpenAI outputTokens already includes its reasoning-token detail.
            $uncachedInput = $run->provider === 'openai'
                ? $input
                : max(0, $input - $cachedInput);

            $totals['input'] += $uncachedInput;
            $totals['cached_input'] += $cachedInput;
            $totals['output'] += $output;
            $totals['reasoning'] += $reasoning;
            $totals['web_search_calls'] += $webSearchCalls;
            $totals['total'] += $uncachedInput + $cachedInput + $output;
        }

        return $totals;
    }

    /** @param array<string, int> $tokens */
    private function estimateCost(string $provider, string $model, array $tokens, ?DateTimeInterface $on): ?float
    {
        $prices = $this->models->pricing($provider, $model, $on);

        if ($prices === null) {
            return null;
        }

        $cost = 0.0;

        foreach ([
            'input' => 'input_per_million',
            'cached_input' => 'cached_input_per_million',
            'output' => 'output_per_million',
        ] as $tokenKey => $priceKey) {
            $price = $prices[$priceKey] ?? null;

            if (! is_numeric($price)) {
                return null;
            }

            $cost += ($tokens[$tokenKey] ?? 0) * ((float) $price) / 1_000_000;
        }

        if ($provider === 'openai') {
            $cost += ($tokens['web_search_calls'] ?? 0) * 0.01;
        }

        if (is_numeric($prices['search_per_thousand'] ?? null)) {
            $cost += ($tokens['grounded_searches'] ?? 0) * ((float) $prices['search_per_thousand']) / 1000;
        }

        return round($cost, 6);
    }

    private function integer(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }
}
