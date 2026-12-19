<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Decision of 2026-12-14: «Да» and «Нет» are not text. A value that begins with a yes/no word is an
 * answer with an optional note: its filter cell (`normalized_value`) is `yes` or `no`, its
 * `boolean_value` is the answer, and the word alone in another case or language is written «Yes» or
 * «No» with that word in every language of a card. Values written before were each a cell of their
 * own - «No», «No (non-ECC)», «No, non-ECC» - and are read here again by the same rule.
 *
 * The rule is written out below and not taken from the application: the application's reader may
 * change later, this migration must not. A value with a note stays as it was written, with its own
 * translations; a translation somebody stated for a bare word stays too, only a missing one is added.
 */
return new class extends Migration
{
    /** An answer: the word alone, or the word and a comma, a semicolon, a colon, an opening bracket, a long dash, a hyphen after a space, or a final full stop. */
    private const string ANSWER = '/^\s*(?<word>yes|true|да|так|ano|no|false|нет|ні|ne)\s*(?:$|\.\s*$|(?<separator>[,;:(\[—–]|(?<=\s)-)(?<note>.*)$)/isuD';

    private const array SAY_YES = ['yes', 'true', 'да', 'так', 'ano'];

    /** The word of each answer in the languages a card is translated into: yes, no. */
    private const array TRANSLATED = ['cs' => ['Ano', 'Ne'], 'uk' => ['Так', 'Ні'], 'ru' => ['Да', 'Нет']];

    public function up(): void
    {
        $yesNoType = $this->yesNoType();
        DB::table('attribute_values')->select(['id', 'attribute_definition_id', 'value', 'normalized_value', 'boolean_value', 'translations'])
            ->chunkById(500, function (Collection $rows) use ($yesNoType): void {
                foreach ($rows as $row) {
                    $changes = $this->readAgain($row, $yesNoType->has((int) $row->attribute_definition_id));
                    if ($changes !== []) {
                        // Plain queries: `updated_at` stays, nobody edited these values.
                        DB::table('attribute_values')->where('id', $row->id)->update($changes);
                    }
                }
            });
    }

    public function down(): void
    {
        // What cannot be told apart again, and stays: the spelling a bare answer had before it was written
        // «Yes» or «No» («да», «TRUE», «yes.»), the translations added to it, and the answer of a value of a
        // characteristic of the yes/no type, which `boolean_value` held before this as well.
        $yesNoType = $this->yesNoType();
        DB::table('attribute_values')->whereIn('normalized_value', ['yes', 'no'])->select(['id', 'value', 'normalized_value'])
            ->chunkById(500, function (Collection $rows): void {
                foreach ($rows as $row) {
                    // In PHP: SQLite's own lower() does not change the case of a Cyrillic letter.
                    $lowered = mb_substr(mb_strtolower(trim((string) $row->value)), 0, 255);
                    if ($lowered !== $row->normalized_value) {
                        DB::table('attribute_values')->where('id', $row->id)->update(['normalized_value' => $lowered]);
                    }
                }
            });
        DB::table('attribute_values')->whereNotNull('boolean_value')
            ->whereNotIn('attribute_definition_id', $yesNoType->keys()->all())->update(['boolean_value' => null]);
    }

    /** @return Collection<int, int> the characteristics of the yes/no type, by id */
    private function yesNoType(): Collection
    {
        return DB::table('attribute_definitions')->where('data_type', 'boolean')->pluck('id')
            ->mapWithKeys(fn (mixed $id): array => [(int) $id => (int) $id]);
    }

    /**
     * The columns of one value that the rule writes otherwise than they are.
     *
     * @return array<string, mixed>
     */
    private function readAgain(object $row, bool $digits): array
    {
        $written = (string) $row->value;
        $trimmed = (string) preg_replace('/^\s+|\s+$/uD', '', $written);
        $note = null;
        if ($digits && in_array($trimmed, ['1', '0'], true)) {
            $answer = $trimmed === '1';
        } elseif (preg_match(self::ANSWER, $written, $match) === 1) {
            $answer = in_array(mb_strtolower($match['word']), self::SAY_YES, true);
            $note = $this->note($match);
        } else {
            // No answer: its cell stays what it was, and it gives no answer.
            return $row->boolean_value === null ? [] : ['boolean_value' => null];
        }

        $changes = [];
        $cell = $answer ? 'yes' : 'no';
        if ($row->normalized_value !== $cell) {
            $changes['normalized_value'] = $cell;
        }
        if ($row->boolean_value === null || (bool) (int) $row->boolean_value !== $answer) {
            $changes['boolean_value'] = $answer;
        }
        if ($note === null) {
            $word = $answer ? 'Yes' : 'No';
            if ($written !== $word) {
                $changes['value'] = $word;
            }
            $translations = json_decode((string) $row->translations, true);
            $translations = is_array($translations) ? $translations : [];
            $filled = $translations;
            foreach (self::TRANSLATED as $locale => $words) {
                if (! is_string($filled[$locale] ?? null) || trim($filled[$locale]) === '') {
                    $filled[$locale] = $words[$answer ? 0 : 1];
                }
            }
            if ($filled !== $translations) {
                $changes['translations'] = json_encode($filled);
            }
        }

        return $changes;
    }

    /**
     * What the value says after its answer, without the sign between and the brackets around it; null when nothing.
     *
     * @param  array<string, string>  $match
     */
    private function note(array $match): ?string
    {
        $separator = $match['separator'] ?? '';
        if ($separator === '') {
            return null;
        }
        $brackets = ['(' => ')', '[' => ']'];
        $note = (string) preg_replace('/^\s+|\s+$/uD', '', isset($brackets[$separator]) ? $separator.$match['note'] : $match['note']);
        $open = mb_substr($note, 0, 1);
        if (isset($brackets[$open]) && mb_substr($note, -1) === $brackets[$open]) {
            $signs = mb_str_split($note);
            $depth = 0;
            $wrapped = true;
            foreach ($signs as $at => $sign) {
                $depth += $sign === $open ? 1 : ($sign === $brackets[$open] ? -1 : 0);
                if ($depth === 0 && $at < count($signs) - 1) {
                    $wrapped = false;

                    break;
                }
            }
            if ($wrapped && $depth === 0) {
                $note = (string) preg_replace('/^\s+|\s+$/uD', '', mb_substr($note, 1, -1));
            }
        }

        return $note === '' ? null : $note;
    }
};
