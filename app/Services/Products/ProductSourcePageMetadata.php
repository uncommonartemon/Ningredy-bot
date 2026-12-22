<?php

namespace App\Services\Products;

use App\Services\Photos\ImageUrls;
use DOMDocument;
use DOMElement;
use DOMXPath;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;

/** Observed page identity, separate from search-result labels and recommendations. */
final class ProductSourcePageMetadata
{
    /** The page as a document, or null when it is empty, too large or no HTML. */
    public static function document(string $html): ?DOMXPath
    {
        if ($html === '' || strlen($html) > 5_000_000) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $loaded = $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded ? new DOMXPath($document) : null;
    }

    public static function fromHtml(string $html, string $url): array
    {
        $xpath = self::document($html);
        if ($xpath === null) {
            return [];
        }

        $canonical = null;
        $alternates = [];
        foreach ($xpath->query('//link[@href]') ?: [] as $node) {
            $rel = preg_split('/\s+/', strtolower($node->getAttribute('rel'))) ?: [];
            $href = self::absoluteUrl($node->getAttribute('href'), $url);
            if (in_array('canonical', $rel, true) && $href !== null) {
                $canonical = $href;
            }
            if (in_array('alternate', $rel, true) && $node->hasAttribute('hreflang') && $href !== null) {
                $alternates[] = $href;
            }
        }

        $product = self::ownProduct($xpath, $url, $canonical);
        $identity = [];
        foreach (['name', 'model', 'sku', 'mpn', 'gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14'] as $field) {
            $value = $product[$field] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                $identity[$field] = trim((string) $value);
            }
        }

        $titles = [];
        foreach (['//title', '//h1', '//meta[@property="og:title"]/@content', '//meta[@name="twitter:title"]/@content'] as $query) {
            foreach ($xpath->query($query) ?: [] as $node) {
                $text = trim(preg_replace('/\s+/u', ' ', $node->nodeValue) ?? '');
                if ($text !== '') {
                    $titles[] = $text;
                }
            }
        }
        $images = self::imageUrls($product['image'] ?? [], $url);

        return [
            'observed_url' => $url,
            'canonical_url' => $canonical,
            'alternate_urls' => array_values(array_unique($alternates)),
            'titles' => array_values(array_unique($titles)),
            'product' => $identity,
            'product_image_urls' => $images,
        ];
    }

    /**
     * The product this page is about as the page itself describes it for search engines: the raw schema.org node with
     * everything in it, or an empty array when the page names none or several and none of them as its own.
     *
     * @return array<string, mixed>
     */
    public static function ownProduct(DOMXPath $xpath, string $url, ?string $canonical = null): array
    {
        $products = [];
        foreach ($xpath->query('//script[@type="application/ld+json"]') ?: [] as $node) {
            self::collectProducts(self::structuredData($node->nodeValue), $products);
        }
        if ($products === []) {
            // Retain native microdata identity, but never collect identifiers
            // from every recommendation card as if they belonged to this item.
            // A page marked as a page around it («WebPage») is no such card.
            foreach ($xpath->query('//*[@itemscope and (@itemtype="https://schema.org/Product" or @itemtype="http://schema.org/Product")'
                .' and not(ancestor::*[@itemscope and not(contains(@itemtype, "schema.org/WebPage") or contains(@itemtype, "schema.org/ItemPage"))])]') ?: [] as $node) {
                $product = ['@type' => 'Product'];
                foreach ($xpath->query('.//*[@itemprop]', $node) ?: [] as $property) {
                    $parent = $property->parentNode;
                    while ($parent !== null && $parent !== $node && ! ($parent instanceof DOMElement && $parent->hasAttribute('itemscope'))) {
                        $parent = $parent->parentNode;
                    }
                    if ($parent !== $node) {
                        continue;
                    }
                    if ($property->hasAttribute('itemscope')) {
                        if ($property->getAttribute('itemprop') === 'offers') {
                            $product['offers'][] = self::microdataFields($xpath, $property);
                        }

                        continue;
                    }
                    $value = $property->getAttribute('content') ?: $property->getAttribute('href') ?: $property->nodeValue;
                    $product[$property->getAttribute('itemprop')] = trim($value);
                }
                $products[] = $product;
            }
        }
        // Prefer the entity that explicitly owns this page. ItemList and
        // isRelatedTo objects never enter this collection in the first place.
        $pageKeys = array_map(self::urlKey(...), array_filter([$url, $canonical]));
        $bound = array_values(array_filter($products, function (array $product) use ($pageKeys, $url): bool {
            foreach (['url', '@id', 'mainEntityOfPage'] as $key) {
                $value = $product[$key] ?? null;
                $value = is_array($value) ? ($value['@id'] ?? $value['url'] ?? null) : $value;
                if (is_string($value) && in_array(self::urlKey(self::absoluteUrl($value, $url) ?? ''), $pageKeys, true)) {
                    return true;
                }
            }

            return false;
        }));

        return count($bound) === 1 ? $bound[0] : (count($products) === 1 ? $products[0] : []);
    }

    /** @return array<string, string> the plain fields inside one marked block, such as the price and the currency of an offer */
    private static function microdataFields(DOMXPath $xpath, DOMElement $block): array
    {
        $fields = [];
        foreach ($xpath->query('.//*[@itemprop and not(@itemscope)]', $block) ?: [] as $field) {
            $fields[$field->getAttribute('itemprop')] ??= trim($field->getAttribute('content') ?: $field->getAttribute('href') ?: $field->nodeValue);
        }

        return $fields;
    }

    /** A declared alternate is a reserve route, not proof that its pixels match. */
    public static function mirrorEvidence(array $left, array $right): ?array
    {
        $a = $left['_preflight_page_identity'] ?? [];
        $b = $right['_preflight_page_identity'] ?? [];
        $aUrl = self::urlKey($a['observed_url'] ?? '');
        $bUrl = self::urlKey($b['observed_url'] ?? '');
        if ($aUrl === '' || $bUrl === '' || $aUrl === $bUrl) {
            return null;
        }

        $sameIdentifier = false;
        foreach (['sku', 'mpn', 'gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14'] as $key) {
            $av = $a['product'][$key] ?? null;
            $bv = $b['product'][$key] ?? null;
            if ($av !== null && $bv !== null) {
                if (strcasecmp($av, $bv) !== 0) {
                    return null;
                }
                $sameIdentifier = true;
            }
        }
        $canonical = self::urlKey($a['canonical_url'] ?? '');
        $sameCanonical = $canonical !== '' && $canonical === self::urlKey($b['canonical_url'] ?? '')
            && trim((string) parse_url($canonical, PHP_URL_PATH), '/') !== '';
        $reciprocal = in_array($bUrl, array_map(self::urlKey(...), $a['alternate_urls'] ?? []), true)
            && in_array($aUrl, array_map(self::urlKey(...), $b['alternate_urls'] ?? []), true);
        if (! $sameIdentifier || (! $sameCanonical && ! $reciprocal)) {
            return null;
        }

        $assets = static function (array $urls): array {
            $keys = array_values(array_unique(array_map(ImageUrls::imageAssetKey(...), $urls)));
            sort($keys);

            return $keys;
        };
        $aAssets = $assets($a['product_image_urls'] ?? []);
        $bAssets = $assets($b['product_image_urls'] ?? []);

        return [
            'reason' => $sameCanonical ? 'shared_observed_canonical' : 'reciprocal_observed_alternates',
            'matching_observed_identifier' => true,
            'same_observed_product_assets' => count($aAssets) >= 2 && $aAssets === $bAssets,
            'product_asset_count' => count($bAssets),
        ];
    }

    /** A shop's text with raw line breaks inside breaks JSON's rules, not its meaning: they are read as spaces. */
    private static function structuredData(string $json): mixed
    {
        return json_decode($json, true) ?? json_decode((string) preg_replace('/[\x00-\x1F]+/', ' ', $json), true);
    }

    private static function collectProducts(mixed $node, array &$products, int $depth = 0): void
    {
        if (! is_array($node) || $depth > 8) {
            return;
        }
        if (array_is_list($node)) {
            foreach ($node as $item) {
                self::collectProducts($item, $products, $depth + 1);
            }

            return;
        }
        // Shops write the type in any case («product»), with the vocabulary's address or without it.
        $types = array_map(fn (mixed $type): string => is_string($type) ? strtolower((string) preg_replace('#^https?://schema\.org/#i', '', $type)) : '', (array) ($node['@type'] ?? []));
        if (in_array('product', $types, true)) {
            $products[] = $node;
        }
        foreach (['@graph', 'mainEntity'] as $key) {
            self::collectProducts($node[$key] ?? null, $products, $depth + 1);
        }
    }

    private static function imageUrls(mixed $image, string $base, int $depth = 0): array
    {
        if ($depth > 8) {
            return [];
        }
        if (is_string($image)) {
            $url = self::absoluteUrl($image, $base);

            return $url === null ? [] : [$url];
        }
        if (! is_array($image)) {
            return [];
        }
        if (! array_is_list($image)) {
            return self::imageUrls($image['contentUrl'] ?? $image['url'] ?? [], $base, $depth + 1);
        }

        return array_values(array_unique(array_merge([], ...array_map(fn ($item): array => self::imageUrls($item, $base, $depth + 1), $image))));
    }

    private static function absoluteUrl(string $href, string $base): ?string
    {
        try {
            $url = (string) UriResolver::resolve(new Uri($base), new Uri(html_entity_decode(trim($href), ENT_QUOTES | ENT_HTML5)));

            return $href !== '' && in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) ? $url : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function urlKey(string $url): string
    {
        return rtrim(explode('#', trim($url), 2)[0], '/');
    }
}
