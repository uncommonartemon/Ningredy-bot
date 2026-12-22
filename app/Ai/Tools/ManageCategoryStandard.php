<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\RecordsOperations;
use App\Exceptions\RefusedInTheChat;
use App\Models\Category;
use App\Models\Product;
use App\Models\TelegramUpdate;
use App\Services\Catalog\CatalogMap;
use App\Services\Catalog\CategoryStandard;
use App\Services\Catalog\TitleComposer;
use App\Services\Products\CatalogLocales;
use App\Services\Telegram\ShownChanges;
use App\Services\Telegram\TelegramDatabaseOperator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/**
 * What the buttons of a category's page do with its products, from the chat (decision of 2026-12-22): the products
 * against the category's form, their values written as the form writes them, their titles made by its template. The page
 * shows what will change before its button does it, and so does the chat: a preview, and the change on the person's word
 * in a later message. Only what was shown is written (`ShownChanges`): a title somebody typed is never replaced unseen.
 * The writing itself is the page's own (`CategoryStandard::standardizeValues()`, `TitleComposer::rename()`).
 */
class ManageCategoryStandard implements Tool
{
    use RecordsOperations;

    private const array ACTIONS = ['report', 'standardize', 'rename'];

    /** The rows one answer lists; the rest are counted, and `offset` lists them. */
    private const int ROWS = 30;

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'A category\'s products against its standard - its form of characteristics and its title template - as the buttons of the category\'s '
            .'page in the admin. action=report («чего не хватает у SSD», «проверь память по форме»): `filled` of `of` fields over all its products, '
            .'`missing` - what is lacking and at how many products, then the products that lack something. action=standardize («приведи значения к '
            .'форме»): values written as the form\'s examples write them, «8гб» as «8 GB»; the meaning stays. action=rename («переименуй по шаблону»): '
            .'titles made by the category\'s template; one product («собери название товара 12») by product_id instead of the category. '
            .'standardize and rename take two messages. mode=preview writes nothing: `rows` are «было → станет», `more` how many are not listed. '
            .'Show them and ask. Only after the person agreed, in their next message, mode=apply writes what was shown: all of it, or with '
            .'product_ids the products they named. A title or a value changed since, or a product added since, is not written: `left` or `problems` '
            .'names it - show it anew. With `problems` nothing was written. The page addresses stay, the translations are made again by themselves.';
    }

    public function handle(Request $request): Stringable|string
    {
        try {
            app(TelegramDatabaseOperator::class)->assertAuthorized($this->update);
            $action = $request->string('action')->toString();
            if (! in_array($action, self::ACTIONS, true)) {
                throw RefusedInTheChat::because('unknown_action', 'The action is one of: '.implode(', ', self::ACTIONS).'.');
            }
            $product = $action === 'rename' && ($request['product_id'] ?? null) !== null ? self::product($request->integer('product_id')) : null;
            $category = $product === null ? self::category($request->string('category')->toString()) : null;
            $named = array_values(array_unique(array_map('intval', array_filter((array) $request->array('product_ids'), 'is_numeric')))) ?: null;
            $offset = max(0, $request->integer('offset'));

            return $this->json(match (true) {
                $action === 'report' => $this->report($category, $offset),
                $request->string('mode')->toString() === 'apply' => $this->apply($action, $category, $product, $named),
                default => $this->preview($action, $category, $product, $named, $offset),
            });
        } catch (RefusedInTheChat $refused) {
            return $this->json(['ok' => false, 'written' => false, 'problems' => $refused->problems]);
        } catch (Throwable $exception) {
            // An answer the assistant can repeat; a thrown one ends the whole request.
            return $this->json(['ok' => false, 'written' => false, 'error' => mb_substr($exception->getMessage(), 0, 800)]);
        }
    }

    /**
     * The whole category in numbers first, then the products that lack something, the ones that lack most on top.
     *
     * @return array<string, mixed>
     */
    private function report(Category $category, int $offset): array
    {
        $standard = app(CategoryStandard::class);
        $source = $category->standardSource('form') ?? throw self::noForm($category);
        $report = collect($standard->productReport($category, null, CatalogLocales::telegramCardLocale()));
        $lacking = $report->filter(fn (array $row): bool => $row['missing'] !== [] || $row['inexact'] !== [])
            ->sortByDesc(fn (array $row): int => count($row['missing']))->values();
        $listed = $lacking->slice($offset, self::ROWS);

        return ['ok' => true, ...self::about($category),
            // A kind without a form of its own is read by its parent's: the answer says whose.
            'form_of' => $source->slug,
            'products' => $report->count(), 'complete' => $report->count() - $lacking->count(),
            'filled' => (int) $report->sum('filled'), 'of' => (int) $report->sum('total'),
            'missing' => $report->pluck('missing')->flatten()->countBy()->sortDesc()
                ->map(fn (int $products, string $name): array => ['characteristic' => $name, 'products' => $products])->values()->all(),
            'inexact' => $report->sum(fn (array $row): int => count($row['inexact'])),
            'values_to_standardize' => count($standard->standardizeValues($category, false)),
            'rows' => $listed->map(fn (array $row): array => array_filter(['product_id' => $row['id'], 'product' => $row['title'],
                'filled' => $row['filled'], 'of' => $row['total'], 'missing' => $row['missing'], 'inexact' => $row['inexact']],
                fn (mixed $value): bool => $value !== []))->values()->all(),
            'more' => max(0, $lacking->count() - $offset - $listed->count()),
            'next' => 'Say the totals first, then what is missing most, then the products. `inexact` is a value that is none of the variants the form '
                .'names: a person corrects it. What a product lacks is looked for on request by AddProductSpecifications.'];
    }

    /**
     * @param  list<int>|null  $named
     * @return array<string, mixed>
     */
    private function preview(string $action, ?Category $category, ?Product $product, ?array $named, int $offset): array
    {
        $changes = $this->changes($action, $category, $product);
        [$chosen, $unchanged] = $this->ofNamed($changes, $category, $named);
        app(ShownChanges::class)->show($this->update, $action, $chosen);

        return ['ok' => true, 'written' => false, ...self::about($category, $product),
            'changes' => count($chosen), 'products' => self::productsIn($chosen),
            ...self::rows($action, $chosen, $offset),
            ...($unchanged === [] ? [] : ['unchanged' => $unchanged]),
            'next' => $chosen === [] ? 'Nothing differs from the standard: there is nothing to apply.'
                : 'Nothing is written yet. Show `rows` as «было → станет», say how many more there are, and ask. After the person agreed, in their next '
                    .'message, call this again with mode=apply and the same '.($product === null ? 'category' : 'product_id')
                    .': as it is for all of it, with product_ids for the ones they named.'];
    }

    /**
     * What was shown is written; everything is read again inside the operation, so the message handled twice is answered
     * with what it did the first time and not with «nothing left to change».
     *
     * @param  list<int>|null  $named
     * @return array<string, mixed>
     */
    private function apply(string $action, ?Category $category, ?Product $product, ?array $named): array
    {
        return $this->recordOperation($this->update, class_basename(self::class), $action === 'rename' ? 'rename_by_template' : 'standardize_values',
            ['category' => $category?->slug, 'product_id' => $product?->id, 'product_ids' => $named],
            function () use ($action, $category, $product, $named): array {
                $changes = $this->changes($action, $category, $product);
                [$chosen, $unchanged] = $this->ofNamed($changes, $category, $named);
                [$agreed, $left] = $this->agreed($action, $chosen, $named !== null);
                $done = $action === 'rename'
                    ? app(TitleComposer::class)->rename($agreed, array_keys($agreed))
                    : array_column(app(CategoryStandard::class)->standardizeValues($category, true, array_keys($agreed)), null, 'value');
                $written = array_intersect_key($agreed, $done);

                return ['written' => $written !== [], ...self::about($category, $product),
                    'changed' => count($written), 'products' => self::productsIn($written),
                    ...self::rows($action, $written),
                    ...($unchanged === [] ? [] : ['unchanged' => $unchanged]),
                    ...($left === [] ? [] : ['left' => $left])];
            }, $product === null ? Category::class : Product::class, $product?->id ?? $category?->id);
    }

    /**
     * What the standard changes now, by the id of what changes: a product for a title, a value for a value.
     *
     * @return array<int, array{product: int, from: string, to: string, name?: string}>
     */
    private function changes(string $action, ?Category $category, ?Product $product): array
    {
        if ($action === 'standardize') {
            return $category->standardSource('form') === null ? throw self::noForm($category)
                : array_column(app(CategoryStandard::class)->standardizeValues($category, false), null, 'value');
        }
        $composer = app(TitleComposer::class);
        if ($product !== null) {
            if ($composer->forProduct($product) === null) {
                throw $product->category?->standardSource('title') === null ? self::noTemplate($product->category)
                    : RefusedInTheChat::because('nothing_to_build_from', 'The product has neither a brand nor a model nor a code, and a title is not built without one. Say so; the title stays.');
            }
            $renames = array_filter([(int) $product->id => $composer->renameOf($product)]);
        } else {
            $renames = $composer->renames($category, null);
            if ($renames === [] && $category->standardSource('title') === null) {
                throw self::noTemplate($category);
            }
        }

        return collect($renames)->map(fn (array $rename, int $id): array => ['product' => $id, ...$rename])->all();
    }

    /**
     * The changes of the products a person named, and which of those products have none: they are as the standard has
     * them already. A product that is not in the category is asked about, not passed over.
     *
     * @param  array<int, array{product: int, from: string, to: string, name?: string}>  $changes
     * @param  list<int>|null  $named
     * @return array{0: array<int, array{product: int, from: string, to: string, name?: string}>, 1: list<int>}
     */
    private function ofNamed(array $changes, ?Category $category, ?array $named): array
    {
        if ($named === null || $category === null) {
            return [$changes, []];
        }
        $known = Product::query()->whereKey($named)->whereIn('category_id', app(CategoryStandard::class)->treeIds($category))
            ->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $strange = array_values(array_diff($named, $known));
        if ($strange !== []) {
            throw RefusedInTheChat::because('not_in_category', 'These products are not in this category, or there are none with these ids. Check the ids with the person.',
                ['product_ids' => $strange]);
        }
        $chosen = array_filter($changes, fn (array $change): bool => in_array($change['product'], $named, true));

        return [$chosen, array_values(array_diff($named, array_column($chosen, 'product')))];
    }

    /**
     * Which of the changes the person agreed to. Of products named one by one all must have been shown, or nothing is
     * written; of the whole, what was not shown stays and is told.
     *
     * @param  array<int, array{product: int, from: string, to: string, name?: string}>  $chosen
     * @return array{0: array<int, array{product: int, from: string, to: string, name?: string}>, 1: array<string, mixed>}
     */
    private function agreed(string $action, array $chosen, bool $named): array
    {
        $states = app(ShownChanges::class)->states($this->update, $action, $chosen);
        $agreed = array_filter($chosen, fn (int $id): bool => $states[$id] === ShownChanges::AGREED, ARRAY_FILTER_USE_KEY);
        $others = array_diff_key($chosen, $agreed);
        if ($others === []) {
            return [$agreed, []];
        }
        $products = collect($others)->mapWithKeys(fn (array $change, int $id): array => [$change['product'] => $states[$id]]);
        if ($agreed === [] || $named) {
            throw RefusedInTheChat::because($products->contains(ShownChanges::NOT_SHOWN) ? ShownChanges::NOT_SHOWN : ShownChanges::CHANGED,
                'The person has not seen this change as it is now. Call mode=preview, show «было → станет» and wait for their word; it cannot be applied in the message it is shown in.',
                ['product_ids' => $products->keys()->take(self::ROWS)->all(), 'products' => $products->count()]);
        }

        return [$agreed, ['products' => $products->count(),
            'rows' => $products->take(self::ROWS)->map(fn (string $state, int $id): array => ['product_id' => $id, 'reason' => $state])->values()->all(),
            'hint' => 'Changed or added after the preview, so left as they are. Say so and offer to show them.']];
    }

    /**
     * «Было → станет», the first of them and how many more.
     *
     * @param  array<int, array{product: int, from: string, to: string, name?: string}>  $changes
     * @return array{rows: list<array<string, mixed>>, more: int}
     */
    private static function rows(string $action, array $changes, int $offset = 0): array
    {
        $listed = collect($changes)->slice($offset, self::ROWS)->values();
        // A title is the row itself; a value names its product beside it.
        $titles = $action === 'rename' ? collect() : Product::query()->whereKey($listed->pluck('product')->unique()->all())->pluck('title', 'id');

        return ['rows' => $listed->map(fn (array $change): array => ['product_id' => $change['product'],
            ...($action === 'rename' ? [] : ['product' => $titles[$change['product']] ?? null, 'characteristic' => $change['name'] ?? null]),
            'from' => $change['from'], 'to' => $change['to']])->all(),
            'more' => max(0, count($changes) - $offset - $listed->count())];
    }

    /** @param  array<int, array{product: int}>  $changes */
    private static function productsIn(array $changes): int
    {
        return count(array_unique(array_column($changes, 'product')));
    }

    /** @return array<string, mixed> what the answer is about */
    private static function about(?Category $category, ?Product $product = null): array
    {
        return $product !== null ? ['product_id' => (int) $product->id]
            : ['category' => $category->slug, 'category_name' => app(CatalogMap::class)->path((string) $category->slug)];
    }

    private static function category(string $slug): Category
    {
        return Category::query()->where('slug', $slug)->where('is_active', true)->first()
            ?? throw RefusedInTheChat::because('category_not_found', 'Name the category by its slug from the catalog map.', ['category' => $slug]);
    }

    private static function product(int $id): Product
    {
        return Product::query()->find($id)
            ?? throw RefusedInTheChat::because('product_not_found', 'No product has this id. Find it with the catalog search.', ['product_id' => $id]);
    }

    private static function noForm(Category $category): RefusedInTheChat
    {
        return RefusedInTheChat::because('no_form', 'Neither this category nor its parent has a form, so there is nothing to compare its products with. Say so; '
            .'the form is rows of attribute_definition_category with is_default=true (ManageDatabase), or the category\'s page in the admin.', ['category' => $category->slug]);
    }

    private static function noTemplate(?Category $category): RefusedInTheChat
    {
        return RefusedInTheChat::because('no_template', 'Neither this category nor its parent has a title template, so no title is built. Say so; the template is '
            .'categories.title_parts (ManageDatabase), or the category\'s page in the admin.', ['category' => $category?->slug]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(self::ACTIONS)->required(),
            'category' => $schema->string()->enum(app(CatalogMap::class)->slugs())->description('The category\'s slug from the catalog map; a node with kinds stands for all of them. Not needed with product_id.'),
            'mode' => $schema->string()->enum(['preview', 'apply'])->description('For standardize and rename: preview (when omitted) shows, apply writes what an earlier message showed and the person agreed to.'),
            'product_id' => $schema->integer()->description('For rename: one product, by the template of its own category.'),
            'product_ids' => $schema->array()->max(500)->items($schema->integer())->description('Only these products of the category, when the person named some of them; omitted - all.'),
            'offset' => $schema->integer()->min(0)->description('For report and preview: how many rows to pass over, when the person asks for the rest.'),
        ];
    }
}
