<?php

namespace App\Services\Telegram;

use App\Models\AppSetting;

class TelegramOperatorAccess
{
    public function allows(mixed $telegramUserId): bool
    {
        return in_array((string) $telegramUserId, $this->ids(), true);
    }

    /**
     * The operators' Telegram ids. In a private chat the chat id is the user's id, so a notice nobody asked for
     * (the server on battery) goes to these.
     *
     * @return list<string>
     */
    public function ids(): array
    {
        $stored = AppSetting::valueFor(AppSetting::TELEGRAM_ALLOWED_USER_IDS);
        $allowed = $stored !== null
            ? array_filter(array_map('trim', preg_split('/[,\n]+/', $stored) ?: []))
            : (array) config('services.telegram.allowed_user_ids', []);

        return array_values(array_unique(array_filter(array_map('strval', $allowed), 'filled')));
    }
}
