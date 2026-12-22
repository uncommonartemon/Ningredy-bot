<?php

namespace Tests\Unit;

use App\Services\Products\ProductSourcePageMetadata;
use App\Services\Products\PublishedPrice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The shapes are those of real Czech shop pages read on 2026-12-22; the names and numbers are not. */
class PublishedPriceTest extends TestCase
{
    private const string URL = 'https://shop.example/pamet-16gb';

    /** @param array<string, mixed> $expected */
    #[DataProvider('pages')]
    public function test_the_price_a_page_publishes_for_its_own_product_is_read(string $html, array $expected): void
    {
        $price = PublishedPrice::fromHtml($html, self::URL);

        $this->assertNotNull($price);
        $this->assertSame($expected, array_intersect_key($price, $expected));
    }

    public static function pages(): array
    {
        return [
            'one offer' => [self::data(['offers' => ['@type' => 'Offer', 'price' => '3683.00', 'priceCurrency' => 'CZK',
                'availability' => 'https://schema.org/InStock', 'itemCondition' => 'https://schema.org/NewCondition']]),
                ['low' => 3683.0, 'high' => 3683.0, 'offers' => 1, 'currency' => 'CZK', 'condition' => 'new', 'sold_out' => false, 'name' => 'Paměť 16GB']],
            'a comparison of shops' => [self::data(['offers' => ['@type' => 'AggregateOffer', 'lowPrice' => 3308, 'highPrice' => '4206', 'offerCount' => '10', 'priceCurrency' => 'CZK']]),
                ['low' => 3308.0, 'high' => 4206.0, 'offers' => 10]],
            'the crown written as shops write it, and a used thing sold out' => [self::data(['offers' => ['price' => '1 290,50 Kč', 'priceCurrency' => 'Kč',
                'availability' => 'http://schema.org/OutOfStock', 'itemCondition' => 'UsedCondition']]),
                ['low' => 1290.5, 'currency' => 'CZK', 'condition' => 'used', 'sold_out' => true]],
            'the paid price beside the crossed-out one' => [self::data(['offers' => ['@type' => 'Offer', 'priceSpecification' => [
                ['price' => 4999, 'priceCurrency' => 'CZK', 'priceType' => 'https://schema.org/StrikethroughPrice'],
                ['price' => 3999, 'priceCurrency' => 'CZK', 'valueAddedTaxIncluded' => 'false']]]]),
                ['low' => 3999.0, 'high' => 3999.0, 'vat_included' => false]],
            'several sizes on one page' => [self::data(['offers' => [['price' => 1290, 'priceCurrency' => 'CZK'], ['price' => 2190, 'priceCurrency' => 'CZK']]]),
                ['low' => 1290.0, 'high' => 2190.0, 'offers' => 2]],
            'data with raw line breaks and the type in small letters' => [
                "<script type=\"application/ld+json\">{\"@type\": \"product\", \"name\": \"Pam\u{11B}ť\n 16GB\", \"offers\": {\"price\": 13987, \"priceCurrency\": \"CZK\"}}</script>",
                ['low' => 13987.0]],
            'marks in the page itself, inside a marked page' => ['<body itemscope itemtype="https://schema.org/WebPage"><div itemscope itemtype="https://schema.org/Product">'
                .'<h1 itemprop="name">Paměť 16GB</h1><div itemprop="offers" itemscope itemtype="https://schema.org/Offer"><meta itemprop="price" content="6550">'
                .'<meta itemprop="priceCurrency" content="CZK"><link itemprop="availability" href="https://schema.org/InStock"></div></div></body>',
                ['low' => 6550.0, 'currency' => 'CZK', 'sold_out' => false, 'name' => 'Paměť 16GB']],
            'Open Graph tags' => ['<head><meta property="product:price:amount" content="649"><meta property="product:price:currency" content="CZK"></head>',
                ['low' => 649.0, 'currency' => 'CZK']],
        ];
    }

    public function test_no_price_is_read_where_the_page_states_none_of_its_own(): void
    {
        $offer = ['price' => 100, 'priceCurrency' => 'CZK'];
        $pages = [
            'a price of zero' => self::data(['offers' => ['price' => 0, 'priceCurrency' => 'CZK', 'availability' => 'https://schema.org/OutOfStock']]),
            'no currency' => self::data(['offers' => ['price' => 100, 'priceCurrency' => '']]),
            'words instead of a price' => self::data(['offers' => ['price' => 'na dotaz', 'priceCurrency' => 'CZK']]),
            'a list of goods' => '<script type="application/ld+json">'.json_encode([['@type' => 'Product', 'name' => 'A', 'offers' => $offer], ['@type' => 'Product', 'name' => 'B', 'offers' => $offer]]).'</script>',
            'an article' => '<h1>Paměti zdražily na 3 500 Kč</h1>',
            'an empty page' => '',
        ];
        foreach ($pages as $case => $html) {
            $this->assertNull(PublishedPrice::fromHtml($html, self::URL), $case);
        }
    }

    public function test_the_same_reading_gives_the_search_the_codes_of_such_pages(): void
    {
        $broken = "<script type=\"application/ld+json\">{\"@type\": \"product\", \"name\": \"SSD\", \"mpn\": \"MZ9-512\", \"description\": \"line one\nline two\"}</script>";

        $this->assertSame(['name' => 'SSD', 'mpn' => 'MZ9-512'], ProductSourcePageMetadata::fromHtml($broken, self::URL)['product']);
    }

    /** @param array<string, mixed> $product */
    private static function data(array $product): string
    {
        return '<html><head><script type="application/ld+json">'.json_encode(['@context' => 'https://schema.org', '@type' => 'Product', 'name' => 'Paměť 16GB', ...$product], JSON_UNESCAPED_UNICODE).'</script></head><body></body></html>';
    }
}
