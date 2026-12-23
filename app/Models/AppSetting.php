<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AppSetting extends Model
{
    public const TELEGRAM_PROXY_URL = 'telegram.proxy_url';

    public const TELEGRAM_ALLOWED_USER_IDS = 'telegram.allowed_user_ids';

    /** Encrypted; read through App\Services\Telegram\TelegramBotToken only. */
    public const TELEGRAM_BOT_TOKEN = 'telegram.bot_token';

    protected $fillable = ['key', 'value'];

    public static function valueFor(string $key, ?string $fallback = null): ?string
    {
        return static::query()->where('key', $key)->value('value') ?? $fallback;
    }

    public static function put(string $key, ?string $value): self
    {
        return static::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value],
        );
    }

    /**
     * The address the shop is reached by from outside, when one is set and is a web address: what a link sent to somebody
     * begins with. The admin may be opened by an address nobody else can reach, and the bot's worker is opened by none.
     */
    public static function publicAddress(): ?string
    {
        $base = rtrim((string) static::valueFor(self::TELEGRAM_PROXY_URL, (string) config('services.telegram.proxy_url')), '/');

        return filter_var($base, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($base, PHP_URL_SCHEME)), ['http', 'https'], true) ? $base : null;
    }
}
