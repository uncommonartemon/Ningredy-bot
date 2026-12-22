<?php

namespace App\Services\Telegram;

use App\Models\TelegramUpdate;
use Illuminate\Support\Facades\Cache;

/**
 * What a person was shown in the chat before it is done, change by change: «было → станет» (decision of 2026-12-22). A
 * change is agreed to when it was shown in an earlier message than the one that asks for it, and is still the same
 * change. A title typed after that and a product added after that were not in what the person agreed to, and a change
 * the person has not been told of yet cannot be agreed to at all. The model is asked to show first; this holds it to it.
 */
class ShownChanges
{
    public const string AGREED = 'agreed';

    public const string CHANGED = 'changed_since_shown';

    public const string NOT_SHOWN = 'not_shown';

    private const int HOURS = 24;

    /**
     * Remembers what this message shows. A change shown again keeps the message it was first shown in: a preview read
     * once more before the person's word is carried out does not take the word back.
     *
     * @param  string  $kind  what changes: titles and values are counted apart
     * @param  array<int, array{from: string, to: string}>  $changes  by the id of what changes
     */
    public function show(TelegramUpdate $update, string $kind, array $changes): void
    {
        $shown = $this->shown($update, $kind);
        foreach ($changes as $id => $change) {
            if (($shown[$id][0] ?? null) !== self::mark($change)) {
                $shown[$id] = [self::mark($change), (int) $update->id];
            }
        }
        Cache::put(self::key($update, $kind), $shown, now()->addHours(self::HOURS));
    }

    /**
     * Whether each of these changes was agreed to by the message that asks for them.
     *
     * @param  array<int, array{from: string, to: string}>  $changes
     * @return array<int, self::AGREED|self::CHANGED|self::NOT_SHOWN> by the same ids
     */
    public function states(TelegramUpdate $update, string $kind, array $changes): array
    {
        $shown = $this->shown($update, $kind);

        return array_combine(array_keys($changes), array_map(fn (int $id, array $change): string => match (true) {
            ! isset($shown[$id]) || $shown[$id][1] === (int) $update->id => self::NOT_SHOWN,
            $shown[$id][0] !== self::mark($change) => self::CHANGED,
            default => self::AGREED,
        }, array_keys($changes), $changes));
    }

    /** @return array<int, array{0: string, 1: int}> the change shown and the message it was first shown in, by id */
    private function shown(TelegramUpdate $update, string $kind): array
    {
        $shown = Cache::get(self::key($update, $kind));

        return is_array($shown) ? $shown : [];
    }

    /** @param  array{from: string, to: string}  $change */
    private static function mark(array $change): string
    {
        return hash('xxh128', $change['from']."\0".$change['to']);
    }

    /** One conversation: a private chat, or one person in a group. */
    private static function key(TelegramUpdate $update, string $kind): string
    {
        return 'shown-changes:'.TelegramConversationScope::key((string) $update->chat_id, (string) $update->telegram_user_id).':'.$kind;
    }
}
