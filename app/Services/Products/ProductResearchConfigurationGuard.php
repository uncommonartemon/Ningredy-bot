<?php

namespace App\Services\Products;

use App\Services\ProductSearch\Codes\ProductCodeLookup;
use App\Services\ProductSearch\Research\ResearchSourceRoles;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ProductResearchConfigurationGuard
{
    private const IDENTITY_KEYS = ['sku', 'mpn', 'ean', 'upc', 'gtin'];

    /** Rows that name the product sold; a barcode row is judged elsewhere. */
    private const OPERATOR_IDENTITY_KEYS = ['sku', 'mpn', 'part_number', 'product_code'];

    private const CONFIGURATION_KEYS = [
        'cpu', 'gpu', 'ram', 'storage', 'display', 'screen_size',
        'refresh_rate', 'color', 'pack_count', 'module_count',
    ];

    private const string SIZE = '/(?<![\p{L}\d.,])(\d+(?:[.,]\d+)?)\s*(gb|tb|гб|тб)(?![\p{L}\d]|\/s)/iu';

    /**
     * @param  string  $request  what the operator wrote (message, label, query); used only when a code of theirs was observed nowhere
     * @return array<int, string>
     */
    public function issues(array $data, string $request = '', ?string $typedByOperator = null): array
    {
        if (($data['status'] ?? null) !== 'found') {
            return [];
        }

        $specifications = collect($data['specifications'] ?? [])
            ->filter(fn (mixed $item): bool => is_array($item))
            ->keyBy('key');
        $identity = collect(self::IDENTITY_KEYS)
            ->map(fn (string $key): string => trim((string) data_get($specifications->get($key), 'value', '')))
            ->first(fn (string $value): bool => $value !== '' && ! $this->ambiguous($value));
        $issues = [];

        if (! $identity && ! $this->hasObservedFullModel($data) && ! $this->hasObservedConfiguredProduct($data)
            && ! $this->hasLabelCodeWithObservedSibling($data, $specifications)
            && ! $this->hasObservedLineInTheAskedSize($data, $specifications, $request)) {
            $issues[] = 'The selected identity is unresolved: provide an observed reusable SKU/MPN/GTIN or selected_identity with the full model, single_product scope, observed source URL and verbatim excerpt. A family title, source publisher type, or letters and digits alone cannot identify one configuration. Keep useful sources and facts; missing identity evidence is not not_found. A product its maker sells only through a configurator, with no code for the whole machine, is selected as one concrete configuration: basis=configured_product, observed_model the line as the page names it, model the line plus the chosen processor, memory and storage, and those options in specifications as installed values.'
                .' A part that a page sells in several sizes without a code of its own is the line in the one size the operator asked for: basis=full_model, model the line plus that size, both in the excerpt, the size in specifications.';
        }
        // With a code already identifying the product, an honestly family-scoped
        // observation is provenance, not a second blocker (live #430: operator
        // label SKU kept, page model string names the family).
        if (! $identity && is_array($data['selected_identity'] ?? null)
            && ($data['selected_identity']['model_scope'] ?? null) !== 'single_product') {
            $issues[] = 'selected_identity still describes a product family or unknown scope, not one selected product.';
        }

        foreach (self::CONFIGURATION_KEYS as $key) {
            $value = trim((string) data_get($specifications->get($key), 'value', ''));

            if ($value !== '' && $this->ambiguous($value)) {
                $issues[] = $key.' describes alternatives instead of the installed/boxed value: '.$value;
            }
        }

        return [...$issues, ...$this->operatorCodeIssues($data, $specifications, $request, $typedByOperator ?? $request)];
    }

    /**
     * A code the operator wrote that no page showed is their label fact, and the
     * card names their product: the closest observed sibling lends its page,
     * photos and notes, never its codes. Live #206: the research listed the
     * label's P/N as unconfirmed, then wrote the sibling's 14-fm0001na and
     * BG3E7EA#ABU as sku, mpn, model and title - the operator's card described
     * a product they did not ask for. The prompt already says this; the tool
     * now refuses the answer and the repair loop fixes it.
     *
     * @param  Collection<string, array<string, mixed>>  $specifications
     * @return array<int, string>
     */
    /**
     * A code read from a photographed label that no page shows, while the product matching every
     * other fact of the label shows a code differing from it as a misreading would (decision of
     * 2026-11-13, the colleague's #333: «M471A1AG43MB1-CTD» read, «M471A4G43MB1-CTD» on every
     * page). Accepted only for a code the operator did not type themselves, and only when the two
     * codes are a few characters apart; the research names the product by the page code then.
     *
     * @return array{0: string, 1: string, 2: bool}|null the label reading, the page code, and whether the operator typed the reading
     */
    public static function misreadLabelCode(array $data, string $typedByOperator): ?array
    {
        $normal = static fn (string $value): string => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $value));
        $reported = $data['label_code_misread'] ?? null;
        if (! is_array($reported)) {
            return null;
        }
        $label = trim((string) ($reported['label_code'] ?? ''));
        $page = trim((string) ($reported['page_code'] ?? ''));
        [$labelPlain, $pagePlain] = [$normal($label), $normal($page)];
        $unconfirmed = collect((array) ($data['unconfirmed_operator_codes'] ?? []))->map(fn (mixed $code): string => $normal((string) $code));
        if (strlen($labelPlain) < 6 || strlen($pagePlain) < 6 || $labelPlain === $pagePlain
            || ! $unconfirmed->contains($labelPlain)
            || levenshtein($labelPlain, $pagePlain) > 3) {
            return null;
        }
        // A code the operator typed stays theirs - unless it differs from the page code in nothing
        // but characters that look alike (decision of 2026-11-29; the second installation's
        // «M321R2GA3EBO» typed for Samsung's «M321R2GA3EB0»: right pages refused, assembly failed
        // four times). Only a long code: a short one has too few characters to tell a slip by.
        $typed = str_contains($normal($typedByOperator), $labelPlain);
        if ($typed && (strlen($labelPlain) < 10 || self::lookAlike($labelPlain) !== self::lookAlike($pagePlain))) {
            return null;
        }

        return [$label, $page, $typed];
    }

    /** A code with the characters a person confuses folded together: O and 0, I, l and 1, S and 5, B and 8, G and 6, Z and 2. */
    private static function lookAlike(string $code): string
    {
        return strtr(strtoupper($code), ['O' => '0', 'I' => '1', 'L' => '1', 'S' => '5', 'B' => '8', 'G' => '6', 'Z' => '2']);
    }

    private function operatorCodeIssues(array $data, Collection $specifications, string $request, string $typedByOperator): array
    {
        $normal = static fn (string $value): string => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $value));
        $misread = self::misreadLabelCode($data, $typedByOperator);
        $unconfirmed = collect((array) ($data['unconfirmed_operator_codes'] ?? []))
            ->filter(fn (mixed $code): bool => is_string($code) && trim($code) !== '')
            ->map(fn (string $code): string => trim($code))
            // A barcode names no product line: an unobserved EAN leaves the model alone.
            ->reject(fn (string $code): bool => ctype_digit($normal($code)))
            // A misread label code is no code of the operator's: the page code takes its place.
            ->reject(fn (string $code): bool => $misread !== null && $normal($code) === $normal($misread[0]))
            ->values();
        if ($unconfirmed->isEmpty()) {
            return [];
        }
        $values = $specifications->map(fn (array $row): string => $normal((string) data_get($row, 'value', '')))->filter()->values();
        $issues = [];
        foreach ($unconfirmed as $code) {
            if (! $values->contains(fn (string $value): bool => str_contains($value, $normal($code)))) {
                $issues[] = "Operator code {$code} is unconfirmed but missing from specifications: keep it as their label fact in its own sku/mpn/model row, and name the observed sibling's code in research_notes.";
            }
        }
        $written = $normal($request).($misread === null ? '' : $normal($misread[1]));
        if ($written === '') {
            return $issues;
        }
        $theirs = $unconfirmed->implode(', ');
        foreach (self::OPERATOR_IDENTITY_KEYS as $key) {
            $value = trim((string) data_get($specifications->get($key), 'value', ''));
            if ($value !== '' && ! str_contains($written, $normal($value))) {
                $issues[] = "{$key} holds {$value}, a code the operator did not write, while their own code ({$theirs}) was observed nowhere: identity rows name the operator's product; the observed sibling's code belongs in research_notes and selected_identity.";
            }
        }
        $model = trim((string) ($data['model'] ?? ''));
        if ($model !== '' && ! str_contains($written, $normal($model))) {
            $issues[] = "model is {$model}, which the operator did not write, while their own code ({$theirs}) was observed nowhere: model and title name the operator's product; the sibling's code stays in research_notes and selected_identity.";
        }

        return $issues;
    }

    /**
     * A barcode the operator typed names one product, and it decides (decision of 2026-12-22). Live #962: «4719331355494 EAN»
     * came with an earlier question about an RTX 5070; Icecat and the shops named an RTX 5080 at once, and the research built
     * the 5070 all the same, with the barcode listed as a mismatch. The words around a barcode may come from another message
     * or from memory, the digits stand on the box.
     *
     * @param  list<array<string, mixed>>  $entries  what the code databases know about the codes of the request
     * @return array<string, mixed>|null the entry this answer disagrees with, its `barcode` as the operator typed it
     */
    public function barcodeConflict(array $data, array $entries, string $typedByOperator): ?array
    {
        $codes = fn (mixed $text): array => array_map(fn (string $code): string => str_pad($code, 14, '0', STR_PAD_LEFT), ProductCodeLookup::gtins((string) $text));
        // One product may carry several barcodes: any of its own is the same thing.
        $ofEntry = fn (array $entry): array => array_merge(...array_map($codes, [$entry['code'] ?? '', ...array_values((array) ($entry['gtins'] ?? []))]));
        $entries = collect($entries)->map(fn (array $entry): array => [...$entry, 'barcode' => collect(ProductCodeLookup::gtins($typedByOperator))
            ->first(fn (string $typed): bool => array_intersect($codes($typed), $ofEntry($entry)) !== [])])->whereNotNull('barcode');
        if (($data['status'] ?? null) !== 'found' || $entries->isEmpty()) {
            return null;
        }
        $chosen = collect($data['specifications'] ?? [])
            ->filter(fn (mixed $row): bool => is_array($row) && preg_match('/^(?:ean|upc|gtin|barcode)/', (string) ($row['key'] ?? '')) === 1)
            ->flatMap(fn (array $row): array => $codes($row['value'] ?? ''))->all();
        // Two barcodes in one message: the product of either is what was asked for.
        if ($entries->contains(fn (array $entry): bool => array_intersect($chosen, $ofEntry($entry)) !== [])
            || ($chosen === [] && data_get($data, 'code_lookup_verdict.decision') !== 'ignored')) {
            return null;
        }
        // A database entry can be wrong: the agent then keeps its product and lists the barcode here, and the operator reads that.
        $unconfirmed = $codes(implode(' ', array_filter((array) ($data['unconfirmed_operator_codes'] ?? []), is_string(...))));

        return $entries->first(fn (array $entry): bool => array_intersect($codes($entry['barcode']), $unconfirmed) === []);
    }

    /** What the agent is asked when its answer is another product than the barcode's. */
    public static function barcodeQuestion(array $entry): string
    {
        return 'The operator typed the barcode '.$entry['barcode'].', and '.($entry['source'] ?? 'a product database').' names it «'.($entry['title'] ?? 'another product')
            .'»; this answer is another product. A barcode names one product, the one on the box in the operator\'s hands, while the words beside it may come from'
            .' an earlier message or from memory. Select the product of the barcode: the barcode in its ean row, code_lookup_verdict used, and the words that do not'
            .' fit it in request_differences (requirement model or configuration). Only when pages show that the database entry is wrong, keep your product, list the'
            .' barcode in unconfirmed_operator_codes and say why in research_notes.';
    }

    /**
     * Real-world spec text for one exact SKU is full of "up to", "or", and
     * "depending" that describe how one fixed component behaves - "GPU
     * Boost up to 175W", "refresh rate up to 240Hz", "PD or DP over
     * Thunderbolt" - not that several different components could be
     * installed. Live evidence: this over-broad list rejected a real ASUS
     * ROG Strix SCAR 18 and HP OMEN 16 Max search on ordinary boost-clock/
     * refresh-rate phrasing alone, with no way for the model to phrase a
     * genuine single-SKU spec that avoids every one of these common words.
     * Only phrases that specifically claim several different components or
     * SKUs are legitimate signals.
     */
    private function ambiguous(string $value): bool
    {
        return preg_match(
            '/\b(?:product\s+family|families|variants?|varies\s+by\s+(?:sku|region|market|config|configuration)|multiple\s+(?:skus?|configurations?|variants?)|select\s+skus?|depending\s+on\s+(?:sku|region|market|config|configuration))\b/i',
            $value,
        ) === 1;
    }

    /**
     * The operator's own code, observed on no page, kept as their label fact in a row of
     * its own, with the closest observed sibling named in selected_identity by a verbatim
     * excerpt of its page: the path module 25 opened. Live 2026-11-02 (#157 on another
     * machine): «MZVLQ512HBLU-00B», typed short of the observed MZVLQ512HBLU-00B00, sat in
     * a label_code row; the identity check knew only sku/mpn/ean/upc/gtin rows and refused
     * three honest answers - no card. The row's name is the agent's; the code is the fact.
     *
     * @param  Collection<string, array<string, mixed>>  $specifications
     */
    private function hasLabelCodeWithObservedSibling(array $data, Collection $specifications): bool
    {
        $identity = $data['selected_identity'] ?? null;
        $normal = static fn (string $value): string => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $value));
        $codes = collect((array) ($data['unconfirmed_operator_codes'] ?? []))
            ->filter(fn (mixed $code): bool => is_string($code) && trim($code) !== '')
            ->map(fn (string $code): string => $normal($code))
            // A barcode names no product line.
            ->reject(fn (string $code): bool => $code === '' || ctype_digit($code));
        if ($codes->isEmpty() || ! is_array($identity) || ($identity['model_scope'] ?? null) !== 'single_product'
            || trim((string) ($identity['reason'] ?? '')) === '') {
            return false;
        }
        $observed = self::comparable((string) ($identity['observed_model'] ?? ''));
        $excerpt = self::comparable((string) ($identity['source_excerpt'] ?? ''));
        $rows = $specifications->map(fn (array $row): string => $normal((string) data_get($row, 'value', '')));

        return is_array(self::identitySource($data, $identity)) && $observed !== '' && ! $this->ambiguous($observed)
            && self::containsTokens($excerpt, $observed)
            && $codes->contains(fn (string $code): bool => $rows->contains($code));
    }

    private function hasObservedFullModel(array $data): bool
    {
        $model = trim((string) ($data['model'] ?? ''));
        $identity = $data['selected_identity'] ?? null;
        if ($model === '' || $this->ambiguous($model) || ! is_array($identity)
            || ($identity['basis'] ?? null) !== 'full_model' || ($identity['model_scope'] ?? null) !== 'single_product'
            || trim((string) ($identity['reason'] ?? '')) === '') {
            return false;
        }
        $needle = self::comparable($model);
        $observed = self::comparable((string) ($identity['observed_model'] ?? ''));
        $excerpt = self::comparable((string) ($identity['source_excerpt'] ?? ''));

        // The page must prove the WHOLE selected model: a verbatim excerpt that
        // contains it. A page naming more ("Brand Family MODEL-123 Silver")
        // proves "MODEL-123"; a page naming only the family does not prove a
        // longer model. Retained Web Search evidence admits a candidate; it does
        // not create a browser observation, verified fact or photo verdict.
        return is_array(self::identitySource($data, $identity)) && $excerpt !== '' && ! $this->ambiguous($excerpt)
            && self::containsTokens($excerpt, $needle) && ($observed === $needle || self::containsTokens($observed, $needle));
    }

    /**
     * A product its maker sells only through a configurator has no code and no
     * model suffix for the whole machine (live #317: Framework Laptop 13 - the page
     * names the line, the buyer picks processor, memory and storage; the research
     * named the line three times, was asked for a full model three times, and the
     * request died). One chosen configuration is the honest single product: the
     * page proves the LINE, the model adds the options that pin the choice, and
     * the specifications hold at least two of those options as installed values.
     */
    private function hasObservedConfiguredProduct(array $data): bool
    {
        $model = trim((string) ($data['model'] ?? ''));
        $identity = $data['selected_identity'] ?? null;
        if ($model === '' || $this->ambiguous($model) || ! is_array($identity)
            || ($identity['basis'] ?? null) !== 'configured_product' || ($identity['model_scope'] ?? null) !== 'single_product'
            || trim((string) ($identity['reason'] ?? '')) === '') {
            return false;
        }
        $line = self::comparable((string) ($identity['observed_model'] ?? ''));
        $excerpt = self::comparable((string) ($identity['source_excerpt'] ?? ''));
        $specifications = collect($data['specifications'] ?? [])->filter(fn (mixed $item): bool => is_array($item))->keyBy('key');
        $options = collect(self::CONFIGURATION_KEYS)
            ->map(fn (string $key): string => trim((string) data_get($specifications->get($key), 'value', '')))
            ->filter(fn (string $value): bool => $value !== '' && ! $this->ambiguous($value));

        return is_array(self::identitySource($data, $identity)) && $line !== '' && $excerpt !== '' && ! $this->ambiguous($excerpt)
            && self::containsTokens($excerpt, $line)
            && self::extendsLine(self::comparable($model), $line)
            && $options->count() >= 2;
    }

    /**
     * A part sold in several sizes on one page, without a code of its own: the page names the
     * line once and the sizes beside it («CH SN530 / 560 SSD 1TB 512GB»). Live #872 found two such
     * pages and refused its own honest answer twice, because the model and its size do not stand
     * side by side there - no card. The line and the size a person asked for are one product: the
     * choice among the sizes is theirs, the page offers it, the card holds it as a fact. A whole
     * machine of one size still comes with other processors and memory (see above).
     *
     * @param  Collection<string, array<string, mixed>>  $specifications
     */
    private function hasObservedLineInTheAskedSize(array $data, Collection $specifications, string $request): bool
    {
        $model = self::comparable((string) ($data['model'] ?? ''));
        $identity = $data['selected_identity'] ?? null;
        $sizes = self::sizes($model);
        if (($data['product_type'] ?? null) !== 'component' || count($sizes) !== 1 || $this->ambiguous($model) || ! is_array($identity)
            || ($identity['model_scope'] ?? null) !== 'single_product' || trim((string) ($identity['reason'] ?? '')) === '') {
            return false;
        }
        $line = Str::squish((string) preg_replace(self::SIZE, ' ', $model));
        $excerpt = self::comparable((string) ($identity['source_excerpt'] ?? ''));

        // A line is told from a maker's name by its number: «SN530», «970 EVO».
        return preg_match('/\d/', $line) === 1
            && is_array(self::identitySource($data, $identity))
            && self::containsTokens($excerpt, $line) && self::containsTokens(self::comparable((string) ($identity['observed_model'] ?? '')), $line)
            && in_array($sizes[0], self::sizes($excerpt), true) && in_array($sizes[0], self::sizes($request), true)
            && $specifications->contains(fn (array $row): bool => self::sizes((string) data_get($row, 'value', '')) === $sizes);
    }

    /** @return list<string> the capacities a text names, written one way: «512 ГБ» and «512GB» are «512gb» */
    private static function sizes(string $text): array
    {
        preg_match_all(self::SIZE, $text, $found, PREG_SET_ORDER);

        return array_values(array_unique(array_map(fn (array $size): string => str_replace(',', '.', $size[1])
            .(in_array(mb_strtolower($size[2]), ['tb', 'тб'], true) ? 'tb' : 'gb'), $found)));
    }

    /** The source the identity cites, when it may identify the selected product. */
    private static function identitySource(array $data, array $identity): ?array
    {
        $url = trim((string) ($identity['source_url'] ?? ''));

        return collect($data['sources'] ?? [])->first(
            fn (mixed $source): bool => is_array($source)
                && self::samePage((string) ($source['url'] ?? ''), $url)
                && ResearchSourceRoles::mayIdentifySelectedProduct($source),
        );
    }

    private static function comparable(string $value): string
    {
        return Str::lower(Str::squish($value));
    }

    /**
     * Shops spell one model with different punctuation and spacing ("XPS 13-9340",
     * "XPS13 9340", live #237: "Dell XPS 13- 9340"): the model is its run of
     * letter and digit tokens, compared whole-token and in order.
     */
    public static function containsTokens(string $haystack, string $needle): bool
    {
        $needleTokens = self::tokens($needle);
        $haystackTokens = self::tokens($haystack);
        $length = count($needleTokens);
        for ($start = 0; $length > 0 && $start + $length <= count($haystackTokens); $start++) {
            if (array_slice($haystackTokens, $start, $length) === $needleTokens) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> */
    private static function tokens(string $value): array
    {
        return preg_split('/[^\p{L}\p{N}]+|(?<=\p{L})(?=\p{N})|(?<=\p{N})(?=\p{L})/u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * The model of a configured product starts with the observed line and goes on
     * to name the chosen options. Live #369: the line read "Framework Laptop 13 DIY
     * Edition (AMD Ryzen™ 7040 Series)" and the model named the concrete "Ryzen 7
     * 7840U" where the line said "7040 Series"; demanding the line's every token in
     * the model refused that honest answer three times and left no card. The line's
     * last three tokens are where its platform options sit; everything before them
     * is the family the page proves (at least three tokens: maker, series, size),
     * and the options the model adds are proven by the specifications.
     */
    private static function extendsLine(string $model, string $line): bool
    {
        $modelTokens = self::tokens($model);
        $lineTokens = self::tokens($line);
        $required = max(min(3, count($lineTokens)), count($lineTokens) - 3);
        // The line as the page shows it may start with the offer's own words (live #370:
        // "Refurbished Framework Laptop 13 DIY Edition …"), which the model rightly leaves
        // out: the model may begin with the line from any of its tokens on.
        $shared = 0;
        foreach (array_keys($lineTokens) as $offset) {
            $run = 0;
            while ($run < count($modelTokens) && $offset + $run < count($lineTokens) && $modelTokens[$run] === $lineTokens[$offset + $run]) {
                $run++;
            }
            $shared = max($shared, $run);
        }

        return $lineTokens !== [] && $shared >= $required && count($modelTokens) > $shared;
    }

    /** Same product page despite scheme, host case, www., fragment or trailing slash. */
    private static function samePage(string $left, string $right): bool
    {
        $key = static function (string $url): string {
            $parts = parse_url(trim($url));
            $host = preg_replace('/^www\./', '', strtolower((string) ($parts['host'] ?? '')));

            return $host.rtrim((string) ($parts['path'] ?? ''), '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
        };

        return trim($left) !== '' && trim($right) !== '' && $key($left) === $key($right);
    }
}
