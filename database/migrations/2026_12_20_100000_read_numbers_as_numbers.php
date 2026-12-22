<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Decision of 2026-12-17: a number is read as a number. A value of a characteristic of the type `number` that begins with
 * one number is that number, with its unit and an optional note: its filter cell (`normalized_value`) is the number and
 * the unit in lower case («16 gb», «3.4 ghz», «14»), its `numeric_value` the number in the characteristic's own unit.
 * Values written before were each a cell of their own - «16 GB», «16GB», «16 GB DDR5 (2 × 8 GB)» - a thousands comma was
 * read as a decimal point and a kit had no number at all. They are read here again by the same rule.
 *
 * Only the cell and the number are written: the value, its unit and its translations stay as they were written. An
 * answer («Yes, 2 slots») keeps the cell its own rule gave it. The rule is written out below and not taken from the
 * application (`App\Services\Catalog\Measure`): the application's reader may change later, this migration must not.
 */
return new class extends Migration
{
    /** unit => [quantity, its size in the quantity's base unit, how English writes it, the other notations]; «=» reads in that case only. */
    private const array UNITS = [
        'b' => ['data', 1, '=B', ['byte', 'bytes', 'байт', 'байта', 'байтов', 'байтів']],
        'kb' => ['data', 1024, 'KB', ['kB', 'KiB', 'kilobyte', 'kilobytes', 'кб', 'кбайт', 'килобайт', 'кілобайт']],
        'mb' => ['data', 1048576, 'MB', ['MiB', 'megabyte', 'megabytes', 'мб', 'мбайт', 'мегабайт', 'мегабайта', 'мегабайтов', 'мегабайтів']],
        'gb' => ['data', 1073741824, 'GB', ['GiB', 'gigabyte', 'gigabytes', 'гб', 'гбайт', 'гигабайт', 'гигабайта', 'гигабайтов', 'гігабайт', 'гігабайта', 'гігабайтів']],
        'tb' => ['data', 1099511627776, 'TB', ['TiB', 'terabyte', 'terabytes', 'тб', 'тбайт', 'терабайт', 'терабайта', 'терабайтов', 'терабайтів']],
        'tbw' => ['data', 1099511627776, 'TBW', []],
        'pb' => ['data', 1125899906842624, 'PB', ['PiB', 'petabyte', 'petabytes', 'пб', 'петабайт']],
        'bit' => ['bits', 1, 'bit', ['bits', 'бит', 'біт']],
        'b/s' => ['byte_rate', 1, '=B/s', ['=Bps', 'байт/с']],
        'kb/s' => ['byte_rate', 1000, 'KB/s', ['=kB/s', '=KBps', 'кб/с', 'кбайт/с']],
        'mb/s' => ['byte_rate', 1000000, 'MB/s', ['=MBps', 'мб/с', 'мбайт/с']],
        'gb/s' => ['byte_rate', 1000000000, 'GB/s', ['=GBps', 'гб/с', 'гбайт/с']],
        'tb/s' => ['byte_rate', 1000000000000, 'TB/s', ['=TBps', 'тб/с', 'тбайт/с']],
        'kbit/s' => ['bit_rate', 1000, '=Kb/s', ['=Kbps', 'kbps', 'kbit/s', 'кбит/с', 'кбіт/с']],
        'mbit/s' => ['bit_rate', 1000000, '=Mb/s', ['=Mbps', 'mbps', 'mbit/s', 'мбит/с', 'мбіт/с']],
        'gbit/s' => ['bit_rate', 1000000000, '=Gb/s', ['=Gbps', 'gbps', 'gbit/s', 'гбит/с', 'гбіт/с']],
        'tbit/s' => ['bit_rate', 1000000000000, '=Tb/s', ['=Tbps', 'tbps', 'tbit/s']],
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
        'million' => ['count', 1000000, 'million', ['millions']],
        'billion' => ['count', 1000000000, 'billion', ['billions']],
    ];

    private const array MULTIPLIERS = ['million', 'billion'];

    private const array LADDER = ['b', 'kb', 'mb', 'gb', 'tb'];

    private const string QUALIFIER = '/^(?:(?:up\s+to|max(?:imum|imal|\.)?|min(?:imum|imal|\.)?|at\s+least|at\s+most|approx(?:imately|\.)?|about|around|ca\.|cca\.?'
        .'|до|не\s+более|не\s+менее|не\s+больше|не\s+меньше|как\s+максимум|как\s+минимум|максимум|минимум|макс\.?|мин\.?|около|примерно|приблизительно|прибл\.'
        .'|не\s+більше|не\s+менше|як\s+мінімум|мінімум|мін\.?|щонайменше|принаймні|близько|приблизно'
        .'|až|do|maximálně|minimálně|nejvýše|nejméně|alespoň|asi|přibližně|přibl\.|okolo|kolem)\s+|[~≈≤≥<>]\s*)+/iu';

    private const string SPACED = '/^([0-9]{1,3}(?:[ \x{00A0}\x{202F}\x{2009}][0-9]{3})+)(?![0-9])(?:[.,]([0-9]+))?/u';

    private const string COMMAS = '/^((?!0,)[0-9]{1,3}(?:,[0-9]{3})+)(?![0-9])(?:\.([0-9]+))?/u';

    private const string PLAIN = '/^([0-9]+)(?:[.,]([0-9]+))?/u';

    /** @var array{exact: string, any: string, keys: array<string, string>, lower: array<string, string>}|null */
    private ?array $patterns = null;

    public function up(): void
    {
        $own = $this->numberType();
        if ($own->isEmpty()) {
            return;
        }
        DB::table('attribute_values')->whereIn('attribute_definition_id', $own->keys()->all())
            ->select(['id', 'attribute_definition_id', 'value', 'unit', 'normalized_value', 'numeric_value', 'boolean_value'])
            ->chunkById(500, function (Collection $rows) use ($own): void {
                foreach ($rows as $row) {
                    $changes = $this->readAgain($row, $own[(int) $row->attribute_definition_id]);
                    if ($changes !== []) {
                        // Plain queries: `updated_at` stays, nobody edited these values.
                        DB::table('attribute_values')->where('id', $row->id)->update($changes);
                    }
                }
            });
    }

    public function down(): void
    {
        // Each spelling is a cell of its own again, lowered in PHP: SQLite's own lower() does not change a Cyrillic letter.
        // What cannot be told apart again, and stays: the numbers the old readers had written, which were the first digits
        // of a value whatever followed them.
        $own = $this->numberType();
        if ($own->isEmpty()) {
            return;
        }
        DB::table('attribute_values')->whereIn('attribute_definition_id', $own->keys()->all())->whereNull('boolean_value')
            ->select(['id', 'value', 'normalized_value'])
            ->chunkById(500, function (Collection $rows): void {
                foreach ($rows as $row) {
                    $lowered = mb_substr(mb_strtolower(trim((string) $row->value)), 0, 255);
                    if ($lowered !== $row->normalized_value) {
                        DB::table('attribute_values')->where('id', $row->id)->update(['normalized_value' => $lowered]);
                    }
                }
            });
    }

    /** @return Collection<int, string> the characteristics of the type `number`, by id, with their own unit */
    private function numberType(): Collection
    {
        return DB::table('attribute_definitions')->where('data_type', 'number')->get(['id', 'default_unit'])
            ->mapWithKeys(fn (object $definition): array => [(int) $definition->id => (string) $definition->default_unit]);
    }

    /**
     * The columns of one value that the rule writes otherwise than they are: the cell and the number of a value that
     * reads as one; the value's own text as its cell, and no number, for one that does not.
     *
     * @return array<string, mixed>
     */
    private function readAgain(object $row, string $own): array
    {
        if ($row->boolean_value !== null) {
            // An answer, «Yes, 2 slots»: its cell is the answer's.
            return [];
        }
        $reading = $this->read((string) $row->value, (string) $row->unit, $own);
        [$cell, $number] = $reading ?? [mb_substr(mb_strtolower(trim((string) $row->value)), 0, 255), null];
        $changes = [];
        if ($row->normalized_value !== $cell) {
            $changes['normalized_value'] = $cell;
        }
        $stored = $row->numeric_value === null ? null : (float) $row->numeric_value;
        if ($number === null ? $stored !== null : ($stored === null || abs($stored - $number) > 0.00005)) {
            $changes['numeric_value'] = $number;
        }

        return $changes;
    }

    /**
     * The cell and the number of a value, or null when it is no number.
     *
     * @return array{0: string, 1: float}|null
     */
    private function read(string $value, string $unit, string $own): ?array
    {
        $own = $this->trimmed($own);
        $unit = $this->trimmed($unit);
        $rest = $this->trimmed($value);
        $qualified = false;
        if (preg_match(self::QUALIFIER, $rest, $match) === 1) {
            $rest = substr($rest, strlen($match[0]));
            $qualified = true;
        }
        $number = $this->number($rest);
        if ($number === null) {
            return null;
        }
        [$digits, $rest] = $number;
        if (preg_match('/^[.,][0-9]/', $rest) === 1 || $this->product($rest) || $this->range($rest)) {
            return null;
        }
        $written = $this->unitAt($rest, $own);
        if ($written === false) {
            return null;
        }
        $inText = $written !== null;
        if ($inText) {
            $rest = $written['rest'];
        } elseif (preg_match('/^\p{L}/u', $rest) === 1) {
            return null;
        }
        $read = $written['unit'] ?? $this->fallback($unit, $own);
        if ($read === false) {
            return null;
        }
        if ($own === '' && ($read['key'] ?? null) === 'pcs') {
            $read = null;
        }
        if ($inText && ($this->product($rest) || $this->range($rest))) {
            return null;
        }
        $tail = $this->trimmed($rest);
        $bare = ! $qualified && ($tail === '' || $tail === '.');
        if (! $bare && $tail !== '' && ! $this->separated($rest)) {
            if ($read !== null && ! $inText && $tail !== '.') {
                return null;
            }
            $segment = (string) preg_split('/[,;:(\[—–]|\s-\s/u', $tail, 2)[0];
            if ($read === null ? preg_match('/[0-9]/', $segment) === 1 : $this->another($segment, $read, $own)) {
                return null;
            }
        }

        return $this->reading($digits, $read, $own);
    }

    /** @return array{0: string, 1: string}|null the digits with a dot, and the text after them */
    private function number(string $text): ?array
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

    private function product(string $rest): bool
    {
        return preg_match('/^\s*(?:[×*]\s*[0-9\p{L}]|[xхX](?:\s*[0-9]|\s+\p{L}))/u', $rest) === 1;
    }

    private function range(string $rest): bool
    {
        return preg_match('/^\s*(?:[–—~-]|to|až|до|bis)\s*(?>[0-9]+(?:[.,][0-9]+)?)(?!\s*[×xхX*]\s*[0-9])/iu', $rest) === 1;
    }

    private function separated(string $rest): bool
    {
        return preg_match('/^\s*[,;:(\[—–]|^\s+-/u', $rest) === 1;
    }

    /** @return array{unit: array{key: ?string, own: bool}, rest: string}|false|null */
    private function unitAt(string $rest, string $own): array|false|null
    {
        if (preg_match('/^(\s*-?\s?)(.*)$/su', $rest, $gap) !== 1) {
            return null;
        }
        $tail = $gap[2];
        $patterns = $this->patterns();
        $notation = null;
        if (preg_match($patterns['exact'], $tail, $match) === 1) {
            $notation = $match[0];
            $key = $patterns['keys'][$notation];
        } elseif (preg_match($patterns['any'], $tail, $match) === 1) {
            $notation = $match[0];
            $key = $patterns['lower'][mb_strtolower($notation)];
        }
        $ownKey = $this->key($own);
        if ($notation !== null && mb_strtolower($notation) === 'in' && ($ownKey === null || self::UNITS[$ownKey][0] !== 'length')
            && preg_match('/^\s*(?:$|[,;:(\[—–.)\/]|-\s)/u', substr($tail, strlen($notation))) !== 1) {
            $notation = null;
        }
        if ($notation !== null && in_array($key, self::MULTIPLIERS, true)) {
            return false;
        }
        if ($notation !== null && ! ($own !== '' && $ownKey === null && mb_strtolower($notation) !== mb_strtolower($own))) {
            if ($ownKey !== null && self::UNITS[$key][0] !== self::UNITS[$ownKey][0]) {
                return false;
            }

            return ['unit' => ['key' => $key, 'own' => false], 'rest' => substr($tail, strlen($notation))];
        }
        if ($own !== '' && $ownKey === null && mb_strtolower(mb_substr($tail, 0, mb_strlen($own))) === mb_strtolower($own)
            && preg_match('/^[\p{L}\p{N}]/u', mb_substr($tail, mb_strlen($own))) !== 1) {
            return ['unit' => ['key' => null, 'own' => true], 'rest' => substr($tail, strlen(mb_substr($tail, 0, mb_strlen($own))))];
        }
        if ($notation !== null) {
            return false;
        }

        return null;
    }

    /** @return array{key: ?string, own: bool}|false|null */
    private function fallback(string $unit, string $own): array|false|null
    {
        $ownKey = $this->key($own);
        $rowKey = $this->key($unit);
        if ($unit !== '' && $rowKey !== null && ! in_array($rowKey, self::MULTIPLIERS, true)
            && ($own === '' || ($ownKey !== null && self::UNITS[$rowKey][0] === self::UNITS[$ownKey][0]))) {
            return ['key' => $rowKey, 'own' => false];
        }
        if ($own !== '') {
            return ['key' => $ownKey, 'own' => $ownKey === null];
        }

        return $unit !== '' && $rowKey !== null ? false : null;
    }

    private function another(string $segment, array $read, string $own): bool
    {
        $quantity = $read['key'] !== null ? self::UNITS[$read['key']][0] : null;
        preg_match_all('/(?<![\p{L}\p{N}.,])[0-9]+(?:[.,][0-9]+)?/u', $segment, $numbers, PREG_OFFSET_CAPTURE);
        foreach ($numbers[0] as [$digits, $at]) {
            $after = substr($segment, $at + strlen($digits));
            $unit = $this->unitAt($after, '');
            if (is_array($unit) && $quantity !== null && $unit['unit']['key'] !== null && self::UNITS[$unit['unit']['key']][0] === $quantity) {
                return true;
            }
            if ($quantity === null && $own !== '' && mb_strtolower(mb_substr(ltrim($after), 0, mb_strlen($own))) === mb_strtolower($own)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{key: ?string, own: bool}|null  $unit
     * @return array{0: string, 1: float}
     */
    private function reading(string $number, ?array $unit, string $own): array
    {
        $key = $unit['key'] ?? null;
        while ($key !== null && in_array($key, self::LADDER, true) && $key !== 'tb' && ! str_contains($number, '.') && (int) $number > 0) {
            $by = (int) $number % 1024 === 0 ? 1024 : ((int) $number % 1000 === 0 ? 1000 : 0);
            if ($by === 0) {
                break;
            }
            $number = (string) intdiv((int) $number, $by);
            $key = self::LADDER[array_search($key, self::LADDER, true) + 1];
        }
        $ownKey = $this->key($own);
        $cellUnit = match (true) {
            $unit === null => null,
            $key === null => mb_strtolower($own),
            $ownKey !== null && self::UNITS[$key][0] === self::UNITS[$ownKey][0] && self::UNITS[$key][1] == self::UNITS[$ownKey][1] => $ownKey,
            default => $key,
        };
        $numeric = (float) $number;
        if ($key !== null && $ownKey !== null && self::UNITS[$key][0] === self::UNITS[$ownKey][0]) {
            $numeric = $numeric * self::UNITS[$key][1] / self::UNITS[$ownKey][1];
        }

        return [$cellUnit === null ? $number : $number.' '.$cellUnit, round($numeric, 4)];
    }

    private function key(string $notation): ?string
    {
        if ($notation === '') {
            return null;
        }
        if (isset(self::UNITS[$notation])) {
            return $notation;
        }
        $patterns = $this->patterns();

        return $patterns['keys'][$notation] ?? $patterns['lower'][mb_strtolower($notation)] ?? null;
    }

    /** @return array{exact: string, any: string, keys: array<string, string>, lower: array<string, string>} */
    private function patterns(): array
    {
        if ($this->patterns !== null) {
            return $this->patterns;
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
        $alternation = function (array $notations): string {
            usort($notations, fn (string $left, string $right): int => mb_strlen($right) <=> mb_strlen($left));

            return implode('|', array_map(fn (string $notation): string => preg_quote($notation, '/'), $notations));
        };

        return $this->patterns = [
            'exact' => '/^(?:'.$alternation(array_keys($keys)).')(?!\.?[\p{L}\p{N}])/u',
            'any' => '/^(?:'.$alternation(array_keys($lower)).')(?!\.?[\p{L}\p{N}])/iu',
            'keys' => $keys,
            'lower' => $lower,
        ];
    }

    private function trimmed(string $text): string
    {
        return (string) preg_replace('/^\s+|\s+$/uD', '', $text);
    }
};
