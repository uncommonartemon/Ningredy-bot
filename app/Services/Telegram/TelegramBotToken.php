<?php

namespace App\Services\Telegram;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * The bot's token as entered in Settings → Telegram (decision of 2026-12-04). It is kept like
 * the AI keys: encrypted in app_settings, and when present it wins over TELEGRAM_BOT_TOKEN
 * from .env. It is never shown back, and the chat has no way to it: a token typed into a
 * conversation would stay in the message log and in what is sent to a model.
 */
class TelegramBotToken
{
    /** The token saved in the admin, or null when none is (then .env's applies). */
    public function stored(): ?string
    {
        try {
            $encrypted = AppSetting::valueFor(AppSetting::TELEGRAM_BOT_TOKEN);
        } catch (Throwable) {
            return null;
        }

        if (! is_string($encrypted) || $encrypted === '') {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (Throwable) {
            return null;
        }
    }

    public function hasStored(): bool
    {
        return $this->stored() !== null;
    }

    /** An empty value removes the saved token, and .env's applies again. */
    public function save(?string $token): void
    {
        $token = trim((string) $token);

        AppSetting::put(AppSetting::TELEGRAM_BOT_TOKEN, $token !== '' ? Crypt::encryptString($token) : null);
    }

    /**
     * Puts the saved token where every Telegram call reads it, config('services.telegram.bot_token').
     * Called once per process from AppServiceProvider::boot(); a queue worker therefore keeps
     * the token it started with until it is restarted, which the settings page does on a change.
     */
    public function apply(): void
    {
        $token = $this->stored();

        if ($token !== null) {
            config(['services.telegram.bot_token' => $token]);
        }
    }
}
