<?php

namespace App\Services\Ai;

use App\Models\AiModel;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class AiModelCatalog
{
    /** @return array<string, array<string, mixed>> with the prices of the day, today's by default */
    public function models(string $provider = 'openai', bool $selectableOnly = false, ?DateTimeInterface $on = null): array
    {
        if (Schema::hasTable('ai_models')) {
            $query = AiModel::query()->where('provider', $provider);

            if ($selectableOnly) {
                $query->where('is_enabled', true)->where('is_available', true);
            }

            $models = [];
            $configured = config("ai_model_catalog.providers.{$provider}.models", []);

            foreach ($query->orderBy('id')->get() as $record) {
                $models[$record->model] = $this->pricedOn([
                    // The table holds token prices only; a per-search charge (Gemini's grounding)
                    // and prices announced ahead are kept in the config file and join the row here.
                    ...array_intersect_key((array) ($configured[$record->model] ?? []), array_flip(['search_per_thousand', 'search_unit', 'from'])),
                    'label' => $record->label,
                    'input_per_million' => $record->input_per_million,
                    'cached_input_per_million' => $record->cached_input_per_million,
                    'output_per_million' => $record->output_per_million,
                    'source_url' => $record->source_url,
                    'pricing_checked_at' => $record->pricing_checked_at?->toDateString(),
                    'is_available' => $record->is_available,
                    'is_enabled' => $record->is_enabled,
                ], $on ?? now());
            }

            if ($models !== []) {
                return $models;
            }
        }

        $models = config("ai_model_catalog.providers.{$provider}.models", []);

        return is_array($models) ? array_map(fn (array $details): array => $this->pricedOn($details, $on ?? now()), $models) : [];
    }

    /**
     * The days on which the price of a model changes, in order. A provider announces such a day ahead; the calls made
     * before it keep the price they were made at.
     *
     * @return list<string>
     */
    public function priceChanges(string $provider, string $model): array
    {
        $configured = config("ai_model_catalog.providers.{$provider}.models", []);

        return array_map(strval(...), array_keys((array) ($configured[$model]['from'] ?? [])));
    }

    /**
     * A price checked on the day of a change or later already is the new one.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function pricedOn(array $details, DateTimeInterface $on): array
    {
        $changes = (array) ($details['from'] ?? []);
        unset($details['from']);
        foreach ($changes as $day => $prices) {
            if ($day <= (string) ($details['pricing_checked_at'] ?? '')) {
                continue;
            }
            if ($on->format('Y-m-d') < $day) {
                return [...$details, 'next_price' => ['day' => $day, ...$prices]];
            }
            $details = [...$details, ...$prices];
        }

        return $details;
    }

    public function has(string $provider, ?string $model): bool
    {
        return is_string($model) && array_key_exists($model, $this->models($provider, true));
    }

    /** @return array<string, string> */
    public function options(string $provider = 'openai'): array
    {
        $options = [];

        foreach ($this->models($provider, true) as $model => $details) {
            $label = (string) ($details['label'] ?? $model);
            $input = $this->formatPrice($details['input_per_million'] ?? null);
            $cached = $this->formatPrice($details['cached_input_per_million'] ?? null);
            $output = $this->formatPrice($details['output_per_million'] ?? null);

            $options[$model] = __(':model — $:input вход / $:cached кеш / $:output выход',
                ['model' => $label, 'input' => $input, 'cached' => $cached, 'output' => $output])
                .(is_numeric($details['search_per_thousand'] ?? null)
                    ? ' / '.(($details['search_unit'] ?? 'query') === 'prompt'
                        ? __('$:price за 1000 запросов с поиском', ['price' => $this->formatPrice($details['search_per_thousand'])])
                        : __('$:price за 1000 поисков Google', ['price' => $this->formatPrice($details['search_per_thousand'])]))
                    : '')
                .(is_array($details['next_price'] ?? null)
                    ? __(' · с :date $:input вход / $:output выход', ['date' => Carbon::parse($details['next_price']['day'])->format('d.m.Y'),
                        'input' => $this->formatPrice($details['next_price']['input_per_million'] ?? null),
                        'output' => $this->formatPrice($details['next_price']['output_per_million'] ?? null)])
                    : '');
        }

        return $options;
    }

    /** @return array<string, mixed>|null the price on a day, today's by default */
    public function pricing(string $provider, string $model, ?DateTimeInterface $on = null): ?array
    {
        $pricing = $this->models($provider, on: $on)[$model] ?? null;

        return is_array($pricing) ? $pricing : null;
    }

    public function pricingCheckedAt(): ?string
    {
        if (Schema::hasTable('ai_models')) {
            $date = AiModel::query()->max('pricing_checked_at');

            if ($date !== null) {
                return (string) $date;
            }
        }

        $date = config('ai_model_catalog.pricing_checked_at');

        return is_string($date) && $date !== '' ? $date : null;
    }

    private function formatPrice(mixed $price): string
    {
        if (! is_numeric($price)) {
            return '?';
        }

        return rtrim(rtrim(number_format((float) $price, 4, '.', ''), '0'), '.');
    }
}
