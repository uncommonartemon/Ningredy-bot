<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Decision of 2026-12-27: one fact is one filter row. The filter cell (`normalized_value`) of a value that is text is the
 * text without its final note in round brackets and without the commas between thousands, so «RDIMM» and «RDIMM (registered
 * DIMM)» are one row, as «5,000 mAh» and «5000 mAh» are; the value stays as it was written. The texts written before are read here again by the same rule; answers («yes», «no») and the
 * values of number and yes/no characteristics have rules of their own and are not touched, and a cell that is right already
 * is not written. An earlier draft of this file, never run on a shop, also cut the values of number characteristics
 * that are no number; a development database that ran it keeps those cells until the value is saved again.
 *
 * The rule is written out below and not taken from the application: the application's reader may change later, this
 * migration must not.
 */
return new class extends Migration
{
    /** What stands before the note, and the note: one bracket or several in a row, after a space, brackets inside them closed. */
    private const string NOTED = '/^(?<value>.*?[\p{L}\p{N}].*?)\s+(?<note>(?<group>\((?:[^()]++|(?&group))*+\))(?:\s*(?&group))*+)\s*$/usD';

    /** A number with commas between its thousands: «5,000», «1,550,000». */
    private const string THOUSANDS = '/(?<![\p{L}\p{N}_.,])[1-9][0-9]{0,2}(?:,[0-9]{3})+(?![0-9]|,[0-9]|\.[0-9]{3})/u';

    /** A text that is an answer once its note is cut, «Yes. (XMP)», keeps its note: it is no answer as it stands. */
    private const string ANSWER = '/^\s*(?:yes|true|да|так|ano|no|false|нет|ні|ne)\s*(?:$|\.\s*$|[,;:(\[—–]|(?<=\s)-)/iuD';

    /** As long as the column. */
    private const int LONGEST = 255;

    public function up(): void
    {
        $this->rewrite(function (string $value): ?string {
            $cell = $this->plain(mb_substr(mb_strtolower($this->plain($value)), 0, self::LONGEST));

            return preg_match(self::ANSWER, $cell) === 1 ? null : $cell;
        });
    }

    public function down(): void
    {
        // The whole text again; the others never had another cell.
        $this->rewrite(fn (string $value): ?string => $this->plain($value) === $this->trimmed($value) ? null
            : mb_substr(mb_strtolower($this->trimmed($value)), 0, self::LONGEST));
    }

    /** @param  Closure(string): ?string  $cell  the cell of a text; null - the one it has */
    private function rewrite(Closure $cell): void
    {
        DB::table('attribute_values')
            ->join('attribute_definitions', 'attribute_definitions.id', '=', 'attribute_values.attribute_definition_id')
            ->whereNotIn('attribute_definitions.data_type', ['number', 'boolean'])
            ->whereNotNull('attribute_values.normalized_value')->whereNotIn('attribute_values.normalized_value', ['yes', 'no'])
            ->select(['attribute_values.id', 'attribute_values.value', 'attribute_values.normalized_value'])
            ->chunkById(500, function (Collection $rows) use ($cell): void {
                foreach ($rows as $row) {
                    $becomes = $cell((string) $row->value) ?? $row->normalized_value;
                    if ($becomes !== $row->normalized_value) {
                        // Plain queries: `updated_at` stays, nobody edited these values.
                        DB::table('attribute_values')->where('id', $row->id)->update(['normalized_value' => $becomes]);
                    }
                }
            }, 'attribute_values.id', 'id');
    }

    /** Without the note and without the commas of the thousands. */
    private function plain(string $value): string
    {
        $bare = $this->bare($value);

        return preg_replace_callback(self::THOUSANDS, fn (array $number): string => str_replace(',', '', $number[0]), $bare) ?? $bare;
    }

    /** The text without its final note. One with a semicolon or a bracket earlier is a list, whose last part the note is of: it stays whole. */
    private function bare(string $value): string
    {
        $value = $this->trimmed($value);

        return preg_match(self::NOTED, $value, $match) !== 1 || strpbrk($match['value'], '();') !== false ? $value : $match['value'];
    }

    private function trimmed(string $value): string
    {
        return preg_replace('/^\s+|\s+$/uD', '', $value) ?? trim($value);
    }
};
