<?php

namespace App\Services\Catalog;

use App\Jobs\TranslateProductText;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Services\Products\ProductCatalogIdentity;

/**
 * The product title built from the category's parts (decision of 2026-11-13): «{brand} {mpn}
 * {ram} {memory_type}-{data_rate} {module_type}». The server builds it, so the same facts give
 * the same title; a model wrote «Desktop Processor, Tray» on one card and «(Tray)» on the next.
 * A part with no value drops out with what stands before and after it. Without a brand, a model
 * or a code nothing is built and the title stays as it was.
 */
class TitleComposer
{
    /** Parts every category offers besides the characteristics of its form. */
    public const array PRODUCT_PARTS = ['brand', 'model', 'mpn', 'sku', 'color', 'condition', 'text'];

    /** The most renames the admin's window lists at once, each with a tick of its own. */
    public const int LISTED = 300;

    /** The condition as the card's English title says it; a new product says nothing. */
    private const array CONDITIONS = ['open_box' => 'Open Box', 'used' => 'Used', 'refurbished' => 'Refurbished'];

    /** @param  array<string, string>  $facts  part => value */
    public function compose(?Category $category, array $facts): ?string
    {
        return $this->build((array) ($category?->standardSource('title')?->title_parts ?? []), $facts);
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $parts
     * @param  array<string, string>  $facts
     */
    public function build(array $parts, array $facts): ?string
    {
        $title = '';
        $glue = false;
        $identified = false;
        foreach ($parts as $part) {
            $name = (string) ($part['part'] ?? '');
            $value = trim((string) ($name === 'text' ? ($part['text'] ?? '') : ($facts[$name] ?? '')));
            if ($value === '') {
                continue;
            }
            $identified = $identified || in_array($name, ['brand', 'model', 'mpn', 'sku'], true);
            $piece = (string) ($part['before'] ?? '').$value.(string) ($part['after'] ?? '');
            $title .= ($title === '' || $glue ? '' : ' ').$piece;
            $glue = (bool) ($part['glue'] ?? false);
        }
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));

        return $identified && $title !== '' ? mb_substr($title, 0, 255) : null;
    }

    /** The title of a product in the catalog. */
    public function forProduct(Product $product): ?string
    {
        return $this->compose($product->category()->first(), $this->productFacts($product));
    }

    /** The title of a draft's card. */
    public function forDraft(ProductDraft $draft): ?string
    {
        $category = filled($draft->category) ? Category::query()->where('slug', $draft->category)->first() : null;

        return $this->compose($category, $this->draftFacts($draft));
    }

    /**
     * What a catalog product says, part by part. A value its configurations differ in is not
     * the product's: it does not go into the title.
     *
     * @return array<string, string>
     */
    public function productFacts(Product $product): array
    {
        $product->loadMissing(['brand', 'variants', 'attributes.definition', 'variants.attributes.definition']);
        $variants = $product->variants->sortByDesc('is_default')->values();
        $default = $variants->first();
        $facts = ['brand' => (string) $product->brand?->name, 'model' => (string) $product->model,
            'mpn' => (string) $default?->mpn, 'sku' => (string) $default?->sku, 'color' => (string) $default?->color,
            'condition' => self::CONDITIONS[$default?->condition] ?? ''];
        foreach ($product->attributes->whereNull('product_variant_id') as $value) {
            if ($value->definition !== null) {
                $facts[$value->definition->key] = CategoryStandard::written((string) $value->value, $value->unit);
            }
        }
        $byKey = [];
        foreach ($variants as $variant) {
            foreach ($variant->attributes as $value) {
                if ($value->definition !== null) {
                    $byKey[$value->definition->key][] = CategoryStandard::written((string) $value->value, $value->unit);
                }
            }
        }
        foreach ($byKey as $key => $values) {
            if (count($values) === $variants->count() && count(array_unique($values)) === 1) {
                $facts[$key] = $values[0];
            }
        }

        return $facts;
    }

    /** @return array<string, string> what a draft's card says, part by part */
    public function draftFacts(ProductDraft $draft): array
    {
        $identifiers = ProductCatalogIdentity::identifiers((array) ($draft->specifications ?? []));
        $facts = ['brand' => (string) $draft->brand, 'model' => (string) $draft->model, 'mpn' => (string) ($identifiers['mpn'] ?? ''),
            'sku' => (string) ($identifiers['sku'] ?? ''), 'color' => (string) $draft->color,
            'condition' => self::CONDITIONS[$draft->condition] ?? ''];
        $dictionary = app(AttributeDictionary::class);
        foreach ((array) ($draft->specifications ?? []) as $specification) {
            if (! is_array($specification) || ! is_scalar($specification['value'] ?? null)) {
                continue;
            }
            $key = $dictionary->find(is_string($specification['key'] ?? null) ? $specification['key'] : null,
                is_string($specification['name'] ?? null) ? $specification['name'] : null)?->key ?? (string) ($specification['key'] ?? '');
            if ($key !== '' && ! isset($facts[$key])) {
                $facts[$key] = CategoryStandard::written((string) $specification['value'], $specification['unit'] ?? null);
            }
        }

        return $facts;
    }

    /**
     * What the template makes of a product's title: null when it builds none, or the product is called so already.
     *
     * @return array{from: string, to: string}|null
     */
    public function renameOf(Product $product): ?array
    {
        return self::changed($product, $this->forProduct($product));
    }

    /**
     * The category's products whose title the template changes, the oldest first: at most `$most` of them, all of them
     * with null. Every product is looked at until the list is full - looking at the first three hundred only never
     * reached the ones behind them.
     *
     * @return array<int, array{from: string, to: string}> by product id
     */
    public function renames(Category $category, ?int $most = self::LISTED): array
    {
        $renames = [];
        $templates = [];
        $products = Product::query()->whereIn('category_id', app(CategoryStandard::class)->treeIds($category))
            ->with(['category', 'brand', 'variants', 'attributes.definition', 'variants.attributes.definition'])->lazyById(200);
        foreach ($products as $product) {
            // The template is the category's: read once for all its products.
            $templates[$product->category_id] ??= (array) ($product->category?->standardSource('title')?->title_parts ?? []);
            $rename = self::changed($product, $this->build($templates[$product->category_id], $this->productFacts($product)));
            if ($rename !== null) {
                $renames[(int) $product->id] = $rename;
            }
            if ($most !== null && count($renames) >= $most) {
                break;
            }
        }

        return $renames;
    }

    /**
     * Gives products the titles their template makes: of `$renames` the ones a person chose, ticked in the admin's list or
     * agreed to in the chat. A product that is not among the renames keeps its title, whoever names it.
     *
     * @param  array<int, array{from: string, to: string}>  $renames  as `renames()` and `renameOf()` tell them
     * @param  iterable<int|string>  $chosen  product ids
     * @return array<int, array{from: string, to: string}> what was renamed
     */
    public function rename(array $renames, iterable $chosen): array
    {
        $done = [];
        foreach ($chosen as $id) {
            $product = isset($renames[(int) $id]) ? Product::query()->find((int) $id) : null;
            if ($product !== null) {
                $this->retitle($product, $renames[$product->id]['to']);
                $done[(int) $product->id] = $renames[$product->id];
            }
        }

        return $done;
    }

    /** @return array{from: string, to: string}|null */
    private static function changed(Product $product, ?string $title): ?array
    {
        return $title === null || $title === $product->title ? null : ['from' => (string) $product->title, 'to' => $title];
    }

    /** Gives a product its new title; the address stays, the translated titles are made again. */
    public function retitle(Product $product, string $title): void
    {
        $translations = (array) ($product->translations ?? []);
        foreach ($translations as $locale => $texts) {
            if (is_array($texts)) {
                unset($translations[$locale]['title']);
            }
        }
        $product->forceFill(['title' => $title, 'translations' => $translations ?: null])->save();
        TranslateProductText::dispatch($product->id)->afterCommit();
    }

    /**
     * The template as a line: «{brand} {mpn} {ram} {memory_type}-{data_rate}».
     *
     * @param  array<array-key, array<string, mixed>>  $parts
     */
    public static function template(array $parts): string
    {
        $line = '';
        $glue = false;
        foreach ($parts as $part) {
            $name = (string) ($part['part'] ?? '');
            if ($name === '') {
                continue;
            }
            $value = $name === 'text' ? (string) ($part['text'] ?? '') : '{'.$name.'}';
            $line .= ($line === '' || $glue ? '' : ' ').($part['before'] ?? '').$value.($part['after'] ?? '');
            $glue = (bool) ($part['glue'] ?? false);
        }

        return $line;
    }
}
