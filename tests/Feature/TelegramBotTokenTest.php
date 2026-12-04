<?php

namespace Tests\Feature;

use App\Filament\Pages\TelegramSettings;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\BotHealth;
use App\Services\Telegram\TelegramBotToken;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-04: the bot's token is entered in Settings → Telegram, like the AI keys -
 * checked with Telegram before it is kept, stored encrypted, never shown back, and winning over
 * TELEGRAM_BOT_TOKEN from .env. Telegram's answers are faked.
 */
class TelegramBotTokenTest extends TestCase
{
    use RefreshDatabase;

    // Shaped like a token, but with a bot number too short to be anybody's.
    private const string TOKEN = '1234567:AAtest-token-not-real-000000000000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
    }

    public function test_a_token_telegram_accepts_is_kept_encrypted_never_shown_and_wins_over_the_environment(): void
    {
        config(['services.telegram.bot_token' => 'env-token-not-real']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['id' => 1234567, 'is_bot' => true, 'username' => 'shop_test_bot']])]);

        Livewire::test(TelegramSettings::class)
            ->assertSee('Сейчас используется TELEGRAM_BOT_TOKEN из .env.')
            ->fillForm(['bot_token' => ' '.self::TOKEN.' ', 'proxy_url' => 'https://example.com'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('data.bot_token', null)
            ->assertNotified(Notification::make()
                ->title('Настройки сохранены')
                ->body('Токен принят: это бот @shop_test_bot.')
                ->success());

        // Asked with the token typed, not the one in use, and only asked: the webhook stays where it is.
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://api.telegram.org/bot'.self::TOKEN.'/getMe');

        $stored = (string) AppSetting::valueFor(AppSetting::TELEGRAM_BOT_TOKEN);
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString(self::TOKEN, $stored);

        $tokens = app(TelegramBotToken::class);
        $this->assertSame(self::TOKEN, $tokens->stored());
        $tokens->apply();
        $this->assertSame(self::TOKEN, config('services.telegram.bot_token'));

        Livewire::test(TelegramSettings::class)
            ->assertSet('data.bot_token', null)
            ->assertDontSee(self::TOKEN)
            ->assertSee('Сейчас используется токен, сохранённый здесь.');
    }

    public function test_a_token_telegram_refuses_or_that_is_not_a_token_is_not_saved_and_the_field_says_why(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized'], 401)]);

        // A pasted address or a word in front is caught before anything is sent.
        Livewire::test(TelegramSettings::class)
            ->fillForm(['bot_token' => 'bot'.self::TOKEN, 'proxy_url' => 'https://example.com'])
            ->call('save')
            ->assertHasFormErrors(['bot_token' => 'regex']);
        Http::assertNothingSent();

        $page = Livewire::test(TelegramSettings::class)
            ->fillForm(['bot_token' => self::TOKEN, 'proxy_url' => 'https://example.com'])
            ->call('save')
            ->assertHasFormErrors(['bot_token']);

        $this->assertStringContainsString('Unauthorized', (string) $page->errors()->first('data.bot_token'));
        $this->assertNull(app(TelegramBotToken::class)->stored());
        $this->assertNull(AppSetting::valueFor(AppSetting::TELEGRAM_PROXY_URL), 'nothing of the form is saved');
    }

    public function test_a_token_is_kept_when_telegram_cannot_be_reached_and_the_page_says_it_was_not_checked(): void
    {
        Sleep::fake();
        Http::fake(['api.telegram.org/*' => Http::failedConnection()]);

        Livewire::test(TelegramSettings::class)
            ->fillForm(['bot_token' => self::TOKEN, 'proxy_url' => 'https://example.com'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Токен сохранён, но не проверен');

        $this->assertSame(self::TOKEN, app(TelegramBotToken::class)->stored());
    }

    public function test_an_empty_field_keeps_the_saved_token_and_the_reset_returns_to_the_environment(): void
    {
        app(TelegramBotToken::class)->save(self::TOKEN);
        Http::fake();

        Livewire::test(TelegramSettings::class)
            ->assertActionVisible('clearBotToken')
            ->fillForm(['proxy_url' => 'https://example.com'])
            ->call('save')
            ->assertHasNoFormErrors();
        Http::assertNothingSent();
        $this->assertSame(self::TOKEN, app(TelegramBotToken::class)->stored());

        Livewire::test(TelegramSettings::class)
            ->callAction('clearBotToken')
            ->assertRedirect();
        $this->assertNull(app(TelegramBotToken::class)->stored());

        Livewire::test(TelegramSettings::class)->assertActionHidden('clearBotToken');
    }

    public function test_without_any_token_the_page_and_the_bot_status_say_where_to_enter_it(): void
    {
        config(['services.telegram.bot_token' => '']);
        Http::fake();

        Livewire::test(TelegramSettings::class)
            ->assertSee('Токен не задан: бот не получает и не отправляет сообщения.');

        $webhook = collect(app(BotHealth::class)->checks())->firstWhere('key', 'webhook');
        $this->assertSame('down', $webhook['state']);
        $this->assertStringContainsString('«Настройки → Telegram»', $webhook['hint']);
    }
}
