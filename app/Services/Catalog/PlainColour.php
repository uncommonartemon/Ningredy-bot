<?php

namespace App\Services\Catalog;

use App\Models\ProductVariant;

/**
 * The colour a buyer looks for (decision of 2026-12-22). A configuration keeps its colour in the maker's words - «Luna
 * Grey», «Cosmos Gray», «Matte black with red Viper logo and silver nameplate» - and the storefront's filter listed every
 * one of them, a row per product. There a colour is a plain one, read from the words that name it. Two colours of one
 * thing are two rows («White and black»); what stands after «with» is a detail of it. A colour none of whose words is
 * known stays a row of its own, as written.
 *
 * Reading only: the stored colour, the card and the product's page keep the maker's words.
 */
final class PlainColour
{
    /**
     * name in the filter's address => [its dot on the page, its name in the storefront's languages, the words that name it
     * in the languages a colour is typed in, the things makers name it after]. A thing counts only where no word names a
     * colour: «Midnight» is black, «Midnight Blue» is blue. In the order of the filter.
     */
    private const array COLOURS = [
        'Black' => ['#17181c', ['cs' => 'Černá', 'uk' => 'Чорний', 'ru' => 'Чёрный'], 'black|blk|ч[её]рн\p{L}*|чорн\p{L}*|čern\p{L}*',
            'obsidian|onyx|midnight|carbon|ebony|jet|coal'],
        'Gray' => ['#7d828c', ['cs' => 'Šedá', 'uk' => 'Сірий', 'ru' => 'Серый'], 'gr[ae]y|сер(?:ый|ая|ое|ые|ого|о)|сір\p{L}*|šed\p{L}*',
            'graphite|gunmetal|titanium|magnetite|charcoal|anthracite|slate|ash'],
        'Silver' => ['#cfd4dc', ['cs' => 'Stříbrná', 'uk' => 'Сріблястий', 'ru' => 'Серебристый'], 'silver|серебр\p{L}*|сріб\p{L}*|stříbr\p{L}*',
            'alumini?um|platinum|steel|chrome|nickel'],
        'White' => ['#ffffff', ['cs' => 'Bílá', 'uk' => 'Білий', 'ru' => 'Белый'], 'white|бел(?:ый|ая|ое|ые|ого|о)|біл\p{L}*|bíl\p{L}*',
            'ivory|pearl|snow|chalk|porcelain|starlight'],
        'Beige' => ['#dcc9a6', ['cs' => 'Béžová', 'uk' => 'Бежевий', 'ru' => 'Бежевый'], 'beige|cream|бежев\p{L}*|béžov\p{L}*',
            'sand|almond|vanilla|latte|linen'],
        'Gold' => ['#d4ac4c', ['cs' => 'Zlatá', 'uk' => 'Золотий', 'ru' => 'Золотой'], 'gold(?:en)?|золот\p{L}*|zlat\p{L}*',
            'champagne'],
        'Brown' => ['#7a5236', ['cs' => 'Hnědá', 'uk' => 'Коричневий', 'ru' => 'Коричневый'], 'brown|коричнев\p{L}*|hněd\p{L}*',
            'bronze|copper|chocolate|walnut|coffee|mocha|espresso'],
        'Red' => ['#d43b3b', ['cs' => 'Červená', 'uk' => 'Червоний', 'ru' => 'Красный'], 'red|красн\p{L}*|червон\p{L}*|červen\p{L}*',
            'burgundy|crimson|ruby|scarlet|cherry|bordeaux'],
        'Orange' => ['#ee8432', ['cs' => 'Oranžová', 'uk' => 'Помаранчевий', 'ru' => 'Оранжевый'], 'orange|оранжев\p{L}*|помаранчев\p{L}*|oranžov\p{L}*',
            'tangerine|apricot'],
        'Yellow' => ['#f0cf3d', ['cs' => 'Žlutá', 'uk' => 'Жовтий', 'ru' => 'Жёлтый'], 'yellow|ж[её]лт\p{L}*|жовт\p{L}*|žlut\p{L}*',
            'lemon'],
        'Green' => ['#4f9d5d', ['cs' => 'Zelená', 'uk' => 'Зелений', 'ru' => 'Зелёный'], 'green|зел[её]н\p{L}*|zelen\p{L}*',
            'olive|mint|sage|lime|emerald|forest'],
        'Blue' => ['#3f77d6', ['cs' => 'Modrá', 'uk' => 'Синій', 'ru' => 'Синий'], 'blue|navy|син\p{L}*|голуб\p{L}*|блакит\p{L}*|modr\p{L}*',
            'azure|cobalt|sapphire|indigo|cyan|turquoise|teal|ocean'],
        'Purple' => ['#8d63c9', ['cs' => 'Fialová', 'uk' => 'Фіолетовий', 'ru' => 'Фиолетовый'], 'purple|violet|фиолетов\p{L}*|фіолетов\p{L}*|fialov\p{L}*',
            'lavender|lilac|mauve|plum|orchid|amethyst'],
        'Pink' => ['#ea8fb4', ['cs' => 'Růžová', 'uk' => 'Рожевий', 'ru' => 'Розовый'], 'pink|rose[ -]gold|розов\p{L}*|рожев\p{L}*|růžov\p{L}*',
            'rose|peony|coral'],
    ];

    /** What stands after it is a detail of the thing: a logo, an accent, lighting. */
    private const string DETAIL = '/\s(?:with|w\/|s|se|с|со|з|із|зі)\s/iu';

    /**
     * The rows of the filter a written colour stands under: the plain colours it names, or itself.
     *
     * @return non-empty-list<string>
     */
    public static function rows(string $written): array
    {
        $written = trim($written);
        $thing = (string) (preg_split(self::DETAIL, $written, 2)[0] ?? $written);
        foreach (array_unique([$thing, $written]) as $text) {
            // The words that name a colour first, then the things makers name one after.
            foreach ([2, 3] as $by) {
                $named = array_keys(array_filter(self::COLOURS,
                    fn (array $colour): bool => preg_match('/(?<!\p{L})(?:'.$colour[$by].')(?!\p{L})/iu', $text) === 1));
                if ($named !== []) {
                    return $named;
                }
            }
        }

        return [$written];
    }

    /** Whether the text is nothing but the word of one plain colour: «gray» and «серый» are, «Luna Grey» and «rose gold» are not. */
    public static function isPlain(string $text): bool
    {
        $rows = self::rows($text);

        return count($rows) === 1 && preg_match('/^(?:'.(self::COLOURS[$rows[0]][2] ?? '(?!)').')$/iu', trim($text)) === 1;
    }

    /** @return list<string> the plain colours in the order of the filter */
    public static function order(): array
    {
        return array_keys(self::COLOURS);
    }

    /**
     * A plain colour as an option of the filter, named in the storefront's languages, with its dot. Null for a colour that
     * stands there as written.
     *
     * @return array{label: string, value: string, translations: array<string, string>, dot: string}|null
     */
    public static function option(string $row): ?array
    {
        [$dot, $names] = self::COLOURS[$row] ?? [null, []];

        return $dot === null ? null : ['label' => $row, 'value' => $row, 'translations' => $names, 'dot' => $dot];
    }

    /**
     * Every colour the shop has, as written, with the rows it stands under.
     *
     * @return array<string, non-empty-list<string>>
     */
    public static function written(): array
    {
        $rows = [];
        foreach (ProductVariant::query()->whereNotNull('color')->where('color', '!=', '')->distinct()->orderBy('color')->pluck('color') as $written) {
            $rows[(string) $written] = self::rows((string) $written);
        }

        return $rows;
    }

    /**
     * The written colours standing under any of the rows: what a query of configurations asks for.
     *
     * @param  list<string>  $rows
     * @return list<string>
     */
    public static function under(array $rows): array
    {
        return array_map(strval(...), array_keys(array_filter(self::written(), fn (array $standing): bool => array_intersect($standing, $rows) !== [])));
    }
}
