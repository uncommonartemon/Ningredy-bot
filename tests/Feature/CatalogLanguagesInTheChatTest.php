<?php

namespace Tests\Feature;

use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Tools\ManageCatalogSettings;
use App\Filament\Pages\CatalogLanguagesPage;
use App\Jobs\TranslateCatalogNames;
use App\Jobs\TranslateProductText;
use App\Models\AiOperation;
use App\Models\AppSetting;
use App\Models\AttributeGroup;
use App\Models\Category;
use App\Models\Product;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\CatalogPortion;
use App\Services\Products\CatalogLocales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Tools\Request;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-22: the shop's languages are shown and set from the chat as on the admin's page, by the same rule of
 * what can be chosen together, and what lacks a translation is counted and asked for by the same start as the page's button.
 */
class CatalogLanguagesInTheChatTest extends TestCase
{
    use RefreshDatabase;

    private int $updates = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_the_chat_shows_the_languages_and_how_much_lacks_one(): void
    {
        $this->product('Translated', ['cs' => ['title' => 'Přeloženo', 'description' => 'Popis.'], 'uk' => ['title' => 'Перекладено', 'description' => 'Опис.']]);
        $this->product('Not translated');
        $this->group('Cooling', ['en' => 'Cooling', 'cs' => 'Chlazení']);

        $shown = $this->ask(['action' => 'show']);

        $this->assertTrue($shown['ok']);
        $this->assertSame(['translations' => ['cs', 'uk'], 'storefront' => ['cs', 'uk'], 'main' => 'cs', 'telegram_card' => 'uk'], $shown['languages']);
        $this->assertSame(['products' => 1, 'names' => 1], $shown['without_translation']);
        $this->assertStringContainsString('paid work', $shown['note']);
        $this->assertSame(CatalogPortion::DEFAULT, $shown['portion']);
        // Reading starts nothing and leaves no record of a change.
        Queue::assertNothingPushed();
        $this->assertSame(0, AiOperation::query()->count());
    }

    public function test_only_what_was_named_changes_and_a_language_of_the_site_is_translated_into(): void
    {
        CatalogLocales::save(['cs'], ['cs'], 'cs');
        $this->product('Laptop', ['cs' => ['title' => 'Notebook', 'description' => 'Popis.']]);

        $message = $this->message();
        $set = $this->ask(['action' => 'set', 'storefront' => ['en', 'uk', 'cs']], $message);

        $this->assertTrue($set['ok']);
        $this->assertSame(['translations' => ['cs'], 'storefront' => ['cs'], 'main' => 'cs', 'telegram_card' => 'cs'], $set['languages_before']);
        // Ukrainian is made because the site is offered in it; the card stays in the language it was in.
        $this->assertSame(['translations' => ['cs', 'uk'], 'storefront' => ['cs', 'uk', 'en'], 'main' => 'cs', 'telegram_card' => 'cs'], $set['languages']);
        // The schedule makes the new translations by itself, and the person is told so and what it is.
        $this->assertSame(1, $set['without_translation']['products']);
        $this->assertStringContainsString('by itself', $set['note']);
        Queue::assertNothingPushed();

        $card = $this->ask(['action' => 'set', 'translations' => ['cs', 'uk', 'ru'], 'telegram_card' => 'ru', 'portion' => 12]);
        $this->assertSame([['cs', 'uk', 'ru'], ['cs', 'uk', 'en'], 'ru', 12],
            [$card['languages']['translations'], $card['languages']['storefront'], $card['languages']['telegram_card'], $card['portion']]);
        $this->assertSame(['cs', 'uk', 'ru'], array_keys(CatalogLocales::contentTranslations()));
        $this->assertSame('ru', CatalogLocales::telegramCardLocale());

        // The first message handled once more is answered with what it did, not with what stands now.
        $this->assertSame($set, $this->ask(['action' => 'set', 'storefront' => ['en', 'uk', 'cs']], $message));
        $this->assertSame('ru', CatalogLocales::telegramCardLocale());
    }

    public function test_a_choice_that_contradicts_another_is_refused_and_changes_nothing(): void
    {
        CatalogLocales::save(['cs', 'uk', 'ru'], ['cs', 'uk'], 'ru');
        $before = AppSetting::query()->orderBy('key')->pluck('value', 'key')->all();
        $refused = function (array $asked): array {
            $answer = $this->ask(['action' => 'set', 'portion' => 12, ...$asked]);
            $this->assertSame([false, false], [$answer['ok'], $answer['written']]);

            return array_map(fn (array $problem): array => [$problem['reason'], $problem['languages']], $answer['problems']);
        };

        // The cards are always translated into a language the site is offered in.
        $this->assertSame([['storefront_language_not_translated', ['uk']]], $refused(['translations' => ['cs', 'ru']]));
        $this->assertSame([['no_storefront_language', ['cs', 'uk', 'en']]], $refused(['storefront' => []]));
        // The card here is in Russian: Russian cannot be taken away without saying what the card is in instead.
        $this->assertSame([['card_language_not_made', ['ru']]], $refused(['translations' => ['cs', 'uk']]));
        $this->assertSame([['card_language_not_made', ['uk']]], $refused(['translations' => ['cs'], 'storefront' => ['cs'], 'telegram_card' => 'uk']));
        // The site has no texts of its own in Russian, whoever asks for it.
        $this->assertSame([['unknown_language', ['ru']]], $refused(['storefront' => ['cs', 'ru']]));

        $this->assertSame($before, AppSetting::query()->orderBy('key')->pluck('value', 'key')->all());
        $this->assertFalse($this->ask(['action' => 'set'])['ok']);

        // Named together, the same changes contradict nothing.
        $this->assertTrue($this->ask(['action' => 'set', 'translations' => ['cs'], 'storefront' => ['cs'], 'telegram_card' => 'en'])['ok']);
        $this->assertSame([['cs'], ['cs'], 'en'], [array_keys(CatalogLocales::contentTranslations()), CatalogLocales::storefrontLocales(), CatalogLocales::telegramCardLocale()]);
    }

    public function test_the_admins_form_does_not_save_what_the_chat_refuses(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));

        Livewire::test(CatalogLanguagesPage::class)->set('data.storefront', [])->call('save')->assertHasErrors(['data.storefront']);
        Livewire::test(CatalogLanguagesPage::class)->set('data.translations', ['cs', 'uk'])->set('data.telegram_card', 'ru')
            ->call('save')->assertHasErrors(['data.telegram_card']);
        $this->assertSame([['cs', 'uk'], 'uk'], [array_keys(CatalogLocales::contentTranslations()), CatalogLocales::telegramCardLocale()]);
    }

    public function test_missing_translations_are_counted_and_started_once_as_by_the_admins_button(): void
    {
        $this->product('Translated', ['cs' => ['title' => 'Přeloženo', 'description' => 'Popis.'], 'uk' => ['title' => 'Перекладено', 'description' => 'Опис.']]);
        $first = $this->product('First');
        $second = $this->product('Second');
        $this->group('Cooling', ['en' => 'Cooling', 'cs' => 'Chlazení']);

        $message = $this->message();
        $started = $this->ask(['action' => 'translate_missing'], $message);

        $this->assertSame([true, true, ['products' => 2, 'names' => 1]], [$started['ok'], $started['started'], $started['without_translation']]);
        $this->assertStringContainsString('paid work', $started['next']);
        Queue::assertPushed(TranslateProductText::class, 2);
        foreach ([$first, $second] as $product) {
            // Asked for by a person: not only what the schedule would ask about now.
            Queue::assertPushed(TranslateProductText::class, fn (TranslateProductText $job): bool => $job->productId === $product->id && ! $job->onlyIfDue);
        }
        Queue::assertPushed(TranslateCatalogNames::class, fn (TranslateCatalogNames $job): bool => $job->askAgain);

        // The message handled again pays for nothing a second time.
        $this->assertSame($started, $this->ask(['action' => 'translate_missing'], $message));
        Queue::assertPushed(TranslateProductText::class, 2);
        $this->assertDatabaseHas('ai_operations', ['tool' => 'ManageCatalogSettings', 'action' => 'translate_missing', 'status' => 'completed']);
    }

    public function test_with_every_translation_in_place_nothing_is_started(): void
    {
        $this->product('Translated', ['cs' => ['title' => 'Přeloženo', 'description' => 'Popis.'], 'uk' => ['title' => 'Перекладено', 'description' => 'Опис.']]);

        $answer = $this->ask(['action' => 'translate_missing']);

        $this->assertSame([true, false, ['products' => 0, 'names' => 0]], [$answer['ok'], $answer['started'], $answer['without_translation']]);
        $words = preg_replace('/\s+/', ' ', (string) (new ServerAssistantAgent($this->message()))->instructions());
        $this->assertStringContainsString('what a card is read in here - and «переведи недостающее» are ManageCatalogSettings', $words);
        $this->assertStringContainsString('nothing was started', $answer['next']);
        Queue::assertNothingPushed();
        $this->assertArrayNotHasKey('note', $this->ask(['action' => 'show']));
    }

    /** @param  array<string, string>  $names  the names it has; the ones it lacks are missing */
    private function group(string $name, array $names): void
    {
        AttributeGroup::query()->create(['name' => $name, 'translations' => $names]);
    }

    /** @param  array<string, array{title: string, description: string}>|null  $translations */
    private function product(string $title, ?array $translations = null): Product
    {
        return Product::query()->create(['category_id' => Category::query()->where('slug', 'laptops')->value('id'), 'title' => $title,
            'slug' => str($title)->slug()->toString(), 'description' => 'A laptop for work.', 'status' => 'published', 'is_active' => true,
            'translations' => $translations]);
    }

    private function message(): TelegramUpdate
    {
        return TelegramUpdate::query()->create(['update_id' => 99220 + ++$this->updates, 'telegram_user_id' => '12345', 'chat_id' => '12345',
            'text' => 'languages', 'payload' => [], 'status' => 'processing']);
    }

    /** @return array<string, mixed> */
    private function ask(array $arguments, ?TelegramUpdate $message = null): array
    {
        return json_decode((string) (new ManageCatalogSettings($message ?? $this->message()))->handle(new Request($arguments)), true);
    }
}
