<?php

namespace App\Services\Catalog;

use App\Services\Products\CatalogLocales;

/**
 * A number is read as a number (decision of 2026-12-17). A characteristic of the type `number` keeps
 * its value as free text, and research wrote one number in a new way every time: «65 W» and «65 W
 * processor base power», «3.4 GHz» and «3.40 GHz», «1,200 TBW» read as 1.2. A filter row is a value's
 * `normalized_value`, so every spelling was a row of its own. A value that begins with one number is
 * that number, with its unit and an optional note: its cell is the number and the unit, its
 * `numeric_value` the number in the characteristic's own unit, and the card keeps the words as
 * written. No model is asked: a rule of reading, the same for every characteristic and language.
 *
 * The one place that knows numbers and units. The display rule for numbers inside a text
 * (`LocalNumbers`) takes its units from this table too.
 */
final class Measure
{
    /**
     * The units the cards are written in: unit => [quantity, its size in the quantity's base unit, how English writes it,
     * the other notations in Latin and Cyrillic, as words and as signs]. A notation that begins with «=» is read in
     * that very case only, where case carries meaning: «Gb/s» and «Gbps» are bits, «GB/s» bytes, «m» a metre, «M» none.
     */
    private const array UNITS = [
        // Capacity, by 1024 as memory and drives are counted. TBW is written terabytes: the size of a terabyte.
        'b' => ['data', 1, '=B', ['byte', 'bytes', 'байт', 'байта', 'байтов', 'байтів']],
        'kb' => ['data', 1024, 'KB', ['kB', 'KiB', 'kilobyte', 'kilobytes', 'кб', 'кбайт', 'килобайт', 'кілобайт']],
        'mb' => ['data', 1048576, 'MB', ['MiB', 'megabyte', 'megabytes', 'мб', 'мбайт', 'мегабайт', 'мегабайта', 'мегабайтов', 'мегабайтів']],
        'gb' => ['data', 1073741824, 'GB', ['GiB', 'gigabyte', 'gigabytes', 'гб', 'гбайт', 'гигабайт', 'гигабайта', 'гигабайтов', 'гігабайт', 'гігабайта', 'гігабайтів']],
        'tb' => ['data', 1099511627776, 'TB', ['TiB', 'terabyte', 'terabytes', 'тб', 'тбайт', 'терабайт', 'терабайта', 'терабайтов', 'терабайтів']],
        'tbw' => ['data', 1099511627776, 'TBW', []],
        'pb' => ['data', 1125899906842624, 'PB', ['PiB', 'petabyte', 'petabytes', 'пб', 'петабайт']],
        // A width in bits (a memory bus) is no capacity.
        'bit' => ['bits', 1, 'bit', ['bits', 'бит', 'біт']],
        'b/s' => ['byte_rate', 1, '=B/s', ['=Bps', 'байт/с']],
        'kb/s' => ['byte_rate', 1000, 'KB/s', ['=kB/s', '=KBps', 'кб/с', 'кбайт/с']],
        'mb/s' => ['byte_rate', 1000000, 'MB/s', ['=MBps', 'мб/с', 'мбайт/с']],
        'gb/s' => ['byte_rate', 1000000000, 'GB/s', ['=GBps', 'гб/с', 'гбайт/с']],
        'tb/s' => ['byte_rate', 1000000000000, 'TB/s', ['=TBps', 'тб/с', 'тбайт/с']],
        // A lower-case «kb/s», as «mb/s» and «gb/s», is read as bytes: it is how the cell of a byte rate is written.
        'kbit/s' => ['bit_rate', 1000, '=Kb/s', ['=Kbps', 'kbps', 'kbit/s', 'кбит/с', 'кбіт/с']],
        'mbit/s' => ['bit_rate', 1000000, '=Mb/s', ['=Mbps', 'mbps', 'mbit/s', 'мбит/с', 'мбіт/с']],
        'gbit/s' => ['bit_rate', 1000000000, '=Gb/s', ['=Gbps', 'gbps', 'gbit/s', 'гбит/с', 'гбіт/с']],
        'tbit/s' => ['bit_rate', 1000000000000, '=Tb/s', ['=Tbps', 'tbps', 'tbit/s']],
        // Transfers are no hertz: «6000 MT/s» is not a frequency. What is said of them in megahertz is SAID_FOR.
        'mt/s' => ['transfers', 1000000, 'MT/s', ['мт/с']],
        'gt/s' => ['transfers', 1000000000, 'GT/s', []],
        'hz' => ['frequency', 1, 'Hz', ['hertz', 'гц']],
        'khz' => ['frequency', 1000, 'kHz', ['кгц']],
        'mhz' => ['frequency', 1000000, 'MHz', ['мгц']],
        'ghz' => ['frequency', 1000000000, 'GHz', ['ггц']],
        'nm' => ['length', 0.000000001, 'nm', ['нм']],
        'µm' => ['length', 0.000001, 'µm', ['μm', 'мкм']],
        'mm' => ['length', 0.001, 'mm', ['мм', 'millimeter', 'millimeters', 'millimetre', 'millimetres']],
        'cm' => ['length', 0.01, 'cm', ['см', 'centimeter', 'centimeters', 'centimetre', 'centimetres']],
        'm' => ['length', 1, '=m', ['=м', 'meter', 'meters', 'metre', 'metres']],
        'in' => ['length', 0.0254, 'in', ['inch', 'inches', '″', '"', '”', "''", 'дюйм', 'дюйма', 'дюймов', 'дюймів', 'дюйми', 'palec', 'palce', 'palců']],
        'ft' => ['length', 0.3048, 'ft', ['foot', 'feet', 'фут', 'футов']],
        'mg' => ['mass', 0.001, 'mg', ['мг']],
        'g' => ['mass', 1, '=g', ['=г', 'gram', 'grams', 'грамм', 'грам', 'граммов', 'грамів']],
        'kg' => ['mass', 1000, 'kg', ['кг', 'kilogram', 'kilograms']],
        'lb' => ['mass', 453.59237, 'lb', ['lbs', 'pound', 'pounds']],
        'oz' => ['mass', 28.349523125, 'oz', ['ounce', 'ounces']],
        // A lower-case «mw» is a milliwatt too: no unit of the table is a megawatt.
        'mw' => ['power', 0.001, '=mW', ['=mw', 'мвт']],
        'w' => ['power', 1, 'W', ['watt', 'watts', 'вт', 'ватт', 'ват']],
        'kw' => ['power', 1000, 'kW', ['квт']],
        'mv' => ['voltage', 0.001, '=mV', ['=mv', 'мв']],
        'v' => ['voltage', 1, 'V', ['volt', 'volts', 'вольт', '=В']],
        'ma' => ['current', 0.001, '=mA', ['=ma', 'ма']],
        'a' => ['current', 1, '=A', ['amp', 'amps', 'ampere', 'amperes', '=А']],
        'mah' => ['charge', 0.001, 'mAh', ['мач', 'ма·ч']],
        'ah' => ['charge', 1, 'Ah', ['ач', 'а·ч']],
        'wh' => ['energy', 1, 'Wh', ['втч', 'вт·ч']],
        'kwh' => ['energy', 1000, 'kWh', ['квтч', 'квт·ч']],
        'ns' => ['time', 0.000000001, 'ns', ['нс']],
        'µs' => ['time', 0.000001, 'µs', ['μs', 'мкс']],
        'ms' => ['time', 0.001, 'ms', ['мс']],
        's' => ['time', 1, '=s', ['sec', 'secs', 'second', 'seconds', 'сек', '=с', 'секунд']],
        'min' => ['time', 60, 'min', ['mins', 'minute', 'minutes', 'мин', 'минут', 'хв', 'хвилин']],
        'h' => ['time', 3600, '=h', ['hr', 'hrs', 'hour', 'hours', 'ч', 'час', 'часа', 'часов', 'годин', 'hod', 'hodin']],
        'rpm' => ['rotation', 1, 'rpm', ['=RPM', 'об/мин', 'об/хв', 'ot/min']],
        '%' => ['share', 1, '%', []],
        '‰' => ['share', 0.1, '‰', []],
        '°c' => ['celsius', 1, '°C', ['℃']],
        '°f' => ['fahrenheit', 1, '°F', ['℉']],
        '°' => ['angle', 1, '°', []],
        'nits' => ['luminance', 1, 'nits', ['nit', 'cd/m²', 'cd/m2', 'кд/м²', 'кд/м2', 'нит', 'ніт']],
        'db' => ['loudness', 1, 'dB', ['дб']],
        'dba' => ['loudness_a', 1, 'dBA', ['dB(A)', 'дба']],
        'ppi' => ['pixel_density', 1, 'PPI', ['=ppi']],
        'dpi' => ['dot_density', 1, 'DPI', ['=dpi']],
        'mp' => ['pixels', 1000000, 'MP', ['Mpx', 'MPix', 'megapixel', 'megapixels', 'мп', 'мпикс']],
        'fps' => ['frame_rate', 1, 'fps', ['=FPS', 'кадр/с']],
        'ml' => ['volume', 0.001, 'ml', ['мл']],
        'l' => ['volume', 1, '=l', ['=L', 'liter', 'liters', 'litre', 'litres', '=л']],
        'mm²' => ['area', 0.000001, 'mm²', ['mm2']],
        'cm²' => ['area', 0.0001, 'cm²', ['cm2']],
        'm²' => ['area', 1, 'm²', ['m2']],
        'tflops' => ['flops', 1000000000000, 'TFLOPS', []],
        'tops' => ['ops', 1000000000000, 'TOPS', []],
        'dwpd' => ['endurance', 1, 'DWPD', []],
        'cfm' => ['airflow', 1, 'CFM', []],
        'pcs' => ['pieces', 1, 'pcs', ['pc', 'шт', 'ks']],
        // Words that make a number a quantity in a running text, never a unit of a value.
        'million' => ['count', 1000000, 'million', ['millions']],
        'billion' => ['count', 1000000000, 'billion', ['billions']],
    ];

    /** The unit of a thing counted by the piece. */
    private const string PIECES = 'pcs';

    /** Words that only multiply the number before them: a value «1.5 million hours» is no number of hours. */
    private const array MULTIPLIERS = ['million', 'billion'];

    /** A capacity is raised to the next of these when it is a whole number of it, up to TB. */
    private const array LADDER = ['b', 'kb', 'mb', 'gb', 'tb'];

    /** How a language writes a unit where it differs from English. Units stay in Latin letters, as the cards have them. */
    private const array SHOWN = ['in' => ['cs' => '″', 'uk' => '″', 'ru' => '″']];

    /** Signs written right after the number. */
    private const array GLUED = ['″', '"', '”', "''", '%', '‰', '°'];

    /**
     * Notations that are no unit in a running text: «s» is a Czech preposition («PCI Express 5.0 s celkem»), and
     * «h», «l», «min» and a lone «B» stand beside numbers that are names as often as beside quantities.
     */
    private const array NOT_IN_TEXT = ['s', 'h', 'l', 'L', 'min', 'B'];

    /**
     * Units nobody means by a number typed into a search: «notebook 14 s myší», «ssd m2», «2 ks», «16g» of gigabytes,
     * the «м» and the «мг» of «3200 мгц» still being typed. Such a text is looked for as words.
     */
    private const array NOT_TYPED = ['b', 'g', 'mg', 'm', 's', 'min', 'h', 'l', 'mm²', 'cm²', 'm²', self::PIECES, ...self::MULTIPLIERS];

    /**
     * Units whose numbers are typed with a space between the thousands: «14 700 MB/s», «1 200 TBW». Before any other unit
     * two numbers stand side by side: «ryzen 7 144 hz», «16 512 gb».
     */
    private const array IN_THOUSANDS = ['mb/s', 'mt/s', 'mhz', 'tbw', 'rpm', 'mah'];

    /**
     * Units whose full name is a name too, and the numbers it is a unit after. Gigabytes: the ones memory and drives are
     * made in, so «512 gigabyte» is a size, and «rtx 5070 gigabyte» or «750 gigabyte» is the maker GIGABYTE. «rtx 5070 amp»
     * is a card of ZOTAC, and nobody types amperes.
     */
    private const array NAMES = [
        'gb' => ['/^[\s-]*(?:giga|гига|гіга)/iu', [1, 2, 3, 4, 6, 8, 10, 11, 12, 16, 18, 20, 24, 32, 36, 40, 48, 64, 80, 96, 120, 128, 160, 192, 240,
            250, 256, 320, 384, 480, 500, 512, 768, 960, 1000, 1024, 1920, 2000, 2048, 3840, 4000, 4096, 7680, 8000, 8192]],
        'a' => ['/^[\s-]*amp/iu', []],
    ];

    /**
     * A unit said for another: the transfers of a memory module are called megahertz everywhere. A characteristic measured in
     * the unit on the right reads a number in the one on the left as its own (decision of 2026-12-27), never the other
     * way: a clock in megahertz has no transfers. A search finds both by either (`twin()`).
     */
    private const array SAID_FOR = ['mhz' => 'mt/s'];

    /** The unit whose number stands in the name of a type: «DDR4-3200», «PC4-25600» (`typeNames()`). */
    private const string NAMED_BY_TYPE = 'mt/s';

    /** Up to four digits a number is written without a sign between the thousands, in every language: «3200 MT/s», «7200 rpm». */
    public const int UNGROUPED = 4;

    /** Words and signs that only say «at most», «at least» or «about» before the number, in the catalog's languages. */
    private const string QUALIFIER = '/^(?:(?:up\s+to|max(?:imum|imal|\.)?|min(?:imum|imal|\.)?|at\s+least|at\s+most|approx(?:imately|\.)?|about|around|ca\.|cca\.?'
        .'|до|не\s+более|не\s+менее|не\s+больше|не\s+меньше|как\s+максимум|как\s+минимум|максимум|минимум|макс\.?|мин\.?|около|примерно|приблизительно|прибл\.'
        .'|не\s+більше|не\s+менше|як\s+мінімум|мінімум|мін\.?|щонайменше|принаймні|близько|приблизно'
        .'|až|do|maximálně|minimálně|nejvýše|nejméně|alespoň|asi|přibližně|přibl\.|okolo|kolem)\s+|[~≈≤≥<>]\s*)+/iu';

    /** Groups of three digits separated by spaces of any kind: «1 200», «10 000». */
    private const string SPACED = '/^([0-9]{1,3}(?:[ \x{00A0}\x{202F}\x{2009}][0-9]{3})+)(?![0-9])(?:[.,]([0-9]+))?/u';

    /** Groups of three digits separated by commas, never after a lone 0: «1,200», «1,000,000»; «0,125» is a decimal. */
    private const string COMMAS = '/^((?!0,)[0-9]{1,3}(?:,[0-9]{3})+)(?![0-9])(?:\.([0-9]+))?/u';

    private const string PLAIN = '/^([0-9]+)(?:[.,]([0-9]+))?/u';

    /** @var array{exact: string, any: string, keys: array<string, string>, lower: array<string, string>}|null */
    private static ?array $patterns = null;

    /**
     * What a value says as a number, or null when it is no number: the number written with a dot and without
     * thousands signs, its cell and its size in the characteristic's own unit; `said` - the text names the unit said
     * for the characteristic's own (SAID_FOR).
     *
     * @param  ?string  $unit  the value's own unit (the row's), read when the text names none
     * @param  ?string  $own  the characteristic's unit (`default_unit`)
     * @return array{number: string, cell: string, numeric: float, bare: bool, unit_in_text: bool, raised: bool, said: bool}|null
     */
    public static function read(string $value, ?string $unit = null, ?string $own = null): ?array
    {
        $own = self::trimmed((string) $own);
        $unit = self::trimmed((string) $unit);
        $rest = self::trimmed($value);
        $qualified = false;
        if (preg_match(self::QUALIFIER, $rest, $match) === 1) {
            $rest = substr($rest, strlen($match[0]));
            $qualified = true;
        }
        $number = self::number($rest);
        if ($number === null) {
            return null;
        }
        [$digits, $rest] = $number;
        // «1.2.3», «2,0,1» are versions and dates; «2 × 8 GB», «4x M.2» products; «60–120 Hz», «10 to 20 W» ranges.
        if (preg_match('/^[.,][0-9]/', $rest) === 1 || self::product($rest) || self::range($rest)) {
            return null;
        }
        $written = self::unitAt($rest, $own);
        if ($written === false) {
            return null;
        }
        $inText = $written !== null;
        $said = $written['said'] ?? false;
        // «1600 MHz (3200 MT/s)», «1600 MHz (DDR4-3200)» name a clock and the transfers: what the first number is, nobody knows.
        if ($said && self::saysOtherwise($digits, $written['rest'], $written['unit']['key'])) {
            return null;
        }
        if ($inText) {
            $rest = $written['rest'];
        } elseif (preg_match('/^\p{L}/u', $rest) === 1) {
            // Letters right after the digits that are no unit: a code, «5600X», «13900K».
            return null;
        }
        $read = $written['unit'] ?? self::fallback($unit, $own);
        if ($read === false) {
            return null;
        }
        if ($own === '' && ($read['key'] ?? null) === self::PIECES) {
            // Pieces are what a characteristic without a unit counts: «2 pcs» is the row of «2».
            $read = null;
        }
        if ($inText && (self::product($rest) || self::range($rest))) {
            return null;
        }
        $tail = self::trimmed($rest);
        $bare = ! $qualified && ($tail === '' || $tail === '.');
        if (! $bare && $tail !== '' && ! self::separated($rest)) {
            // The unit stands right after the number. Where a number has a unit and its text names none there, the word may be
            // a unit the table does not know («1,850 KIOPS», «5 years» of one in months) or another thing counted («3-cell,
            // 41 Wh»), and a sign joins another number («16/32»): the number is not known to be in the characteristic's unit.
            if ($read !== null && ! $inText && $tail !== '.') {
                return null;
            }
            // Plain words before the first separator: a characteristic without a unit counts a thing there
            // («10 cores», «4 DIMM slots»), and another number there makes the value no number («8 P-cores + 16 E-cores»).
            // With a unit, another number of the same quantity is a sum or a choice: «8 GB onboard + 8 GB SO-DIMM».
            $segment = (string) preg_split('/[,;:(\[—–]|\s-\s/u', $tail, 2)[0];
            if ($read === null ? preg_match('/[0-9]/', $segment) === 1 : self::another($segment, $digits, $read, $own)) {
                return null;
            }
        }

        return [...self::reading($digits, $read, $own, $bare, $inText), 'said' => $said];
    }

    /** The cell of a value, or null when it is no number. */
    public static function cell(string $value, ?string $unit = null, ?string $own = null): ?string
    {
        return self::read($value, $unit, $own)['cell'] ?? null;
    }

    /**
     * The number with a unit a text typed into a search begins with - «16гб ddr5», «3,4 GHz», «27 дюймів», «15,6″» - as an
     * expression (`SearchWord`) that finds it however a card writes it, and what was typed after it; null when it begins
     * with none. A size is one size in every unit: «1000 gb» finds «1 TB», «1200 tb» finds «1,200 TBW».
     *
     * @return array{expression: string, rest: string}|null
     */
    public static function typed(string $text): ?array
    {
        [$digits, $rest] = self::number($text) ?? [null, ''];
        $unit = $digits === null ? null : self::unitAt($rest, '');
        $key = is_array($unit) ? $unit['unit']['key'] : null;
        if ($key === null || in_array($key, self::NOT_TYPED, true)) {
            return null;
        }
        $spaced = preg_match('/\s/u', substr($text, 0, strlen($text) - strlen($rest))) === 1;
        [$name, $numbers] = self::NAMES[$key] ?? ['', []];
        if (($spaced && ! in_array($key, self::IN_THOUSANDS, true)) || ($name !== '' && preg_match($name, $rest) === 1 && ! in_array((int) $digits, $numbers, true))) {
            return null;
        }
        $size = fn (string $number, string $key): string => self::anySpelling($number).'[\s-]?'.self::anyNotation($key);
        $raised = self::reading($digits, ['key' => $key, 'own' => false], '', true, true);
        $sizes = array_unique([$size($digits, $key), $size($raised['number'], explode(' ', $raised['cell'], 2)[1])]);
        $expression = '(?<![0-9])(?<![0-9][.,])(?:'.implode('|', $sizes).')(?!\/[sс]|[\p{L}0-9])';
        // The transfers of a module stand in the name of its type too: «DDR4-3200».
        $expression = self::twin($key) !== null ? '(?:'.$expression.'|ddr[0-9]x?[\s-]?'.self::anySpelling($digits).'(?![0-9]))' : $expression;

        return ['expression' => '(?i)'.$expression, 'rest' => $unit['rest']];
    }

    /**
     * A bare number as the catalog writes it («3.40 GHz» → «3.4 GHz», «16гб» → «16 GB», «15.6 inches» → «15.6 in»):
     * null for anything else, a number with a note included. A number written without a unit stays without one.
     */
    public static function written(string $value, ?string $unit = null, ?string $own = null): ?string
    {
        $reading = self::read($value, $unit, $own);
        if ($reading === null || ! $reading['bare']) {
            return null;
        }

        // A unit said for the own one is written as the own: «3200 MHz» of a characteristic in MT/s is «3200 MT/s».
        return $reading['unit_in_text'] || $reading['raised'] ? self::label($reading['cell'], CatalogLocales::CONTENT_SOURCE, $own)
            : self::digits($reading['number'], CatalogLocales::CONTENT_SOURCE);
    }

    /**
     * A row of a filter named by its cell, as a language writes a number and a unit: English «14,700 MB/s», «3.4 GHz»,
     * «15.6 in»; Czech, Ukrainian and Russian «14 700 MB/s» with a space that does not break, «3,4 GHz», «15,6″». Four digits
     * stand together in all of them, «1200 TB».
     */
    public static function label(string $cell, string $locale, ?string $own = null): string
    {
        if (preg_match('/^([0-9]+(?:\.[0-9]+)?)(?: (.+))?$/u', $cell, $match) !== 1) {
            return $cell;
        }
        $number = self::digits($match[1], $locale);
        $unit = isset($match[2]) ? self::shown($match[2], $locale, $own) : '';

        return $unit === '' ? $number : (in_array($unit, self::GLUED, true) ? $number.$unit : $number.' '.$unit);
    }

    /**
     * A cell's row in every language the shop can be read in. English is one of them: without it an English
     * visitor, whose cards fall back to the shop's main language, read «14 700 MB/s» and «15,6″».
     *
     * @return array<string, string>
     */
    public static function labels(string $cell, ?string $own = null): array
    {
        $labels = [];
        foreach ([CatalogLocales::CONTENT_SOURCE, ...array_keys(CatalogLocales::TRANSLATION_OPTIONS)] as $locale) {
            $labels[$locale] = self::label($cell, $locale, $own);
        }

        return $labels;
    }

    /** One unit written two ways, in any case, Latin or Cyrillic: «гб» is «GB», «inches» is «inch». */
    public static function sameUnit(string $written, string $unit): bool
    {
        $left = self::key(self::trimmed($written));
        $right = self::key(self::trimmed($unit));

        return $left !== null ? $left === $right : mb_strtolower(self::trimmed($written)) === mb_strtolower(self::trimmed($unit));
    }

    /** Whether a unit is said for the characteristic's own: «MHz» of one measured in MT/s, never «MT/s» of one in MHz. */
    public static function saidFor(?string $unit, ?string $own): bool
    {
        $target = self::SAID_FOR[self::key(self::trimmed((string) $unit)) ?? ''] ?? null;

        return $target !== null && $target === self::key(self::trimmed((string) $own));
    }

    /**
     * A bare number in a unit said for another, in that other unit: «2400 MHz» is «2400 mt/s». Null for anything else. For
     * two characteristics put side by side (`AttributeDictionary::compare()`), where either may hold what the other says.
     */
    public static function saidAs(string $value): ?string
    {
        foreach (self::SAID_FOR as $own) {
            $reading = self::read($value, null, $own);
            if ($reading !== null && $reading['said'] && $reading['bare']) {
                return $reading['cell'];
            }
        }

        return null;
    }

    /**
     * Whether a text states this quantity in any notation: «3400 MHz» stands in «3.4 GHz», «1000 GB» in «1 TB», «3200 MT/s» in
     * «3200 MHz», «DDR4-3200» and «PC4-25600». Only for a number with a unit and nothing more; for a quotation, which keeps
     * its page's words. A unit said for another goes one way here too: «DDR4-2400» is no evidence of a clock of 2400 MHz.
     */
    public static function saidIn(string $value, string $text): bool
    {
        $quantity = self::quantity($value);
        if ($quantity === null) {
            return false;
        }
        [$digits, $key] = $quantity;
        $stated = self::quantities($text);
        $named = $key === self::NAMED_BY_TYPE ? self::typeNames($text, $digits) : [];
        if (in_array(true, $named, true) || collect($stated)->contains(fn (array $other): bool => self::UNITS[$other[1]][0] === self::UNITS[$key][0] && self::sameSize($quantity, $other))) {
            return true;
        }
        // Memory moves twice in a clock: megahertz that are half of the transfers the text names are its clock.
        $twice = [(string) (2 * (float) $digits), $key];
        if (($key === self::NAMED_BY_TYPE && in_array(true, self::typeNames($text, $twice[0]), true))
            || collect($stated)->contains(fn (array $other): bool => self::UNITS[$other[1]][0] === self::UNITS[$key][0] && self::sameSize($twice, $other))) {
            return false;
        }

        return collect($stated)->contains(fn (array $other): bool => self::sameSize($quantity, $other));
    }

    /**
     * Whether a value is the quantity another one published in another unit, notes aside: «3200 MT/s (CL16)» of «3200 MHz», «3400 MHz» of «3.4 GHz».
     * Never the other way with a unit said for another, nor when the published one names two different numbers, nor when
     * one of them only says «up to».
     */
    public static function saidAlike(string $value, string $published): bool
    {
        $quantity = self::quantity(TextValue::bare($value));
        $other = self::quantity(TextValue::bare($published));

        return $quantity !== null && $other !== null && $quantity !== $other && self::sameSize($quantity, $other)
            && preg_match(self::QUALIFIER, self::trimmed($value)) === preg_match(self::QUALIFIER, self::trimmed($published))
            && self::read($published, null, ltrim(self::UNITS[$quantity[1]][2], '=')) !== null;
    }

    /**
     * The unit a bare number is written with, as the catalog writes units: «W» of «450 W», «in» of «27-inch». Null for a
     * number without a unit the table knows, one with a note or a word before it, a count of pieces, and any other text.
     */
    public static function unitOf(string $value): ?string
    {
        $reading = self::read($value);
        if ($reading === null || ! $reading['bare'] || ! $reading['unit_in_text']) {
            return null;
        }
        [, $rest] = self::number(self::trimmed($value));
        $key = self::unitAt($rest, '')['unit']['key'] ?? null;

        return $key === null || $key === self::PIECES ? null : ltrim(self::UNITS[$key][2], '=');
    }

    /**
     * The notations a running text writes after a quantity, for the display rule of numbers (`LocalNumbers`): words
     * and signs in Latin letters, the longest first, without those that stand beside names as often.
     *
     * @return array{words: list<string>, signs: list<string>}
     */
    public static function textNotations(): array
    {
        $words = [];
        $signs = [];
        foreach (self::UNITS as [, , $written, $others]) {
            foreach ([$written, ...$others] as $notation) {
                $notation = ltrim($notation, '=');
                if (in_array($notation, self::NOT_IN_TEXT, true) || preg_match('/\p{Cyrillic}/u', $notation) === 1) {
                    continue;
                }
                if (preg_match('/\p{L}/u', $notation) === 1) {
                    $words[] = $notation;
                } else {
                    $signs[] = $notation;
                }
            }
        }
        $longest = fn (string $left, string $right): int => mb_strlen($right) <=> mb_strlen($left) ?: strcmp($left, $right);
        $words = array_values(array_unique($words));
        $signs = array_values(array_unique($signs));
        usort($words, $longest);
        usort($signs, $longest);

        return ['words' => $words, 'signs' => $signs];
    }

    /**
     * The number at the start of a text: its digits with a dot, and the text after it.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function number(string $text): ?array
    {
        foreach ([self::SPACED, self::COMMAS, self::PLAIN] as $pattern) {
            if (preg_match($pattern, $text, $match) === 1) {
                $whole = ltrim((string) preg_replace('/[^0-9]/', '', $match[1]), '0') ?: '0';
                $fraction = rtrim($match[2] ?? '', '0');

                return [$fraction === '' ? $whole : $whole.'.'.$fraction, substr($text, strlen($match[0]))];
            }
        }

        return null;
    }

    /** A number as an expression of its writings: «14700», «14 700» and «14,700», «3.4», «3,4» and «3.40». */
    private static function anySpelling(string $number): string
    {
        [$whole, $fraction] = array_pad(explode('.', $number, 2), 2, '');

        return preg_replace('/\B(?=([0-9]{3})+$)/', '[\\s,]?', $whole).($fraction === '' ? '(?:[.,]0+)?' : '[.,]'.$fraction.'0*');
    }

    /** Every notation of a unit and of the units of the same size, as an expression; one whose case carries meaning in its own case. */
    private static function anyNotation(string $key): string
    {
        [$quantity, $size] = self::UNITS[$key];
        $any = $exact = [];
        foreach (self::UNITS as $same => [$of, $as, $written, $others]) {
            if ($same !== self::twin($key) && ($of !== $quantity || $as != $size)) {
                continue;
            }
            // A cell names a unit by its key, in small letters.
            foreach ([$written, ...$others, ...(str_starts_with($written, '=') ? ['='.$same] : [])] as $notation) {
                str_starts_with($notation, '=') ? $exact[] = substr($notation, 1) : $any[] = $notation;
            }
        }

        return '(?:'.implode('|', array_filter([$any === [] ? '' : self::alternation($any), $exact === [] ? '' : '(?-i:'.self::alternation($exact).')'])).')';
    }

    /** @param  list<string>  $notations */
    private static function alternation(array $notations): string
    {
        usort($notations, fn (string $left, string $right): int => mb_strlen($right) <=> mb_strlen($left));

        return implode('|', array_map(fn (string $notation): string => preg_quote($notation, '/'), $notations));
    }

    /** A multiplication sign after the number and then another number or a thing: «2 × 8 GB», «4x M.2», «2x8GB». */
    private static function product(string $rest): bool
    {
        return preg_match('/^\s*(?:[×*]\s*[0-9\p{L}]|[xхX](?:\s*[0-9]|\s+\p{L}))/u', $rest) === 1;
    }

    /**
     * A dash or a word of a range and then another number: «60–120 Hz», «10 to 20 W», «5 až 10». A product after a
     * dash is a note: «16 GB - 2 × 8 GB».
     */
    private static function range(string $rest): bool
    {
        return preg_match('/^\s*(?:[–—~-]|to|až|до|bis)\s*(?>[0-9]+(?:[.,][0-9]+)?)(?!\s*[×xхX*]\s*[0-9])/iu', $rest) === 1;
    }

    /** A separator before a note: a comma, a semicolon, a colon, an opening bracket, a long dash, a hyphen after a space. */
    private static function separated(string $rest): bool
    {
        return preg_match('/^\s*[,;:(\[—–]|^\s+-/u', $rest) === 1;
    }

    /**
     * The unit right after the number, with or without a space or a hyphen: a unit of the table, or the
     * characteristic's own unit the table does not know. Null when none follows; false when one of another quantity
     * than the characteristic's does («3200 MT/s» of a characteristic in MHz is no number of it). A unit said for the own one
     * is the own one.
     *
     * @return array{unit: array{key: ?string, own: bool}, rest: string, said?: bool}|false|null
     */
    private static function unitAt(string $rest, string $own): array|false|null
    {
        if (preg_match('/^(\s*-?\s?)(.*)$/su', $rest, $gap) !== 1) {
            return null;
        }
        $tail = $gap[2];
        $patterns = self::patterns();
        $notation = null;
        if (preg_match($patterns['exact'], $tail, $match) === 1) {
            $notation = $match[0];
            $key = $patterns['keys'][$notation];
        } elseif (preg_match($patterns['any'], $tail, $match) === 1) {
            $notation = $match[0];
            $key = $patterns['lower'][mb_strtolower($notation)];
        }
        $ownKey = self::key($own);
        // «in» is an English word as often as an inch: it is the unit at the end or before a note only. «28 in total» counts
        // something; a characteristic that is a length has it wherever it stands, «15.6 in IPS».
        if ($notation !== null && mb_strtolower($notation) === 'in' && ($ownKey === null || self::UNITS[$ownKey][0] !== 'length')
            && preg_match('/^\s*(?:$|[,;:(\[—–.)\/]|-\s)/u', substr($tail, strlen($notation))) !== 1) {
            $notation = null;
        }
        if ($notation !== null && in_array($key, self::MULTIPLIERS, true)) {
            return false;
        }
        if ($notation !== null && ! ($own !== '' && $ownKey === null && mb_strtolower($notation) !== mb_strtolower($own))) {
            if ($ownKey !== null && (self::SAID_FOR[$key] ?? null) === $ownKey) {
                return ['unit' => ['key' => $ownKey, 'own' => false], 'rest' => substr($tail, strlen($notation)), 'said' => true];
            }
            if ($ownKey !== null && self::UNITS[$key][0] !== self::UNITS[$ownKey][0]) {
                return false;
            }

            return ['unit' => ['key' => $key, 'own' => false], 'rest' => substr($tail, strlen($notation))];
        }
        // A unit the table does not know is read when it is the characteristic's own, in any case.
        if ($own !== '' && $ownKey === null && mb_strtolower(mb_substr($tail, 0, mb_strlen($own))) === mb_strtolower($own)
            && preg_match('/^[\p{L}\p{N}]/u', mb_substr($tail, mb_strlen($own))) !== 1) {
            return ['unit' => ['key' => null, 'own' => true], 'rest' => substr($tail, strlen(mb_substr($tail, 0, mb_strlen($own))))];
        }
        if ($notation !== null) {
            // A unit of the table beside a characteristic whose own unit it does not know: another quantity.
            return false;
        }

        return null;
    }

    /**
     * The unit of a value whose text names none: the row's, when it measures what the characteristic does, then the
     * characteristic's own. Null for a characteristic without a unit.
     *
     * @return array{key: ?string, own: bool}|false|null
     */
    private static function fallback(string $unit, string $own): array|false|null
    {
        $ownKey = self::key($own);
        $rowKey = self::key($unit);
        if ($unit !== '' && $rowKey !== null && ! in_array($rowKey, self::MULTIPLIERS, true)
            && ($own === '' || ($ownKey !== null && self::UNITS[$rowKey][0] === self::UNITS[$ownKey][0]))) {
            return ['key' => $rowKey, 'own' => false];
        }
        if ($own !== '') {
            return ['key' => $ownKey, 'own' => $ownKey === null];
        }

        // A characteristic without a unit counts a thing: a row's unit the table does not know names it, «8» and «cores».
        return $unit !== '' && $rowKey !== null ? false : null;
    }

    /** The other unit of a pair said for one another, either way. */
    private static function twin(string $key): ?string
    {
        return self::SAID_FOR[$key] ?? (array_search($key, self::SAID_FOR, true) ?: null);
    }

    /**
     * Whether the text after a number in a unit said for another names a different number of either, in any notation:
     * «1600 MHz (3200 MT/s)», «1600 MHz (DDR4-3200)», «1600 MHz (effective 3200 MHz)».
     */
    private static function saysOtherwise(string $digits, string $rest, string $unit): bool
    {
        $own = [$digits, $unit];
        $said = [self::UNITS[$unit][0], ...array_map(fn (string $key): string => self::UNITS[$key][0], array_keys(self::SAID_FOR, $unit, true))];

        return ($unit === self::NAMED_BY_TYPE && in_array(false, self::typeNames($rest, $digits), true))
            || collect(self::quantities($rest))->contains(fn (array $other): bool => in_array(self::UNITS[$other[1]][0], $said, true) && ! self::sameSize($own, $other));
    }

    /**
     * Every type of memory a text names, and whether its name says this number of transfers: «DDR4-3200» by the number itself,
     * «PC4-25600» by eight bytes a transfer, rounded down as the makers do («PC4-21300» is 2666). «PC4-3200AA» says the number too: a
     * module of the fourth generation on has a bandwidth of five digits.
     *
     * @return list<bool>
     */
    private static function typeNames(string $text, string $digits): array
    {
        preg_match_all('/(?<![\p{L}\p{N}])(?:lp)?(ddr|pc)([0-9])[a-z]?(?:-([0-9]{3,5})|\s?([0-9]{4,5}))(?![0-9])(?!\s?[kmgtкмгт]i?[bб](?!\/))/iu', $text, $names, PREG_SET_ORDER);

        return array_map(function (array $name) use ($digits): bool {
            $number = $name[3] !== '' ? $name[3] : $name[4];
            $bandwidth = strtolower($name[1]) === 'pc' && ((int) $name[2] < 4 || strlen($number) === 5);

            return $bandwidth ? abs(8 * (float) $digits - (float) $number) < 100 : (float) $number === (float) $digits;
        }, $names);
    }

    /**
     * A number with a unit and nothing more, whatever stands before it as «up to».
     *
     * @return array{0: string, 1: string}|null its digits and the unit's key
     */
    private static function quantity(string $value): ?array
    {
        [$digits, $rest] = self::number((string) preg_replace(self::QUALIFIER, '', self::trimmed($value))) ?? [null, ''];
        $unit = $digits === null ? null : self::unitAt($rest, '');

        return is_array($unit) && $unit['unit']['key'] !== null && self::trimmed($unit['rest']) === '' ? [$digits, $unit['unit']['key']] : null;
    }

    /**
     * Every number of a text a unit follows.
     *
     * @return list<array{0: string, 1: string}> digits and the unit's key
     */
    private static function quantities(string $text): array
    {
        $found = [];
        for ($at = 0; preg_match('/(?<![\p{L}\p{N}.,])[0-9]/u', $text, $match, PREG_OFFSET_CAPTURE, $at) === 1; $at = strlen($text) - strlen($after)) {
            [$digits, $after] = self::number(substr($text, $match[0][1]));
            $unit = self::unitAt($after, '');
            if (is_array($unit) && $unit['unit']['key'] !== null) {
                $found[] = [$digits, $unit['unit']['key']];
            }
        }

        return $found;
    }

    /**
     * Whether a quantity is the one stated in another unit, exactly: capacities by 1024 or by 1000 as makers count them, and
     * the stated one also in the unit it is said for.
     *
     * @param  array{0: string, 1: string}  $quantity
     * @param  array{0: string, 1: string}  $stated
     */
    private static function sameSize(array $quantity, array $stated): bool
    {
        $sizes = function (array $one): array {
            [$kind, $size] = self::UNITS[$one[1]];

            return [$kind => (float) $one[0] * $size] + ($kind === 'data' ? ['by 1000' => (float) $one[0] * 1000 ** round(log($size, 1024))] : []);
        };
        $of = $sizes($quantity);
        $as = $sizes($stated) + (isset(self::SAID_FOR[$stated[1]]) ? $sizes([$stated[0], self::SAID_FOR[$stated[1]]]) : []);
        foreach (array_intersect_key($of, $as) as $kind => $size) {
            if (abs($size - $as[$kind]) <= 1e-9 * abs($size)) {
                return true;
            }
        }

        return false;
    }

    /** Another number with a unit of the same quantity before the first separator: a sum or a choice. */
    private static function another(string $segment, string $first, array $read, string $own): bool
    {
        $quantity = $read['key'] !== null ? self::UNITS[$read['key']][0] : null;
        preg_match_all('/(?<![\p{L}\p{N}.,])[0-9]+(?:[.,][0-9]+)?/u', $segment, $numbers, PREG_OFFSET_CAPTURE);
        foreach ($numbers[0] as [$digits, $at]) {
            $after = substr($segment, $at + strlen($digits));
            $unit = self::unitAt($after, '');
            if (is_array($unit) && $quantity !== null && $unit['unit']['key'] !== null && self::UNITS[$unit['unit']['key']][0] === $quantity) {
                return true;
            }
            // The same quantity in the unit said for it: «3200 MT/s / 2933 MHz» is a choice, «3200 MT/s 3200 MHz» one number twice.
            if (is_array($unit) && $read['key'] !== null && (self::SAID_FOR[$unit['unit']['key'] ?? ''] ?? null) === $read['key']
                && (self::number($digits)[0] ?? $digits) !== $first) {
                return true;
            }
            if ($quantity === null && $own !== '' && mb_strtolower(mb_substr(ltrim($after), 0, mb_strlen($own))) === mb_strtolower($own)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The reading of a number in a unit: the cell names it in the characteristic's own unit where that is the same
     * size, and a capacity in the next unit when it is a whole number of it.
     *
     * @param  array{key: ?string, own: bool}|null  $unit
     * @return array{number: string, cell: string, numeric: float, bare: bool, unit_in_text: bool, raised: bool}
     */
    private static function reading(string $number, ?array $unit, string $own, bool $bare, bool $inText): array
    {
        $key = $unit['key'] ?? null;
        $raised = false;
        while ($key !== null && in_array($key, self::LADDER, true) && $key !== 'tb' && ! str_contains($number, '.') && (int) $number > 0) {
            $by = (int) $number % 1024 === 0 ? 1024 : ((int) $number % 1000 === 0 ? 1000 : 0);
            if ($by === 0) {
                break;
            }
            $number = (string) intdiv((int) $number, $by);
            $key = self::LADDER[array_search($key, self::LADDER, true) + 1];
            $raised = true;
        }
        $ownKey = self::key($own);
        $cellUnit = match (true) {
            $unit === null => null,
            $key === null => mb_strtolower($own),
            // A unit of the size of the characteristic's own is written as its own: «1,200 TBW» of a characteristic in TB.
            $ownKey !== null && self::UNITS[$key][0] === self::UNITS[$ownKey][0] && self::UNITS[$key][1] == self::UNITS[$ownKey][1] => $ownKey,
            default => $key,
        };
        $numeric = (float) $number;
        if ($key !== null && $ownKey !== null && self::UNITS[$key][0] === self::UNITS[$ownKey][0]) {
            $numeric = $numeric * self::UNITS[$key][1] / self::UNITS[$ownKey][1];
        }

        return ['number' => $number, 'cell' => $cellUnit === null ? $number : $number.' '.$cellUnit, 'numeric' => round($numeric, 4),
            'bare' => $bare, 'unit_in_text' => $inText, 'raised' => $raised];
    }

    /** A unit as a language writes it: the table's notation, the characteristic's own as written, or the cell's. */
    private static function shown(string $unit, string $locale, ?string $own): string
    {
        $key = self::key($unit);
        if ($key !== null && ! in_array($key, self::MULTIPLIERS, true)) {
            return self::SHOWN[$key][$locale] ?? ltrim(self::UNITS[$key][2], '=');
        }
        $own = self::trimmed((string) $own);

        return $own !== '' && mb_strtolower($own) === $unit ? $own : $unit;
    }

    /**
     * A number as a language writes it: English «14,700.5», the others «14 700,5» with a space that does not break. Four
     * digits are not parted (decision of 2026-12-27), as the SI brochure has it: «1200.5».
     */
    private static function digits(string $number, string $locale): string
    {
        [$whole, $fraction] = array_pad(explode('.', $number, 2), 2, null);
        $english = ! array_key_exists($locale, CatalogLocales::TRANSLATION_OPTIONS);
        $whole = strlen($whole) > self::UNGROUPED ? (string) preg_replace('/\B(?=(\d{3})+$)/', $english ? ',' : "\u{00A0}", $whole) : $whole;

        return $fraction === null ? $whole : $whole.($english ? '.' : ',').$fraction;
    }

    /** The unit of the table a notation names, in its own case first; null for one the table does not know. */
    private static function key(string $notation): ?string
    {
        if ($notation === '') {
            return null;
        }
        if (isset(self::UNITS[$notation])) {
            return $notation;
        }
        $patterns = self::patterns();

        return $patterns['keys'][$notation] ?? $patterns['lower'][mb_strtolower($notation)] ?? null;
    }

    /** @return array{exact: string, any: string, keys: array<string, string>, lower: array<string, string>} */
    private static function patterns(): array
    {
        if (self::$patterns !== null) {
            return self::$patterns;
        }
        $keys = [];
        $lower = [];
        foreach (self::UNITS as $key => [, , $written, $others]) {
            foreach ([$written, ...$others] as $notation) {
                $cased = str_starts_with($notation, '=');
                $notation = ltrim($notation, '=');
                $keys[$notation] ??= $key;
                if (! $cased) {
                    $lower[mb_strtolower($notation)] ??= $key;
                }
            }
        }

        // A letter or a digit goes on with a word, and so does one after a dot: «4 m.2 slots» are no metres.
        return self::$patterns = [
            'exact' => '/^(?:'.self::alternation(array_keys($keys)).')(?!\.?[\p{L}\p{N}])/u',
            'any' => '/^(?:'.self::alternation(array_keys($lower)).')(?!\.?[\p{L}\p{N}])/iu',
            'keys' => $keys,
            'lower' => $lower,
        ];
    }

    /** Spaces of any kind off both ends. */
    private static function trimmed(string $text): string
    {
        return (string) preg_replace('/^\s+|\s+$/uD', '', $text);
    }
}
