<?php

namespace App\Services\Products;

use Illuminate\Support\Str;

/**
 * A product's description is read by a buyer (decision of 2026-12-17): it says what the product
 * is and does. Where a fact came from, what a source shows or fails to show, what the operator
 * asked and the condition of the item on sale belong to the research notes. The search's text is
 * cleaned sentence by sentence and its translations lose the same sentences; a text a person
 * wrote or edited is only tidied, never cut.
 */
class ProductPublicDescription
{
    /** The rule every agent that writes a product's description reads, in these words. */
    public const RULE = 'The description is read by a buyer: it says what the product is and does. It never says where a fact came from, '
        .'what a source, page, listing, label, datasheet or this card shows or fails to show, or what the operator asked; that '
        .'belongs to the research notes. It never names the condition of the item on sale (new, used, sealed, refurbished, open box): '
        .'one text serves every offer of the product, and the condition is a field of the offer, shown beside its price. '
        .'What is not known is left out, not announced.';

    /**
     * Phrases in which the writer speaks of its sources, of the search or of the condition of the
     * item on sale. Words that products use stay out: "The card measures", "a label printer",
     * "a new generation", "used for everyday computing", "sourced from the battery".
     */
    private const SEARCH_TALK = [
        // Sources and what they show.
        '\blistings?\b',
        '\b(?:data[\s-]?sheets?|spec(?:ification)?\s+sheets?|product\s+briefs?|brochures?)\b',
        '\b(?:un)?documented\b',
        '\bthis\s+(?:description|text|summary|entry)(?![\w-])',
        '\b(?:this|the)\s+card\s+(?:also\s+)?(?:describes|covers|lists|records|reports|states|notes|mentions|claims|keeps|retains|carries|says)\b',
        '\bthis\s+(?:web\s?)?page\b',
        '\b(?:product|source|official|selected|separate|support|spec|specifications?|(?:manufacturer|retailer|seller|vendor|shop|store)(?:[\'’]s)?)\s+(?:product\s+)?(?:web\s?)?pages?\b',
        '\bsources?\s+(?:show|indicate|list|say|state|give|confirm|report|describe|identify|disagree|differ|conflict|mention|specify|agree)s?\b',
        '\b(?:official|reviewed|observed|selected|cited|consulted|research|(?:manufacturer|retailer|seller)(?:[\'’]s)?)\s+sources?\b',
        '\baccording\s+to\s+(?:the|its|this|these|available|official)\s+(?:[\w\'’-]+\s+){0,2}(?:manufacturer|maker|vendor|seller|retailer|listing|page|datasheet|data\s?sheet|documentation|source|label|specifications?|spec\s+sheet|website|site)s?\b',
        '\b(?:the|its|this|a|each)\s+(?:[\w\'’-]+\s+){0,2}label\s+(?:also\s+)?(?:identifies|shows|lists|reads|states|carries|confirms|gives|specifies|names|says|indicates|matches)\b',
        '\b(?:from|matches|match|per)\s+(?:the|its|this)\s+(?:[\w\'’-]+\s+){0,2}label\b(?!\s*(?:printers?|makers?|tapes?|papers?|rolls?|writers?|printing|designs?|editor|software|templates?)\b)',
        // "on the module's label", "on the factory label", "on its label" - not "prints logos on the label".
        '\bon\s+(?:its|(?:the|this)\s+(?:[\w-]+[\'’]s|factory|product|module|drive|unit|device|original|manufacturer|identification|rating|serial))\s+label\b',
        '\blabel\s+(?:reading|photos?|photographs?|images?|evidence)\b',
        '\bobserved\b',
        '\b(?:the|this)\s+(?:attached|supplied|uploaded|provided)\s+(?:product\s+)?(?:images?|photos?|pictures?|information|details)\b',
        '\bproduct\s+references\b',
        '\breview(?:er)?s?\s+(?:reports?|measures?|measured|finds?|found|says?|notes?|states?|shows?)\b',
        '\bconflicting\b',
        '\bevidence\b',
        '\b(?:the|this|that|a|one|another|each|other)\s+(?:selected\s+|same\s+|original\s+)?(?:seller|retailer|vendor|merchant|reseller)s?(?![\w-])',
        '\b(?:this|that|each|another|selected)\s+offer\b',
        '\b(?:this|the)\s+selected\s+(?:[\w\/-]+\s+){0,2}(?:sku|model|product|configuration|item|offer|page|source|listing|variant|version|part)s?\b',
        '\b(?:product|professional|photo|image|official|manufacturer(?:[\'’]s)?)\s+gallery\b',
        // What the operator asked, and the search itself.
        '\boperator(?:[\'’]s)?[\s-](?:supplied|provided|named|stated|given|requested|typed|entered|written)\b',
        '\b(?:supplied|provided|named|stated|given|requested|typed|entered|written)\s+by\s+the\s+operator\b',
        '\bthe\s+operator[\'’]s\s+(?:request|code|note|label|identifier|part\s+number|text|words?|requirements?|suffix)\b',
        '\brequested\s+(?:product|model|part|code|configuration|colou?r|item|sku|variant)\b',
        '\buser\s+request\b',
        '\bclosest\s+(?:current\s+)?(?:match|product)\b',
        '\bfamily[\s-](?:level\s+)?match\b',
        '\bexact\s+sku\b',
        '\bsearch\s+(?:results?|found|returned)\b',
        '\bproduct\s+found\b',
        '\b(?:the|this|our|my)\s+search\b(?!\s+(?:bar|box|button|key|engine|function|feature|tool|field)\b)',
        '\b(?:pages?|sources?|offers?|listings?|sites?|shops?|retailers?)\s+(?:reviewed|consulted|checked|examined|visited|found)\b',
        '\bconfidence\s+score\b',
        '\bmismatch',
        '\buncertaint',
        // What is not known, announced instead of left out.
        '\bnot\s+(?:(?:been|be|is|are|was|were)\s+)?(?:confirmed|stated|specified|disclosed|listed|verified|mentioned|published|given)\b',
        '\b(?:could|can|does|do|did)\s+not\s+(?:confirm|verify|state|specify|list|mention|disclose|claim|identify)\b',
        '\b(?:unconfirmed|unverified|unspecified|undisclosed)\b',
        '\b(?:is|are|remains?)\s+unknown\b',
        '\b(?:stated|specified|listed|described|given|shown|mentioned|retained|identified)\s+here\b',
        '\bprice\s+(?:is\s+)?(?:not\s+)?(?:available|provided)\b',
        // The writer speaking of itself.
        '\bas\s+an?\s+(?:ai|language\s+model)\b',
        '\b(?:generated|written|created|compiled)\s+(?:by|with|using)\s+(?:an?\s+)?(?:ai|neural\s+network|language\s+model)\b',
        '\bai[\s-](?:generated|written)\b',
        // The condition of the item on sale: a field of the offer, shown beside its price.
        '\b(?:refurbished|reconditioned|recertified|pre[\s-]?owned|second[\s-]?hand|open[\s-]?box|ex[\s-]?demo|like[\s-]new)\b',
        // "a used drive", not "a commonly used card reader".
        '(?<!\bcommonly\s)(?<!\bwidely\s)(?<!\bfrequently\s)(?<!\boften\s)(?<!\bmost\s)\bused\s+(?:condition|item|unit|module|drive|product|laptop|notebook|processor|cpu|card|kit|device|copy|piece|part|stick|disk|ssd|hdd)s?\b',
        '\b(?:this|the|a|an)\s+used\b(?![\s-]+(?:for|to|in|with|by|as|on|when|across|throughout|primarily|mainly|widely|mostly|often|commonly|daily|everywhere|alongside|together|space|capacity|memory|storage|ram|slots?|bandwidth|lanes?)\b)',
        '\b(?:sold|listed|offered|described|identified|marked|labell?ed|graded|supplied|shipped|presented)\s+as\s+(?:brand[\s-])?(?:new|used|unused|sealed)\b',
        '\bas\s+(?:brand[\s-])?(?:new|used|unused)\s*(?:[.,;:!?)]|$)',
        // "This new Samsung …", "is a new 32 GB module", "the new, no-charger offer", "a new bulk/OEM item" -
        // not "a new generation of cooling", "this new design" or "a new 13th-generation processor".
        '\bthis\s+(?:brand[\s-])?new\b(?![\s-]+(?:generation|gen|design|model|series|version|standard|architecture|chipset|platform|era|approach|level|features?|technology|look|line(?:up)?|edition|release|revision|format|interface|cooler|cooling)\b)',
        '\b(?:is|are)\s+(?:a\s+|an\s+)?(?:brand[\s-])?new\s+(?:\d+(?:[.,]\d+)?\s*[GTM]B\b|(?:module|drive|item|stick|kit|piece)s?\b)',
        '^[^\p{L}\p{N}]*used\s+(?-i:(?=\p{Lu}|\d))',
        '\b(?:the|this|a|an)\s+(?:brand[\s-])?new,',
        '\b(?:brand[\s-])?new\s+(?:[\w\/-]+\s+){0,2}(?:item|piece)s?\b',
        '\bnew[,\s]+(?:and\s+)?(?:sealed|unused|unopened|boxed|in\s+(?:its\s+)?(?:original\s+)?(?:box|packaging))\b',
        '\b(?:factory|retail)[\s-]sealed\b',
        '\bsealed\s+(?:in\s+)?(?:box|package|packaging|retail|bag)\b',
        '\bunopened\b',
        '\bin\s+(?:(?:very|perfect|excellent|good|great|fair|working|mint|used|new|pristine|original|full|tested|clean|cosmetic|physical)[\s,]+(?:and\s+)?){1,3}condition\b',
        '\bcondition\s+(?:information|details|grade|report|notes?)\b',
        // Not "its condition": a drive's S.M.A.R.T. monitors its condition.
        '\b(?:used|new|listed|stated|cosmetic|physical|(?:the|this)\s+(?:item|unit)[\'’]s)\s+condition\b',
        // The same in the shop's other languages, for a text written in one of them by mistake.
        'по\s+запрос|ближайш|найден|совпаден|не\s+подтвержд|несоответств|за\s+запит|знайден|невідповід|cena\s+není\s+uvedena|nalezen',
        '(?:по\s+данным|согласно|судя\s+по)\s+(?:\p{L}+\s+){0,2}(?:источник|продав|магазин|страниц|объявлен|документац)',
        'источник\p{L}*\s+(?:указыва|показыва|сообща|подтвержда|не\s+указ)',
        '(?:за\s+даними|згідно\s+з)\s+(?:\p{L}+\s+){0,2}(?:джерел|продав|магазин|сторінк|оголошен|документац)',
        'джерел\p{L}*\s+(?:вказу|показу|повідомл|підтвердж)',
        '(?:podle|dle)\s+(?:\p{L}+\s+){0,2}(?:zdroj|prodejc|inzer|nabídk|stránk|dokumentac|štítk)',
        'zdroj\p{L}*\s+(?:uvád|ukazuj|potvrzuj|neuvád|udáv)',
    ];

    /** Words that end with a point without ending the sentence: "e.g. Intel", "approx. 5 kg". */
    private const ABBREVIATIONS = ['e.g', 'i.e', 'approx', 'ca', 'cca', 'vs', 'incl', 'excl',
        'např', 'tzv', 'tj', 'resp', 'popř', 'mj', 'напр', 'див', 'прибл', 'т.зв', 'т.ч'];

    /** Words that end with a point without ending the sentence when a number follows: "No. 1", "Rev. 2.0", "max. 5 GHz". */
    private const BEFORE_NUMBERS = ['no', 'nr', 'max', 'min', 'fig', 'ver', 'rev', 'gen', 'č', 'макс', 'мін'];

    /**
     * The description as a buyer reads it, the research notes with what was taken out of it and the
     * translations saying the same. A sentence that speaks of the search, its sources or the item's
     * condition goes to the notes; the rest stays as written, in its order. A translation with as many
     * sentences loses the same ones; any other loses its description, which the translator makes again
     * from the clean text. A second pass changes nothing.
     *
     * @param  array<string, mixed>  $data  title, model, color, specifications, description, research_notes, translations
     * @param  bool  $byPerson  a text a person wrote or edited: tidied, never cut
     * @return array{description: string, research_notes: ?string, translations: mixed}
     */
    public function normalize(array $data, bool $byPerson = false): array
    {
        $description = $this->clean($data['description'] ?? null);
        $researchNotes = $this->clean($data['research_notes'] ?? null);
        $translations = $data['translations'] ?? null;

        if ($description === '') {
            $description = $this->buildTechnicalDescription($data);
            // The search's translations go with the text they translated; a person's stay as written.
            $translations = $byPerson ? $translations : self::withoutDescriptions($translations);
        } elseif (! $byPerson) {
            $own = $this->ownWords($data);
            $sentences = self::sentences($description);
            $removed = array_filter($sentences, fn (string $sentence): bool => $this->speaksOfTheSearch($sentence, $own));
            if ($removed !== []) {
                $researchNotes = $this->clean(implode("\n\n", array_filter([$researchNotes,
                    "Taken out of the public description:\n".implode("\n", array_map('trim', $removed))])));
                if ($this->worthReading(array_diff_key($sentences, $removed), $own)) {
                    $description = self::without($sentences, $removed);
                    $translations = self::followed($translations, count($sentences), $removed);
                } else {
                    $description = $this->buildTechnicalDescription($data);
                    $translations = self::withoutDescriptions($translations);
                }
            }
        }

        return [
            'description' => Str::limit($description, 5000, ''),
            'research_notes' => $researchNotes === '' ? null : Str::limit($researchNotes, 5000, ''),
            'translations' => $translations,
        ];
    }

    /**
     * The text cut into sentences, each with the space after it, so that joined they give the text
     * back. A sentence ends with a point, an exclamation or a question mark before a space and a
     * word that does not go on in lower case, and at a line break unless a single one only wraps
     * a line that goes on in lower case. Points inside numbers and codes ("PCIe 4.0 x4", "1.35 V",
     * "U.2") have no space after them; a point after a known abbreviation ("approx. 5 kg", "No. 1")
     * and a list number ("1. Fast") end nothing; an emoji or a mark left alone after a sentence
     * belongs to it.
     *
     * @return list<string>
     */
    public static function sentences(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        if (preg_match_all('/\s+/u', $text, $gaps, PREG_OFFSET_CAPTURE) === false) {
            // Not valid UTF-8: one piece, which the check reads as a whole; the card is never held up.
            return [$text];
        }
        $pieces = [];
        $start = 0;
        foreach ($gaps[0] as [$gap, $offset]) {
            $before = substr($text, $start, $offset - $start);
            $after = substr($text, $offset + strlen($gap));
            if (self::endsSentence($before, $gap, $after)) {
                $pieces[] = $before.$gap;
                $start = $offset + strlen($gap);
            }
        }
        $pieces[] = substr($text, $start);

        $sentences = [];
        foreach ($pieces as $piece) {
            if ($sentences !== [] && preg_match('/[\p{L}\p{N}]/u', $piece) !== 1) {
                $sentences[array_key_last($sentences)] .= $piece;
            } else {
                $sentences[] = $piece;
            }
        }

        return $sentences;
    }

    private static function endsSentence(string $before, string $gap, string $after): bool
    {
        if (preg_match('/\R/u', $gap) === 1) {
            return preg_match('/\R\s*\R/u', $gap) === 1 || preg_match('/^\p{Ll}/u', $after) !== 1;
        }
        if (preg_match('/[.!?…]["\'”’»)\]]*$/u', $before) !== 1 || preg_match('/^\p{Ll}/u', $after) === 1
            || preg_match('/^\(?(?:\d{1,3}|\p{L})[.)]$/u', $before) === 1) {
            return false;
        }
        if (preg_match('/(?:^|[\s(])([\p{L}.]+)\.$/u', $before, $word) === 1) {
            $word = mb_strtolower($word[1]);

            return ! in_array($word, self::ABBREVIATIONS, true)
                && ! (in_array($word, self::BEFORE_NUMBERS, true) && preg_match('/^\d/u', $after) === 1);
        }

        return true;
    }

    /**
     * The text without the given sentences. What stays keeps its words and order; a removed
     * sentence that ended a line or a paragraph leaves that break to the sentence before it.
     *
     * @param  list<string>  $sentences
     * @param  array<int, string>  $removed  by position
     */
    private static function without(array $sentences, array $removed): string
    {
        $kept = [];
        foreach ($sentences as $index => $sentence) {
            $body = rtrim($sentence);
            $gap = substr($sentence, strlen($body));
            if (array_key_exists($index, $removed)) {
                $last = array_key_last($kept);
                if ($last !== null && substr_count($gap, "\n") > substr_count($kept[$last][1], "\n")) {
                    $kept[$last][1] = $gap;
                }

                continue;
            }
            $kept[] = [$body, $gap];
        }

        return trim(implode('', array_map(fn (array $part): string => $part[0].$part[1], $kept)));
    }

    /**
     * Translations that say what the cleaned text says: the same sentences out of a translation
     * with as many sentences as the source, no description where the count differs.
     *
     * @param  array<int, string>  $removed
     */
    private static function followed(mixed $translations, int $count, array $removed): mixed
    {
        if (! is_array($translations)) {
            return $translations;
        }
        foreach ($translations as $locale => $entry) {
            if (! is_array($entry) || ! is_string($entry['description'] ?? null)) {
                continue;
            }
            $sentences = self::sentences($entry['description']);
            if (count($sentences) === $count) {
                $translations[$locale]['description'] = self::without($sentences, $removed);
            } else {
                unset($translations[$locale]['description']);
            }
        }

        return $translations;
    }

    /** Translations of a text that is gone: the translator makes them again from the new one. */
    private static function withoutDescriptions(mixed $translations): mixed
    {
        if (! is_array($translations)) {
            return $translations;
        }
        foreach ($translations as $locale => $entry) {
            if (is_array($entry) && array_key_exists('description', $entry)) {
                unset($translations[$locale]['description']);
            }
        }

        return $translations;
    }

    /**
     * Whether a sentence speaks of the search, its sources or the item's condition. The product's
     * own name, model and characteristics are never that, so they are taken out before the check:
     * "Ryzen AI 5 330" or "HX AI" is a product, and a laptop of that kind is described by its AI
     * features. The word AI counts only where the text calls itself AI-made.
     *
     * @param  list<string>  $own
     */
    private function speaksOfTheSearch(string $sentence, array $own): bool
    {
        return preg_match('/'.implode('|', self::SEARCH_TALK).'/iu', $this->withoutOwnWords($sentence, $own)) === 1;
    }

    /**
     * Something worth reading is left when a sentence still has at least four words of its own once
     * the product's name, model and characteristics are taken out of it. A bare repetition of the
     * name, a heading over removed lines or an emoji is not; then the list of specifications serves
     * the buyer better.
     *
     * @param  array<int, string>  $sentences
     * @param  list<string>  $own
     */
    private function worthReading(array $sentences, array $own): bool
    {
        foreach ($sentences as $sentence) {
            if (preg_match_all('/\p{L}{2,}/u', $this->withoutOwnWords($sentence, $own)) >= 4) {
                return true;
            }
        }

        return false;
    }

    /**
     * The product's own words, longest first, so a full name goes before a shorter value inside it.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function ownWords(array $data): array
    {
        $specifications = collect($data['specifications'] ?? [])->filter(fn (mixed $item): bool => is_array($item) && ! self::namesCondition($item));

        return collect([$data['title'] ?? null, $data['model'] ?? null, $data['color'] ?? null])
            ->merge($specifications->map(fn (array $item): mixed => $item['value'] ?? null))
            ->merge($specifications->map(fn (array $item): mixed => $item['name'] ?? null))
            ->map(fn (mixed $value): string => $this->clean($value))
            ->filter(fn (string $value): bool => mb_strlen($value) >= 2)
            ->unique()
            ->sortByDesc(fn (string $value): int => mb_strlen($value))
            ->values()
            ->all();
    }

    /**
     * A row that names the condition of the item on sale ("Condition: Used", from cards made before
     * condition became the offer's field). It is not the product's own words, which would hide
     * "this used module" from the check, and not a line of the list of specifications.
     *
     * @param  array<string, mixed>  $item
     */
    private static function namesCondition(array $item): bool
    {
        return ($item['key'] ?? null) === 'condition'
            || preg_match('/^\s*condition\s*$/iu', is_scalar($item['name'] ?? null) ? (string) $item['name'] : '') === 1
            || preg_match('/^\s*(?:brand[\s-])?(?:new|used|unused|sealed|refurbished|renewed|recertified|reconditioned|open[\s_-]?box|pre[\s-]?owned|second[\s-]?hand)\s*$/iu',
                is_scalar($item['value'] ?? null) ? (string) $item['value'] : '') === 1;
    }

    /** @param list<string> $own */
    private function withoutOwnWords(string $text, array $own): string
    {
        foreach ($own as $value) {
            $text = preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($value, '/').'(?![\p{L}\p{N}])/iu', ' ', $text) ?? $text;
        }

        return $text;
    }

    /** @param array<string, mixed> $data */
    private function buildTechnicalDescription(array $data): string
    {
        $title = $this->clean($data['title'] ?? null) ?: 'Product';
        $model = $this->clean($data['model'] ?? null);
        $color = $this->clean($data['color'] ?? null);
        $identity = [];

        if ($model !== '' && ! Str::contains(Str::lower($title), Str::lower($model))) {
            $identity[] = "Model: {$model}";
        }

        if ($color !== '') {
            $identity[] = "Color: {$color}";
        }

        $specifications = collect($data['specifications'] ?? [])
            ->filter(fn (mixed $item): bool => is_array($item) && ! self::namesCondition($item))
            ->map(function (array $item): ?string {
                $name = $this->clean($item['name'] ?? $item['key'] ?? null);
                $value = $this->clean($item['value'] ?? null);

                return $name !== '' && $value !== '' ? "{$name}: {$value}" : null;
            })
            ->filter()
            ->unique()
            ->take(10)
            ->values()
            ->all();
        $parts = [rtrim($title, '.').'.'];

        if ($identity !== []) {
            $parts[] = implode('. ', $identity).'.';
        }

        if ($specifications !== []) {
            $parts[] = 'Specifications: '.implode('; ', $specifications).'.';
        }

        return implode(' ', $parts);
    }

    private function clean(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        $text = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\[([^]]+)]\([^)]+\)/u', '$1', $text) ?? $text;
        $text = str_replace(['**', '__', '`', '###', '##'], '', $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\R{3,}/u', "\n\n", $text) ?? $text;

        return trim($text);
    }
}
