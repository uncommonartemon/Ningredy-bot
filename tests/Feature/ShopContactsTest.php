<?php

namespace Tests\Feature;

use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Tools\ManageShopContacts;
use App\Filament\Pages\StorefrontShowcasePage;
use App\Models\AppSetting;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\ShopContacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use InvalidArgumentException;
use Laravel\Ai\Tools\Request as ToolRequest;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-11-29: the shop says how to reach it - in the admin («Настройки → Витрина») and
 * from the chat, through one setting - and the site shows what is filled. The storefront audit of
 * 2026-11-28 found a price on every product and no way to write or call anywhere.
 */
class ShopContactsTest extends TestCase
{
    use RefreshDatabase;

    public function test_nothing_is_shown_while_the_shop_has_set_nothing(): void
    {
        $this->assertNull(ShopContacts::forStorefront());

        $this->get('/catalog')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('shop', null));
    }

    public function test_each_field_is_kept_as_the_site_needs_it_and_the_ways_to_write_come_in_order(): void
    {
        ShopContacts::save([
            'phone' => ' +420  777 123 456 ', 'email' => 'Shop@Example.CZ', 'telegram' => 'https://t.me/ningredy_shop', 'whatsapp' => '+420 777 123 456',
            'address' => 'Vodičkova 12,  Praha 1', 'map_url' => 'https://maps.example/place',
            'hours' => [['days' => [1, 2, 3, 4, 5], 'from' => '10:00', 'to' => '18:00'], ['days' => [6], 'from' => '9:30', 'to' => '13:00']],
            'legal_name' => 'Ningredy s.r.o.', 'company_id' => '12345678', 'legal_note' => 'Zapsáno v obchodním rejstříku.',
        ]);

        $shop = ShopContacts::forStorefront();

        $this->assertSame([
            ['kind' => 'telegram', 'text' => '@ningredy_shop', 'href' => 'https://t.me/ningredy_shop'],
            ['kind' => 'whatsapp', 'text' => '+420777123456', 'href' => 'https://wa.me/420777123456'],
            ['kind' => 'phone', 'text' => '+420 777 123 456', 'href' => 'tel:+420777123456'],
            ['kind' => 'email', 'text' => 'shop@example.cz', 'href' => 'mailto:shop@example.cz'],
        ], $shop['channels']);
        $this->assertSame(['Vodičkova 12, Praha 1', 'https://maps.example/place'], [$shop['address'], $shop['map_url']]);
        $this->assertSame(['day' => 6, 'from' => '09:30', 'to' => '13:00'], $shop['hours'][5]);
        $this->assertCount(6, $shop['hours']);
        $this->assertSame(['name' => 'Ningredy s.r.o.', 'company_id' => '12345678', 'vat_id' => null, 'note' => 'Zapsáno v obchodním rejstříku.'], $shop['legal']);
        $this->get('/catalog')->assertInertia(fn (AssertableInertia $page) => $page->where('shop.channels.0.kind', 'telegram')->where('shop.hours.0.day', 1));
    }

    public function test_a_change_touches_only_its_fields_and_an_empty_value_clears_one(): void
    {
        ShopContacts::save(['phone' => '+420 777 123 456', 'telegram' => '@ningredy_shop', 'hours' => [['days' => [1], 'from' => '10:00', 'to' => '18:00']]]);

        ShopContacts::save(['telegram' => '', 'email' => 'shop@example.cz']);

        $contacts = ShopContacts::get();
        $this->assertSame(['+420 777 123 456', null, 'shop@example.cz'], [$contacts['phone'], $contacts['telegram'], $contacts['email']]);
        $this->assertSame([1], array_keys(ShopContacts::get()['hours']));
        ShopContacts::save(['phone' => '', 'email' => '', 'hours' => []]);
        $this->assertNull(ShopContacts::forStorefront());
        $this->assertNull(AppSetting::valueFor(ShopContacts::SETTING));
    }

    public function test_a_value_that_is_not_what_its_field_holds_saves_nothing_and_is_named(): void
    {
        ShopContacts::save(['phone' => '+420 777 123 456']);
        $refused = function (array $changes, string $said): void {
            try {
                ShopContacts::save(['phone' => '+420 111 111 111', ...$changes]);
                $this->fail('Saved: '.json_encode($changes));
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString($said, $exception->getMessage());
            }
            $this->assertSame('+420 777 123 456', ShopContacts::get()['phone']);
        };

        $refused(['email' => 'shop at example'], 'Почта');
        $refused(['telegram' => 'https://example.com/shop'], 'Telegram');
        $refused(['whatsapp' => '12'], 'WhatsApp');
        $refused(['map_url' => 'javascript:alert(1)'], 'карту');
        $refused(['hours' => [['days' => [8], 'from' => '10:00', 'to' => '18:00']]], 'Часы работы');
        $refused(['hours' => [['days' => [1], 'from' => '18:00', 'to' => '10:00']]], 'Часы работы');
        $refused(['fax' => '1'], 'Нет такого поля');
    }

    public function test_the_admin_page_shows_and_saves_the_contacts_beside_the_showcase(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));

        Livewire::test(StorefrontShowcasePage::class)
            ->set('data.contacts.phone', '+420 777 123 456')->set('data.contacts.telegram', '@ningredy_shop')
            ->set('data.contacts.hours.1.open', true)->set('data.contacts.hours.1.from', '10:00')->set('data.contacts.hours.1.to', '18:00')
            ->set('data.contacts.hours.2.open', false)->set('data.contacts.hours.2.from', '10:00')->set('data.contacts.hours.2.to', '18:00')
            ->call('save')->assertHasNoErrors();

        $this->assertSame(['+420 777 123 456', 'ningredy_shop'], [ShopContacts::get()['phone'], ShopContacts::get()['telegram']]);
        $this->assertSame([1 => ['from' => '10:00', 'to' => '18:00']], ShopContacts::get()['hours']);
        Livewire::test(StorefrontShowcasePage::class)->assertSet('data.contacts.telegram', 'ningredy_shop')
            ->assertSet('data.contacts.hours.1.open', true)->assertSet('data.contacts.hours.2.open', false)
            // A wrong value is said on the page and nothing of the form is saved.
            ->set('data.contacts.email', 'not a mail')->set('data.contacts.phone', '+420 111 111 111')->call('save')
            ->assertNotified('Не сохранено');
        $this->assertSame('+420 777 123 456', ShopContacts::get()['phone']);
    }

    public function test_the_chat_reads_and_changes_the_contacts_through_the_same_setting(): void
    {
        $update = TelegramUpdate::query()->create(['update_id' => 99101, 'telegram_user_id' => '1', 'chat_id' => '1', 'text' => 'contacts', 'payload' => [], 'status' => 'processing']);
        $tool = new ManageShopContacts($update);
        $call = fn (array $arguments): array => json_decode((string) $tool->handle(new ToolRequest($arguments)), true);

        $this->assertFalse($call(['action' => 'show'])['shown_on_site']);
        $set = $call(['action' => 'set', 'fields' => ['phone' => '+420 777 123 456', 'hours' => [['days' => [1, 2], 'from' => '10:00', 'to' => '18:00']]]]);

        $this->assertTrue($set['ok']);
        $this->assertTrue($set['shown_on_site']);
        $this->assertSame('+420 777 123 456', ShopContacts::get()['phone']);
        $this->assertSame([1, 2], array_keys(ShopContacts::get()['hours']));
        $this->assertSame('+420 777 123 456', $call(['action' => 'show'])['contacts']['phone']);
        $refused = $call(['action' => 'set', 'fields' => ['email' => 'nope']]);
        $this->assertFalse($refused['ok']);
        $this->assertStringContainsString('Почта', $refused['error']);
        $this->assertFalse($call(['action' => 'set', 'fields' => []])['ok']);
        $this->assertStringContainsString('ManageShopContacts', (string) (new ServerAssistantAgent($update))->instructions());
    }
}
