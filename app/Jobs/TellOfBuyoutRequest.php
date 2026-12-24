<?php

namespace App\Jobs;

use App\Filament\Resources\BuyoutRequests\BuyoutRequestResource;
use App\Models\AppSetting;
use App\Models\BuyoutRequest;
use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramOperatorAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One message to every operator about a new buyout request (decision of 2026-12-23): what is offered and where to open it.
 * Who offers it stays in the admin: no name, phone or mail goes to the chat. Told once Telegram took it for at least one
 * operator, as the watch over the server's power counts it; until then the queue tries again.
 */
class TellOfBuyoutRequest implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 300, 1800, 7200];

    public function __construct(public int $requestId)
    {
        $this->onQueue('default');
    }

    public function handle(TelegramClient $telegram, TelegramOperatorAccess $operators): void
    {
        $request = BuyoutRequest::query()->find($this->requestId);
        if ($request === null) {
            return;
        }
        $text = $this->text($request);
        $sent = false;
        $failure = null;
        foreach ($operators->ids() as $chatId) {
            try {
                $telegram->sendMessage($chatId, $text);
                $sent = true;
            } catch (Throwable $exception) {
                $failure = $exception;
            }
        }
        if (! $sent && $failure !== null) {
            throw $failure;
        }
    }

    protected function text(BuyoutRequest $request): string
    {
        $kinds = ['notebook' => 'ноутбук', 'phone' => 'телефон', 'tablet' => 'планшет', 'computer' => 'компьютер', 'monitor' => 'монитор',
            'component' => 'комплектующие', 'other' => 'другое'];
        $conditions = ['works' => 'работает', 'defects' => 'работает с дефектами', 'broken' => 'не работает'];
        $ages = ['under_1' => 'меньше года', '1_3' => '1–3 года', '3_5' => '3–5 лет', 'over_5' => 'больше 5 лет', 'unknown' => 'человек не знает'];
        $extras = ['charger' => 'зарядка', 'box' => 'коробка', 'receipt' => 'чек'];
        $accounts = ['yes' => 'вышел, блокировки нет', 'no' => 'не вышел', 'unknown' => 'не знает, вышел ли'];
        // Only the marks of the form are told: the free line of parameters is read in the admin, beside the description.
        $details = (array) $request->details;
        $ticked = array_intersect_key($extras, array_flip((array) ($details['extras'] ?? [])));

        return implode("\n", array_filter([
            '📥 Заявка на выкуп '.$request->number,
            $request->model.' ('.($kinds[$request->kind] ?? $request->kind).')',
            'Состояние: '.($conditions[$request->condition] ?? $request->condition),
            $request->quantity > 1 ? 'Количество: '.$request->quantity.' шт.' : null,
            isset($ages[$details['age'] ?? '']) ? 'Возраст: '.$ages[$details['age']] : null,
            $ticked === [] ? null : 'В комплекте: '.implode(', ', $ticked),
            isset($accounts[$details['accounts'] ?? '']) ? 'Аккаунты: '.$accounts[$details['accounts']] : null,
            'Хочет получить: '.($request->price === null ? 'не указано' : number_format($request->price, 0, ',', ' ').' Kč'),
            'Передача: '.($request->handover === BuyoutRequest::PERSON ? 'привезёт лично' : 'почтой'),
            $request->city === null ? null : 'Город: '.$request->city,
            ($photos = count($request->photoNames())) === 0 ? null : 'Фото: '.$photos,
            self::inTheAdmin($request),
        ]));
    }

    protected static function inTheAdmin(BuyoutRequest $request): string
    {
        return (AppSetting::publicAddress() ?? rtrim((string) config('app.url'), '/'))
            .BuyoutRequestResource::getUrl('view', ['record' => $request->id], isAbsolute: false, panel: 'admin');
    }
}
