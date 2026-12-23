<?php

namespace Tests\Feature;

use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Tools\ManageBuyerNotes;
use App\Filament\Pages\StorefrontShowcasePage;
use App\Models\AppSetting;
use App\Models\AttributeDefinition;
use App\Models\Category;
use App\Models\Product;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\BuyerNotes;
use App\Services\Catalog\CategoryStandard;
use App\Services\Catalog\ShopContacts;
use App\Services\Products\CatalogLocales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use InvalidArgumentException;
use Laravel\Ai\Tools\Request as ToolRequest;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-23: a product's page says beside the price what only the shop knows - VAT, what a condition means,
 * delivery - once the shop has written it, and which characteristics matter for this kind of thing.
 */
class BuyerNotesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_page_has_no_words_of_its_own_while_the_shop_wrote_none(): void
    {
        $this->get(route('products.show', $this->module()))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('buyer', ['vat' => null, 'conditions' => [], 'delivery' => []]));
    }

    public function test_the_page_gets_what_is_written_in_the_languages_the_site_is_offered_in(): void
    {
        BuyerNotes::save(['vat' => 'with', 'conditions' => ['used' => ['cs' => ' Vyzkoušeno  u nás. ', 'uk' => 'Перевірено в нас.', 'en' => 'Tested here.'], 'new' => ['cs' => '']],
            'delivery' => ['cs' => 'Osobní odběr.']]);

        $this->get(route('products.show', $this->module()))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('buyer.vat', 'with')
            ->where('buyer.conditions', ['used' => ['cs' => 'Vyzkoušeno u nás.', 'uk' => 'Перевірено в нас.']])
            ->where('buyer.delivery', ['cs' => 'Osobní odběr.']));

        // A language the site is offered in later brings its text with it: nothing written is lost.
        CatalogLocales::save(translations: ['cs', 'uk'], storefront: ['cs', 'uk', 'en'], telegramCard: 'uk');
        $this->assertSame('Tested here.', BuyerNotes::forStorefront()['conditions']['used']['en']);
    }

    public function test_a_change_touches_only_what_it_names_and_an_empty_value_clears(): void
    {
        BuyerNotes::save(['vat' => 'without', 'conditions' => ['used' => ['cs' => 'Jedna', 'uk' => 'Одна']], 'delivery' => ['cs' => 'Dvě']]);
        BuyerNotes::save(['conditions' => ['used' => ['uk' => 'Інша']]]);

        $this->assertSame(['vat' => 'without', 'conditions' => ['used' => ['cs' => 'Jedna', 'uk' => 'Інша']], 'delivery' => ['cs' => 'Dvě']], BuyerNotes::get());

        BuyerNotes::save(['vat' => '', 'conditions' => ['used' => ['cs' => '', 'uk' => null]], 'delivery' => ['cs' => ' ']]);
        $this->assertNull(AppSetting::valueFor(BuyerNotes::SETTING));
    }

    public function test_a_value_that_is_not_what_its_field_holds_saves_nothing_and_is_named(): void
    {
        foreach ([['НДС', ['vat' => 'maybe']], ['состояния', ['conditions' => ['broken' => ['cs' => 'x']]]], ['языка', ['delivery' => ['de' => 'x']]],
            ['длиннее', ['delivery' => ['cs' => str_repeat('a', BuyerNotes::LENGTH + 1)]]], ['поля', ['guarantee' => 'x']]] as [$said, $changes]) {
            try {
                BuyerNotes::save(['delivery' => ['uk' => 'Самовивіз'], ...$changes]);
                $this->fail('Saved: '.json_encode($changes));
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString($said, $exception->getMessage());
            }
        }
        $this->assertNull(AppSetting::valueFor(BuyerNotes::SETTING));
    }

    public function test_the_admin_page_shows_and_saves_them_beside_the_contacts(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));

        Livewire::test(StorefrontShowcasePage::class)->assertSee(__('Покупателю'))
            ->set('data.buyer.vat', 'with')->set('data.buyer.conditions.open_box.cs', 'Jen rozbaleno.')->set('data.buyer.delivery.uk', 'Самовивіз.')
            ->call('save')->assertHasNoErrors();

        $this->assertSame(['vat' => 'with', 'conditions' => ['open_box' => ['cs' => 'Jen rozbaleno.']], 'delivery' => ['uk' => 'Самовивіз.']], BuyerNotes::get());
        Livewire::test(StorefrontShowcasePage::class)->assertSet('data.buyer.vat', 'with')->assertSet('data.buyer.conditions.open_box.cs', 'Jen rozbaleno.')
            ->set('data.buyer.vat', null)->call('save')->assertHasNoErrors();
        $this->assertNull(BuyerNotes::get()['vat']);

        // One wrong value anywhere on the page keeps all of it unsaved.
        Livewire::test(StorefrontShowcasePage::class)->set('data.buyer.vat', 'without')->set('data.contacts.phone', '+420 777 123 456')
            ->set('data.contacts.email', 'not a mail')->call('save')->assertNotified('Не сохранено');
        $this->assertNull(BuyerNotes::get()['vat']);
        $this->assertNull(ShopContacts::get()['phone']);
    }

    public function test_the_chat_reads_and_changes_them_through_the_same_setting(): void
    {
        $update = TelegramUpdate::query()->create(['update_id' => 99201, 'telegram_user_id' => '1', 'chat_id' => '1', 'text' => 'notes', 'payload' => [], 'status' => 'processing']);
        $tool = new ManageBuyerNotes($update);
        $call = fn (array $arguments): array => json_decode((string) $tool->handle(new ToolRequest($arguments)), true);

        $this->assertSame([], $call(['action' => 'show'])['without_text']);
        $set = $call(['action' => 'set', 'fields' => ['vat' => 'with', 'conditions' => ['used' => ['cs' => 'Vyzkoušeno.']], 'delivery' => null]]);

        $this->assertTrue($set['ok']);
        $this->assertSame(['used' => ['uk']], $set['without_text']);
        $this->assertSame(['with', 'Vyzkoušeno.'], [BuyerNotes::get()['vat'], BuyerNotes::get()['conditions']['used']['cs']]);

        // A language sent as null was not given: its text stays. An empty string clears it.
        BuyerNotes::save(['conditions' => ['used' => ['uk' => 'Перевірено.']]]);
        $this->assertSame([], $call(['action' => 'set', 'fields' => ['conditions' => ['used' => ['cs' => 'Nové.', 'uk' => null, 'en' => null], 'new' => null]]])['without_text']);
        $this->assertSame(['used' => ['cs' => 'Nové.', 'uk' => 'Перевірено.']], BuyerNotes::get()['conditions']);
        $this->assertFalse($call(['action' => 'set', 'fields' => ['conditions' => ['used' => ['uk' => null]]]])['ok']);
        $call(['action' => 'set', 'fields' => ['conditions' => ['used' => ['uk' => '']]]]);
        $this->assertSame(['used' => ['cs' => 'Nové.']], BuyerNotes::get()['conditions']);

        $refused = $call(['action' => 'set', 'fields' => ['delivery' => ['cs' => str_repeat('a', 300)]]]);
        $this->assertFalse($refused['ok']);
        $this->assertStringContainsString('длиннее', $refused['error']);
        $this->assertFalse($call(['action' => 'set', 'fields' => []])['ok']);

        $agent = new ServerAssistantAgent($update);
        $this->assertContains(ManageBuyerNotes::class, collect($agent->tools())->map(fn (object $tool): string => $tool::class)->all());
        $this->assertStringContainsString('ManageBuyerNotes', (string) $agent->instructions());
    }

    public function test_the_page_gets_the_cards_choice_and_the_kinds_form_in_the_admins_order(): void
    {
        $product = $this->module(['card_attribute_keys' => ['zz_speed', 'zz_size']]);
        $form = fn (array $keys): array => array_map(fn (string $key): array => ['attribute_definition_id' => AttributeDefinition::query()
            ->firstOrCreate(['key' => $key], ['label' => $key, 'data_type' => 'text'])->id], $keys);
        $category = $product->category;
        app(CategoryStandard::class)->syncForm($category, $form(['mpn', 'zz_size', 'zz_type', 'zz_speed']));

        $this->get(route('products.show', $product))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('facts', ['card' => ['zz_speed', 'zz_size'], 'form' => ['zz_size', 'zz_type', 'zz_speed']]));

        // A kind without a form of its own is read by its parent's.
        app(CategoryStandard::class)->syncForm($category, []);
        app(CategoryStandard::class)->syncForm($category->parent, $form(['zz_type']));
        $this->get(route('products.show', $product))->assertInertia(fn (AssertableInertia $page) => $page->where('facts.form', ['zz_type']));
    }

    public function test_a_sold_out_product_leads_to_its_kind_only_when_something_there_is_in_stock(): void
    {
        // Decision of 2026-12-23: only a product shown without units on purpose has a page that says it cannot be bought.
        $sold = $this->module([], 'out_of_stock');
        $this->get(route('products.show', $sold))->assertNotFound();
        $sold->update(['show_sold_out' => true]);
        $similar = fn (bool $there) => $this->get(route('products.show', $sold))->assertInertia(fn (AssertableInertia $page) => $page->where('similar', $there));

        $similar(false);
        $this->module(['show_sold_out' => true], 'unknown');
        // Its word promises units and there are none: the catalog's «in stock» would not open on it.
        $this->module(['show_sold_out' => true])->variants()->update(['quantity' => 0]);
        $similar(false);
        $other = $this->module();
        $similar(true);
        $this->get('/catalog?category=ram&stock[]=in_stock')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('products.total', 1)->where('products.data.0.id', $other->id));
        // The word kept does not make the page think its own product can be bought.
        $sold->variants()->update(['stock_status' => 'in_stock']);
        $similar(true);
        // A product that can be bought asks nothing.
        $this->get(route('products.show', $other))->assertInertia(fn (AssertableInertia $page) => $page->where('similar', false));
    }

    private function module(array $overrides = [], string $stock = 'in_stock'): Product
    {
        $product = Product::query()->create(['title' => 'Memory module', 'category_id' => Category::query()->where('slug', 'ram')->value('id'),
            'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now(), ...$overrides]);
        $product->variants()->create(['condition' => 'used', 'price' => 900, 'currency' => 'CZK', 'quantity' => $stock === 'in_stock' ? 1 : 0,
            'stock_status' => $stock, 'is_default' => true, 'is_active' => true]);

        return $product->fresh();
    }
}
