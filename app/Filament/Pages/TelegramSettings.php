<?php

namespace App\Filament\Pages;

use App\Filament\Clusters\Settings;
use App\Filament\Pages\LocalizedPage as Page;
use App\Models\AppSetting;
use App\Services\Telegram\TelegramBotToken;
use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramWebhookManager;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use Throwable;

class TelegramSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationLabel = 'Telegram';

    protected static ?string $title = 'Telegram webhook';

    protected static ?string $cluster = Settings::class;

    protected static ?int $navigationSort = 2;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public function mount(TelegramWebhookManager $manager): void
    {
        // The token is never filled in: once saved it is not sent to a browser again.
        $this->form->fill([
            'proxy_url' => $manager->configuredProxyUrl(),
            'allowed_user_ids' => AppSetting::valueFor(AppSetting::TELEGRAM_ALLOWED_USER_IDS)
                ?? implode("\n", config('services.telegram.allowed_user_ids', [])),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('clearBotToken')
                ->label(__('Сбросить токен на .env'))
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn (TelegramBotToken $tokens): bool => $tokens->hasStored())
                ->requiresConfirmation()
                ->modalHeading(__('Удалить сохранённый токен бота?'))
                ->modalDescription(__('Бот возьмёт TELEGRAM_BOT_TOKEN из .env на сервере. Если там пусто, бот перестанет получать и отправлять сообщения.'))
                ->action(fn (TelegramBotToken $tokens) => $this->clearBotToken($tokens)),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->dense()
            ->components([Section::make(__('Подключение и доступ'))->schema([
                TextInput::make('bot_token')
                    ->label(__('Токен бота'))
                    ->password()
                    ->revealable()
                    ->autocomplete('new-password')
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->placeholder('123456789:AA...')
                    ->rules(['regex:/^\s*\d+:[A-Za-z0-9_-]{30,}\s*$/'])
                    ->validationMessages(['regex' => __('Это не похоже на токен бота: он выглядит как 123456789:AA… — число, двоеточие и длинная строка из букв и цифр.')])
                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: __('Токен выдаёт @BotFather в Telegram. Он хранится в базе в зашифрованном виде и заменяет TELEGRAM_BOT_TOKEN из .env. При сохранении Telegram проверяет токен; вебхук при этом не меняется.'))
                    ->helperText(fn (TelegramBotToken $tokens): string => match (true) {
                        $tokens->hasStored() => __('Сейчас используется токен, сохранённый здесь. Пустое поле при сохранении его не меняет.'),
                        filled(config('services.telegram.bot_token')) => __('Сейчас используется TELEGRAM_BOT_TOKEN из .env.'),
                        default => __('Токен не задан: бот не получает и не отправляет сообщения.'),
                    }),
                TextInput::make('proxy_url')
                    ->label(__('Публичный proxy URL'))
                    ->placeholder('https://example.ngrok-free.app')
                    ->helperText(__('Можно указать базовый URL или полный /api/telegram/webhook.'))
                    ->url()
                    ->rules(['starts_with:https://'])
                    ->required()
                    ->live(onBlur: true)
                    ->suffixAction(
                        Action::make('setWebhook')
                            ->label(__('Установить webhook'))
                            ->icon('heroicon-m-link')
                            ->button()
                            ->action('setWebhook'),
                    ),
                Textarea::make('allowed_user_ids')
                    ->label(__('Разрешённые Telegram ID'))
                    ->placeholder("123456789\n987654321")
                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: __('По одному ID на строку (или через запятую). Пусто — никто не сможет писать боту.'))
                    ->rows(4),
            ])])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('telegram-settings-form')
                ->livewireSubmitHandler('save')
                ->footer([Actions::make([
                    Action::make('saveSettings')->label(__('Сохранить настройки'))->icon('heroicon-m-check')->submit('save'),
                ])]),
        ]);
    }

    public function save(TelegramClient $telegram, TelegramBotToken $tokens): void
    {
        $data = $this->form->getState();
        $token = trim((string) ($data['bot_token'] ?? ''));
        $check = $token !== '' ? $telegram->checkToken($token) : null;

        // A token Telegram refuses would leave the bot deaf with nothing saying why, so it is
        // not saved; a Telegram that cannot be reached says nothing about the token, so it is.
        if (($check['state'] ?? null) === 'refused') {
            throw ValidationException::withMessages([
                'data.bot_token' => __('Telegram не принял этот токен: :reason. Ничего не сохранено.', ['reason' => $check['reason']]),
            ]);
        }

        AppSetting::put(AppSetting::TELEGRAM_PROXY_URL, rtrim(trim($data['proxy_url']), '/'));
        AppSetting::put(AppSetting::TELEGRAM_ALLOWED_USER_IDS, $this->normalizedUserIds($data['allowed_user_ids'] ?? ''));

        $notification = Notification::make()->title(__('Настройки сохранены'))->success();

        if ($check !== null) {
            $tokens->save($token);
            $this->data['bot_token'] = null;
            $this->restartQueue();

            if ($check['state'] === 'accepted') {
                $notification->body(__('Токен принят: это бот @:username.', ['username' => $check['username']]));
            } else {
                $notification = Notification::make()
                    ->title(__('Токен сохранён, но не проверен'))
                    ->body(__('Telegram не ответил: :reason', ['reason' => $check['reason']]))
                    ->warning()
                    ->persistent();
            }
        }

        $notification->send();
    }

    public function clearBotToken(TelegramBotToken $tokens): void
    {
        $tokens->save(null);
        $this->restartQueue();

        Notification::make()
            ->title(__('Токен сброшен на .env'))
            ->success()
            ->send();

        // The token this request started with is still in its config; a fresh page says
        // truthfully what is in use now.
        $this->redirect(static::getUrl());
    }

    /** Queue workers read the token once, when they start; a restart lets them take the new one after their current job. */
    private function restartQueue(): void
    {
        try {
            Artisan::call('queue:restart');
        } catch (Throwable) {
            // Saved already; a worker started later reads it.
        }
    }

    private function normalizedUserIds(string $raw): string
    {
        return implode("\n", array_values(array_filter(array_map('trim', preg_split('/[,\n]+/', $raw) ?: []))));
    }

    public function setWebhook(TelegramWebhookManager $manager): void
    {
        $data = $this->form->getState();
        $proxyUrl = rtrim(trim($data['proxy_url']), '/');
        AppSetting::put(AppSetting::TELEGRAM_PROXY_URL, $proxyUrl);

        try {
            $webhookUrl = $manager->register($proxyUrl);

            Notification::make()
                ->title(__('Telegram webhook установлен'))
                ->body($webhookUrl)
                ->success()
                ->send();
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->title(__('Не удалось установить webhook'))
                ->body($exception->getMessage())
                ->danger()
                ->persistent()
                ->send();
        }
    }
}
