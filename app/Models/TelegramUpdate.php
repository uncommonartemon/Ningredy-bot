<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TelegramUpdate extends Model
{
    protected $fillable = [
        'update_id', 'telegram_user_id', 'chat_id', 'message_id', 'username',
        'text', 'reply_to_text', 'payload', 'status', 'error', 'processed_at',
        'cancel_requested_at',
    ];

    protected function casts(): array
    {
        return ['payload' => 'array', 'processed_at' => 'datetime', 'cancel_requested_at' => 'datetime'];
    }

    /**
     * Every state a request is written with, as the admin names it. One list for the journal's
     * column, filter and page and for the bot's status page: a state missing here was shown as
     * its code («completed») in every language.
     *
     * @return array<string, string>
     */
    public static function statusLabels(): array
    {
        return [
            'received' => __('Получено'), 'queued' => __('В очереди'), 'processing' => __('Обрабатывается'),
            'delivering' => __('Отправляется ответ'), 'completed' => __('Завершено'), 'processed' => __('Обработано'),
            'failed' => __('Ошибка'), 'cancelled' => __('Отменено'), 'ignored' => __('Пропущено'),
        ];
    }

    public function aiRuns(): HasMany
    {
        return $this->hasMany(AiRun::class);
    }

    public function productDrafts(): HasMany
    {
        return $this->hasMany(ProductDraft::class);
    }

    public function aiOperations(): HasMany
    {
        return $this->hasMany(AiOperation::class);
    }
}
