<?php

namespace App\Jobs;

use App\Models\AiOperation;
use App\Services\Catalog\ValuesPass;
use App\Services\Telegram\TelegramOperatorAccess;
use App\Services\Telegram\ValuesPassMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One category of a pass over the values of the catalog (decision of 2026-12-22, `ValuesPass`), which queues the next one
 * itself. After the last, the result goes to the chat the pass was asked for in.
 */
class GoOverCategoryValues implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Under the fifteen minutes after which a pass counts as dead: a category still being gone over never looks so. */
    public int $timeout = 840;

    public function __construct(public int $passId, public string $category)
    {
        $this->onQueue('default');
    }

    public function handle(ValuesPass $values): void
    {
        $this->tell($values->goOver($this->passId, $this->category));
    }

    /** A job stopped by its time limit or with its worker costs the pass this category, not the ones after it. */
    public function failed(?Throwable $exception): void
    {
        $this->tell(app(ValuesPass::class)->lost($this->passId, $this->category, $exception));
    }

    /** A message that could not be delivered loses nothing: the result is kept, the chat gives it again on request. */
    private function tell(?AiOperation $over): void
    {
        $asked = $over?->telegramUpdate;
        // Whoever asked may still talk to the bot when the result is there.
        if ($asked === null || blank($asked->chat_id) || ! app(TelegramOperatorAccess::class)->allows($asked->telegram_user_id)) {
            return;
        }
        try {
            app(ValuesPassMessage::class)->send($over, (string) $asked->chat_id);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
