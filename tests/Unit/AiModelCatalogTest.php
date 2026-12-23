<?php

namespace Tests\Unit;

use App\Services\Ai\AiModelCatalog;
use Tests\TestCase;

class AiModelCatalogTest extends TestCase
{
    public function test_every_selectable_openai_model_has_complete_pricing_and_an_official_source(): void
    {
        $catalog = app(AiModelCatalog::class);

        $this->assertNotEmpty($catalog->models('openai'));

        foreach ($catalog->models('openai') as $model => $details) {
            $this->assertIsNumeric($details['input_per_million'] ?? null, "{$model} input price is missing");
            $this->assertIsNumeric($details['cached_input_per_million'] ?? null, "{$model} cached price is missing");
            $this->assertIsNumeric($details['output_per_million'] ?? null, "{$model} output price is missing");
            $this->assertStringStartsWith(
                'https://developers.openai.com/api/docs/models/',
                (string) ($details['source_url'] ?? ''),
                "{$model} official source is missing",
            );
        }
    }

    public function test_options_show_prices_next_to_model_names(): void
    {
        $option = app(AiModelCatalog::class)->options('openai')['gpt-5-mini'];

        $this->assertStringContainsString('$0.25 вход', $option);
        $this->assertStringContainsString('$0.025 кеш', $option);
        $this->assertStringContainsString('$2 выход', $option);
    }

    /** A provider announces a price ahead: the shop must not learn of it from the bill (Gemini 3.6 Flash, 2027-01-01). */
    public function test_a_price_announced_for_a_day_holds_from_that_day_on(): void
    {
        config(['ai_model_catalog.providers.gemini.models' => ['gemini-test' => ['label' => 'Gemini Test', 'input_per_million' => 0.75,
            'cached_input_per_million' => 0.075, 'output_per_million' => 3.75, 'search_per_thousand' => 14.00, 'search_unit' => 'query',
            'from' => ['2027-01-01' => ['input_per_million' => 1.50, 'cached_input_per_million' => 0.15, 'output_per_million' => 7.50]]]]]);
        $catalog = app(AiModelCatalog::class);

        $this->travelTo('2026-12-31 23:30:00');
        $this->assertSame(3.75, $catalog->pricing('gemini', 'gemini-test')['output_per_million']);
        $this->assertStringEndsWith(' · с 01.01.2027 $1.5 вход / $7.5 выход', $catalog->options('gemini')['gemini-test']);

        $this->travelTo('2027-01-01 00:30:00');
        $this->assertSame(7.5, $catalog->pricing('gemini', 'gemini-test')['output_per_million']);
        $this->assertSame(14.0, $catalog->pricing('gemini', 'gemini-test')['search_per_thousand']);
        $this->assertSame(3.75, $catalog->pricing('gemini', 'gemini-test', now()->subDay())['output_per_million']);
        $option = $catalog->options('gemini')['gemini-test'];
        $this->assertStringContainsString('$1.5 вход', $option);
        $this->assertStringNotContainsString('01.01.2027', $option);

        // Written into the list after the change, the price is the new one already.
        config(['ai_model_catalog.providers.gemini.models.gemini-test.pricing_checked_at' => '2027-01-05',
            'ai_model_catalog.providers.gemini.models.gemini-test.output_per_million' => 8.0]);
        $this->assertSame(8.0, $catalog->pricing('gemini', 'gemini-test')['output_per_million']);
    }

    public function test_announced_prices_are_written_by_the_day_and_in_order(): void
    {
        foreach (config('ai_model_catalog.providers') as $provider => $details) {
            foreach ($details['models'] as $model => $prices) {
                $days = array_keys($prices['from'] ?? []);
                $sorted = $days;
                sort($sorted);

                $this->assertSame($sorted, $days, "{$model}: the days go from the earliest");
                foreach ($prices['from'] ?? [] as $day => $changed) {
                    $this->assertMatchesRegularExpression('/^\\d{4}-\\d{2}-\\d{2}$/', $day, $model);
                    $this->assertSame(['input_per_million', 'cached_input_per_million', 'output_per_million'], array_keys($changed), $model);
                }
            }
        }
    }
}
