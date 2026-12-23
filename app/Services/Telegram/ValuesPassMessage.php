<?php

namespace App\Services\Telegram;

use App\Models\AiOperation;
use App\Services\Catalog\ValuesPass;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What a pass over the values found, as the chat reads it (decision of 2026-12-22, `ValuesPass`): the totals, a numbered
 * line per change, the categories that were not gone over, and what to say to have it written. The bot sends it itself,
 * so the numbers a person answers with are the ones that were written down.
 */
final class ValuesPassMessage
{
    public function __construct(private readonly TelegramClient $telegram, private readonly ValuesPass $values) {}

    /**
     * Sends the result to a chat, its lines from the given number on, and remembers that the chat has it: a later
     * message there may agree to it.
     *
     * @return array{first: ?int, last: ?int, more: int} the numbers listed and how many follow them
     */
    public function send(AiOperation $pass, string $chatId, int $from = 1): array
    {
        $message = $this->compose($pass, $from);
        $this->telegram->sendMessage($chatId, $message['text']);
        $this->values->shownIn($pass, $chatId);

        return array_diff_key($message, ['text' => true]);
    }

    /** @return array{text: string, first: ?int, last: ?int, more: int} */
    public function compose(AiOperation $pass, int $from = 1): array
    {
        $seen = 'Просмотрено категорий: '.count($pass->result['done']);
        $failures = array_map(fn (string $line): string => 'Не просмотрено — '.$line.'.', $this->values->failures($pass));
        if ($pass->status === 'failed') {
            return $this->fitted(['Значения не просмотрены, ничего не изменено.', ...$failures], foot: 'Можно попросить ещё раз.');
        }
        $applied = ValuesPass::applied($pass->result);
        // What was joined or found changed is over; the rest waits, or was left out and can still be named.
        $standing = $this->values->proposals($pass)->whereNotIn('number', [...$applied['joined'], ...$applied['changed']]);
        $listed = $standing->where('number', '>=', $from);
        if ($applied['at'] !== null) {
            $done = 'Сведено '.Carbon::parse($applied['at'])->format('d.m.Y H:i').': написаний '.count($applied['joined']).', значений '.$applied['values'].'.';

            return $standing->isEmpty() ? $this->fitted([$done]) : $this->fitted([$done.' Осталось как было: '.$standing->count().'.'], $listed,
                'Чтобы свести и что-то из этого, назовите номера: «примени только '.$standing->keys()->first().'».');
        }
        if ($standing->isEmpty()) {
            return $this->fitted([$seen.' — каждое значение написано одним способом, сводить нечего.', ...$failures]);
        }

        return $this->fitted([$seen.'. Можно свести написаний: '.$standing->count().', значений: '.$standing->sum('rows').'.', self::whose($standing), ...$failures],
            $listed, 'Пока ничего не изменено: '.self::answers($standing->count()), ', все — в админке: «Характеристики» → «Свести значения»');
    }

    /** Which lines to check: what the model proposed stands first, the rest differs in signs only. */
    private static function whose(Collection $standing): string
    {
        $model = $standing->where('by', 'model')->count();

        return match ($model) {
            0 => 'Разница только в пробелах, регистре и знаках.',
            $standing->count() => 'Всё это предложила модель — проверьте.',
            default => 'Первые '.$model.' предложила модель — проверьте их; у остальных разница только в пробелах, регистре и знаках.',
        };
    }

    /** What to say to have it written, with numbers the list has. */
    private static function answers(int $count): string
    {
        return match (true) {
            $count === 1 => 'скажите «примени», и сведу.',
            $count < 7 => 'скажите «примени» — сведу всё, «примени, кроме 2» или «только 1» — часть.',
            default => 'скажите «примени» — сведу всё, «примени, кроме 3 и 7» или «только 1-5» — часть.',
        };
    }

    /**
     * As many lines as one message holds. The client cuts a longer text at its end, and the end says what to answer.
     *
     * @param  list<string>  $head
     * @param  Collection<int, array<string, mixed>>|null  $proposals  by number
     * @param  string  $rest  what follows «и ещё N» when not every line fits
     * @return array{text: string, first: ?int, last: ?int, more: int}
     */
    private function fitted(array $head, ?Collection $proposals = null, ?string $foot = null, string $rest = ''): array
    {
        $proposals ??= collect();
        $text = fn (array $lines, int $left): string => implode("\n\n", array_filter([implode("\n", $head),
            implode("\n", $left === 0 ? $lines : [...$lines, '…и ещё '.$left.$rest.'.']), $foot], 'filled'));
        $room = TelegramClient::TEXT_LIMIT - mb_strlen($text([], $proposals->count()));
        $lines = [];
        foreach ($proposals as $number => $proposal) {
            $line = $number.'. '.$proposal['category_name'].' · '.$proposal['characteristic'].': «'.$proposal['from'].'» → «'.$proposal['to'].'» ('.$proposal['rows'].')';
            $room -= mb_strlen($line) + 1;
            if ($room < 0) {
                break;
            }
            $lines[$number] = $line;
        }
        $left = $proposals->count() - count($lines);

        return ['text' => $text($lines, $left), 'first' => array_key_first($lines), 'last' => array_key_last($lines), 'more' => $left];
    }
}
