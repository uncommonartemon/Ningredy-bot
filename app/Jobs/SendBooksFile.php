<?php

namespace App\Jobs;

use App\Models\StockUnit;
use App\Models\TelegramUpdate;
use App\Services\Catalog\BooksFile;
use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramOperatorAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

/**
 * The books asked for in the chat, written off the request that asked and sent as a document to the chat it came from. The
 * file is there only while it is sent: it is deleted whatever came of it, and a failure is told to the chat.
 */
class SendBooksFile implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $updateId, public BooksFile $books)
    {
        $this->onQueue('default');
    }

    public function handle(TelegramClient $telegram, TelegramOperatorAccess $access): void
    {
        $asked = TelegramUpdate::query()->find($this->updateId);
        // Whoever asked may still talk to the bot when the file is ready: the books leave the shop with it.
        if ($asked === null || blank($asked->chat_id) || ! $access->allows($asked->telegram_user_id)) {
            return;
        }
        // The file goes under its own name, so a folder of its own keeps two requests apart.
        $folder = storage_path('app/books/'.Str::uuid());
        try {
            File::ensureDirectoryExists($folder);
            $path = $folder.'/'.$this->books->name();
            $out = fopen($path, 'wb');
            $rows = $this->books->write($out);
            fclose($out);
            $telegram->sendDocumentFile((string) $asked->chat_id, $path, $this->caption($rows));
        } catch (Throwable $exception) {
            report($exception);
            $telegram->sendMessage((string) $asked->chat_id, 'Файл «'.$this->books->name().'» отправить не удалось: '
                .mb_substr($exception->getMessage(), 0, 300).' Его можно попросить ещё раз.');
        } finally {
            File::deleteDirectory($folder);
        }
    }

    /** What the file holds: what it lists, for which days and by which day, and how many rows. */
    private function caption(int $rows): string
    {
        $what = match (true) {
            $this->books->book === BooksFile::SALES => 'Продажи',
            $this->books->status === StockUnit::IN_STOCK => 'Склад: штуки в наличии',
            $this->books->status === StockUnit::SOLD => 'Склад: проданные штуки',
            $this->books->status === StockUnit::WRITTEN_OFF => 'Склад: списанные штуки',
            default => 'Склад: все штуки, и ушедшие тоже',
        };
        $days = implode(' ', array_filter([
            $this->books->from === null ? null : 'с '.$this->books->from->format('d.m.Y'),
            $this->books->until === null ? null : 'по '.$this->books->until->format('d.m.Y'),
        ]));
        $event = $this->books->book === BooksFile::SALES ? '' : ['sold' => 'проданы ', 'written_off' => 'списаны ', 'came' => 'пришли '][$this->books->event()];

        return $what.($days === '' ? '' : ', '.$event.$days).'. Строк: '.$rows.'.';
    }
}
