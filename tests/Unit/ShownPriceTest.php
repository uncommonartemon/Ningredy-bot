<?php

namespace Tests\Unit;

use App\Services\Catalog\ShownPrice;
use PHPUnit\Framework\TestCase;

class ShownPriceTest extends TestCase
{
    /** As resources/js/price.js writes it: whole units, a half as the next one, an even number before it or not. */
    public function test_a_price_is_written_in_whole_units_and_compared_by_them(): void
    {
        foreach ([[999.4, 999], [999.5, 1000], [999.99, 1000], [1000.0, 1000], [1000.49, 1000], [1000.5, 1001], [1001.5, 1002]] as [$stored, $read]) {
            $this->assertSame($read, ShownPrice::whole($stored));
            foreach (['cs', 'uk', 'en'] as $locale) {
                $this->assertSame((string) $read, preg_replace('/\D/', '', ShownPrice::written($stored, 'CZK', $locale)), "{$stored} in {$locale}");
            }
        }
        $this->assertMatchesRegularExpression('/^1\s001\sKč$/u', ShownPrice::written(1000.5, 'CZK', 'cs'));
    }
}
