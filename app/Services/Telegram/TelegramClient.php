<?php

namespace App\Services\Telegram;

use App\Models\AiOperation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class TelegramClient
{
    /** Telegram's limits, in characters: a message's text, a photo's or album's caption, the answer to a button. */
    public const int TEXT_LIMIT = 4096;

    public const int CAPTION_LIMIT = 1024;

    public const int CALLBACK_ANSWER_LIMIT = 200;

    public function sendMessage(
        string $chatId,
        string $text,
        ?array $replyMarkup = null,
        bool $silent = false,
        ?string $parseMode = null,
    ): array {
        $payload = [
            'chat_id' => $chatId,
            'text' => mb_substr($text, 0, self::TEXT_LIMIT),
            'disable_web_page_preview' => true,
        ];
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }
        if ($silent) {
            $payload['disable_notification'] = true;
        }
        if ($parseMode !== null) {
            $payload['parse_mode'] = $parseMode;
        }

        return $this->post('sendMessage', $payload);
    }

    public function editMessageText(
        int|string $chatId,
        int $messageId,
        string $text,
        ?string $parseMode = null,
        ?array $replyMarkup = null,
    ): array {
        $payload = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => mb_substr($text, 0, self::TEXT_LIMIT),
            'disable_web_page_preview' => true,
        ];
        if ($parseMode !== null) {
            $payload['parse_mode'] = $parseMode;
        }
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        return $this->post('editMessageText', $payload);
    }

    public function editMessageCaption(int|string $chatId, int $messageId, string $caption): array
    {
        return $this->post('editMessageCaption', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'caption' => mb_substr($caption, 0, self::CAPTION_LIMIT),
        ]);
    }

    public function sendPhoto(string $chatId, string $photoUrl, ?string $caption = null, ?array $replyMarkup = null): array
    {
        $payload = ['chat_id' => $chatId, 'photo' => $photoUrl];
        if ($caption !== null) {
            $payload['caption'] = mb_substr($caption, 0, self::CAPTION_LIMIT);
        }
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        return $this->post('sendPhoto', $payload);
    }

    /**
     * Only stops the spinner on the pressed button. Telegram refuses the
     * answer once the press is older than a few seconds - a webhook delivered
     * late after a restart or a slow tunnel - and that refusal used to throw
     * out of the webhook before the pressed action ever ran.
     */
    public function answerCallbackQuery(string $callbackQueryId, string $text): array
    {
        try {
            return $this->post('answerCallbackQuery', [
                'callback_query_id' => $callbackQueryId,
                'text' => mb_substr($text, 0, self::CALLBACK_ANSWER_LIMIT),
            ]);
        } catch (RuntimeException $exception) {
            report($exception);

            return ['ok' => false, 'description' => $exception->getMessage()];
        }
    }

    public function sendPhotoFile(string $chatId, string $path, ?string $caption = null, ?array $replyMarkup = null): array
    {
        return TelegramWebhookDelivery::send('sendPhotoFile', compact('chatId', 'path', 'caption', 'replyMarkup'),
            fn (): array => $this->deliverPhotoFile($chatId, $path, $caption, $replyMarkup));
    }

    /** A local file as a Telegram document (the diagnostic report), as it is, no image preparation. */
    public function sendDocumentFile(string $chatId, string $path, ?string $caption = null): array
    {
        return TelegramWebhookDelivery::send('sendDocumentFile', compact('chatId', 'path', 'caption'), function () use ($chatId, $path, $caption): array {
            if (! is_file($path) || ! is_readable($path)) {
                throw new RuntimeException('Local Telegram document is not readable.');
            }
            $token = (string) config('services.telegram.bot_token');
            $handle = fopen($path, 'rb');
            if ($handle === false) {
                throw new RuntimeException("Could not open Telegram document: {$path}");
            }
            try {
                return $this->multipartRequest()->attach('document', $handle, basename($path))
                    ->post('sendDocument', ['chat_id' => $chatId, 'caption' => mb_substr((string) $caption, 0, self::CAPTION_LIMIT)])->throw()->json();
            } catch (Throwable $exception) {
                throw new RuntimeException($token === '' ? $exception->getMessage() : str_replace($token, '[redacted]', $exception->getMessage()), (int) $exception->getCode());
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
        });
    }

    private function deliverPhotoFile(string $chatId, string $path, ?string $caption, ?array $replyMarkup): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Local Telegram photo is not readable.');
        }

        $token = (string) config('services.telegram.bot_token');
        if ($token === '') {
            throw new RuntimeException('TELEGRAM_BOT_TOKEN is not configured.');
        }

        $payload = [
            'chat_id' => $chatId,
            'caption' => mb_substr((string) $caption, 0, self::CAPTION_LIMIT),
        ];

        if ($replyMarkup !== null) {
            $payload['reply_markup'] = json_encode($replyMarkup, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        [$preparedPath, $temporary] = $this->preparePhotoPath($path);
        $handle = null;

        try {
            $handle = fopen($preparedPath, 'rb');

            if ($handle === false) {
                throw new RuntimeException("Could not open Telegram photo file: {$preparedPath}");
            }

            return $this->multipartRequest()->attach('photo', $handle, basename($preparedPath))
                ->post('sendPhoto', $payload)->throw()->json();
        } catch (Throwable $exception) {
            throw new RuntimeException(str_replace($token, '[redacted]', $exception->getMessage()), (int) $exception->getCode());
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }

            if ($temporary) {
                @unlink($preparedPath);
            }
        }
    }

    /** @param array<int, string> $paths */
    public function sendMediaGroupFiles(string $chatId, array $paths, ?string $caption = null): array
    {
        return TelegramWebhookDelivery::send('sendMediaGroupFiles', compact('chatId', 'paths', 'caption'),
            fn (): array => $this->deliverMediaGroupFiles($chatId, $paths, $caption));
    }

    private function deliverMediaGroupFiles(string $chatId, array $paths, ?string $caption): array
    {
        $paths = array_values(array_filter($paths, fn (string $path): bool => is_file($path) && is_readable($path)));

        if ($paths === []) {
            throw new RuntimeException('Local Telegram media files are not readable.');
        }

        if (count($paths) === 1) {
            return [$this->deliverPhotoFile($chatId, $paths[0], $caption, null)];
        }

        $paths = array_slice($paths, 0, 10);
        $request = $this->multipartRequest();
        $media = [];
        $handles = [];
        $temporaryPaths = [];

        try {
            foreach ($paths as $index => $path) {
                [$preparedPath, $temporary] = $this->preparePhotoPath($path);
                $name = "photo{$index}";
                $handle = fopen($preparedPath, 'rb');

                if ($handle === false) {
                    throw new RuntimeException("Could not open Telegram media file: {$preparedPath}");
                }

                if ($temporary) {
                    $temporaryPaths[] = $preparedPath;
                }

                $handles[] = $handle;
                $request = $request->attach($name, $handle, basename($preparedPath));
                $item = ['type' => 'photo', 'media' => "attach://{$name}"];

                if ($index === 0 && $caption !== null) {
                    $item['caption'] = mb_substr($caption, 0, self::CAPTION_LIMIT);
                }

                $media[] = $item;
            }

            return $request->post('sendMediaGroup', [
                'chat_id' => $chatId,
                'media' => json_encode($media, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ])->throw()->json();
        } catch (Throwable $exception) {
            $token = (string) config('services.telegram.bot_token');
            throw new RuntimeException(str_replace($token, '[redacted]', $exception->getMessage()), (int) $exception->getCode());
        } finally {
            foreach ($handles as $handle) {
                fclose($handle);
            }

            foreach ($temporaryPaths as $temporaryPath) {
                @unlink($temporaryPath);
            }
        }
    }

    /** @return array{0: string, 1: bool} */
    private function preparePhotoPath(string $path): array
    {
        $imageInfo = @getimagesize($path);

        if (($imageInfo['mime'] ?? null) !== 'image/webp') {
            return [$path, false];
        }

        $source = @imagecreatefromwebp($path);

        if (! $source instanceof \GdImage) {
            return [$path, false];
        }

        $canvas = imagecreatetruecolor(imagesx($source), imagesy($source));

        if (! $canvas instanceof \GdImage) {
            imagedestroy($source);

            return [$path, false];
        }

        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $white);
        imagecopy($canvas, $source, 0, 0, 0, 0, imagesx($source), imagesy($source));
        imagedestroy($source);

        $temporaryBase = tempnam(sys_get_temp_dir(), 'ningredy-tg-');

        if ($temporaryBase === false) {
            imagedestroy($canvas);

            return [$path, false];
        }

        $temporaryPath = $temporaryBase.'.jpg';
        @unlink($temporaryBase);
        $written = imagejpeg($canvas, $temporaryPath, 92);
        imagedestroy($canvas);

        if (! $written) {
            @unlink($temporaryPath);

            return [$path, false];
        }

        return [$temporaryPath, true];
    }

    public function getFile(string $fileId): array
    {
        return $this->post('getFile', ['file_id' => $fileId]);
    }

    public function downloadFile(string $filePath): string
    {
        $token = (string) config('services.telegram.bot_token');
        if ($token === '') {
            throw new RuntimeException('TELEGRAM_BOT_TOKEN is not configured.');
        }

        try {
            return Http::timeout(30)->connectTimeout(5)->retry(2, $this->retryDelay(...), $this->retryable(...))
                ->get("https://api.telegram.org/file/bot{$token}/{$filePath}")->throw()->body();
        } catch (Throwable $exception) {
            throw new RuntimeException(str_replace($token, '[redacted]', $exception->getMessage()), (int) $exception->getCode());
        }
    }

    public function removeInlineKeyboard(string $chatId, int $messageId): array
    {
        return $this->post('editMessageReplyMarkup', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'reply_markup' => ['inline_keyboard' => []],
        ]);
    }

    /** @param array<int, int> $messageIds */
    public function deleteMessages(int|string $chatId, array $messageIds): array
    {
        $messageIds = array_values(array_unique(array_filter(
            array_map('intval', $messageIds),
            fn (int $messageId): bool => $messageId > 0,
        )));

        if ($messageIds === []) {
            return ['ok' => true, 'result' => true];
        }

        return $this->post('deleteMessages', [
            'chat_id' => $chatId,
            'message_ids' => array_slice($messageIds, 0, 100),
        ]);
    }

    public function setCommands(): array
    {
        return $this->post('setMyCommands', [
            'commands' => [
                ['command' => 'start', 'description' => 'Открыть панель'],
                ['command' => 'find', 'description' => 'Найти товар'],
                ['command' => 'catalog', 'description' => 'Каталог и поиск в нём'],
                ['command' => 'add', 'description' => 'Загрузить свой товар'],
                ['command' => 'drafts', 'description' => 'Показать черновики'],
                ['command' => 'draft', 'description' => 'Открыть черновик по номеру'],
                ['command' => 'audit', 'description' => 'Аудит характеристик'],
                ['command' => 'cancel', 'description' => 'Отменить ожидаемый ввод'],
                ['command' => 'status', 'description' => 'Статус сервера'],
                ['command' => 'url', 'description' => 'Текущий адрес сайта'],
                ['command' => 'errors', 'description' => 'Последние ошибки'],
                ['command' => 'new', 'description' => 'Очистить контекст'],
                ['command' => 'reset', 'description' => 'Отменить зависшие запросы'],
                ['command' => 'report', 'description' => 'Отчёт для разработчика файлом'],
                ['command' => 'help', 'description' => 'Помощь'],
            ],
        ]);
    }

    /**
     * What Telegram itself believes about our webhook: the address it is
     * delivering to, how many updates are queued because we did not answer, and
     * the last delivery error with its timestamp. It is the only way to tell
     * "the bot is running" from "the bot is running and Telegram can reach it",
     * and those look identical from inside the machine.
     */
    public function webhookInfo(): array
    {
        return $this->post('getWebhookInfo', [])['result'] ?? [];
    }

    /**
     * Which bot a token opens, asked with that token rather than the configured one, so a
     * token is checked before it is saved. getMe is the method Telegram's Bot API names for
     * testing a token; it changes nothing, the webhook included.
     *
     * @return array{state: 'accepted', username: string}|array{state: 'refused'|'unreachable', reason: string}
     */
    public function checkToken(string $token): array
    {
        try {
            $answer = $this->request($token)->get('getMe')->json();

            return ['state' => 'accepted', 'username' => (string) ($answer['result']['username'] ?? '')];
        } catch (RequestException $exception) {
            // Telegram answered and said no: 401 for a revoked or mistyped token, 404 for
            // something that is not a token at all. A 5xx is Telegram's trouble, not the token's.
            if ($exception->response->clientError()) {
                return ['state' => 'refused', 'reason' => (string) ($exception->response->json('description') ?: $exception->response->status())];
            }

            return ['state' => 'unreachable', 'reason' => str_replace($token, '[redacted]', $exception->getMessage())];
        } catch (Throwable $exception) {
            return ['state' => 'unreachable', 'reason' => str_replace($token, '[redacted]', $exception->getMessage())];
        }
    }

    public function setWebhook(string $url, bool $dropPendingUpdates = false): array
    {
        $configuredSecret = (string) config('services.telegram.webhook_secret');
        if ($configuredSecret === '') {
            throw new RuntimeException('TELEGRAM_WEBHOOK_SECRET is not configured.');
        }
        $secret = preg_match('/^[A-Za-z0-9_-]{1,256}$/D', $configuredSecret) === 1
            ? $configuredSecret
            : hash('sha256', $configuredSecret);

        return $this->post('setWebhook', [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => ['message', 'callback_query'],
            'drop_pending_updates' => $dropPendingUpdates,
        ]);
    }

    private function post(string $method, array $payload): array
    {
        try {
            return TelegramWebhookDelivery::send($method, $payload,
                fn (): array => $this->request()->post($method, $payload)->throw()->json());
        } catch (Throwable $exception) {
            $token = (string) config('services.telegram.bot_token');
            $message = $token === '' ? $exception->getMessage() : str_replace($token, '[redacted]', $exception->getMessage());
            throw new RuntimeException($message, (int) $exception->getCode());
        }
    }

    public function retryWebhookDeliveries(int $updateId): void
    {
        foreach (AiOperation::query()->where('telegram_update_id', $updateId)
            ->where('action', 'telegram_webhook_delivery')->whereIn('status', ['running', 'failed'])->orderBy('id')->get() as $receipt) {
            $method = $receipt->payload['method'];
            $body = $receipt->payload['body'];
            match ($method) {
                'sendPhotoFile' => $this->sendPhotoFile(...$body),
                'sendMediaGroupFiles' => $this->sendMediaGroupFiles(...$body),
                default => $this->post($method, $body),
            };
        }
    }

    /**
     * Only a dropped connection, a Telegram-side failure or flood control can
     * succeed on a second try. A 400 such as "message is not modified" or "query
     * is too old" never will, and retrying it held every button press for another 1.2 s.
     */
    private function retryable(Throwable $exception): bool
    {
        return $exception instanceof ConnectionException
            || ($exception instanceof RequestException
                && ($exception->response->serverError() || $exception->response->status() === 429));
    }

    /** Flood control names its own wait; a short one is honoured, a long one fails fast. */
    private function retryDelay(int $attempt, Throwable $exception): int
    {
        $wait = $exception instanceof RequestException
            ? (int) $exception->response->json('parameters.retry_after', 0)
            : 0;

        return $wait > 0 ? min($wait, 5) * 1000 : 1200;
    }

    private function request(?string $token = null): PendingRequest
    {
        $token ??= (string) config('services.telegram.bot_token');
        if ($token === '') {
            throw new RuntimeException('TELEGRAM_BOT_TOKEN is not configured.');
        }
        $request = Http::baseUrl("https://api.telegram.org/bot{$token}")
            ->asJson()->acceptJson()->timeout(15)->connectTimeout(5)->retry(2, $this->retryDelay(...), $this->retryable(...));
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            $request->withOptions(['curl' => [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA]]);
        }

        return $request;
    }

    private function multipartRequest(): PendingRequest
    {
        $token = (string) config('services.telegram.bot_token');

        if ($token === '') {
            throw new RuntimeException('TELEGRAM_BOT_TOKEN is not configured.');
        }

        $request = Http::baseUrl('https://api.telegram.org/bot'.$token)
            ->acceptJson()->timeout(30)->connectTimeout(5)->retry(2, $this->retryDelay(...), $this->retryable(...));

        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            $request->withOptions(['curl' => [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA]]);
        }

        return $request;
    }
}
