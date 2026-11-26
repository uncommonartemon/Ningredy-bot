<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Support\LocalizedName;
use App\Http\Middleware\SetAdminLocale;
use App\Models\AttributeDefinition;
use App\Models\Category;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class AdminLocaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_english_and_ukrainian_admin_pages_render_and_locale_is_restored(): void
    {
        $initial = app()->getLocale();
        foreach (['en' => 'Title', 'uk' => 'Назва'] as $locale => $label) {
            $this->post('/admin/locale/'.$locale)->assertRedirect('/admin')->assertSessionHas('admin_locale', $locale);
            $this->get('/admin/products/create')->assertOk()->assertSee($label);
            $this->assertSame($initial, app()->getLocale());
        }
    }

    public function test_admin_dictionaries_cover_the_same_custom_interface_labels(): void
    {
        // Key for key in both directions: a line added to one language only is a miss in the others.
        $reference = json_decode(file_get_contents(lang_path('cs.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach (['en', 'uk'] as $locale) {
            $dictionary = json_decode(file_get_contents(lang_path($locale.'.json')), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame([], array_values(array_diff(array_keys($reference), array_keys($dictionary))), $locale.' lacks lines Czech has');
            $this->assertSame([], array_values(array_diff(array_keys($dictionary), array_keys($reference))), 'Czech lacks lines '.$locale.' has');
            $this->assertNotSame('Распакованный', $dictionary['Распакованный']);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
    }

    public function test_admin_can_switch_interface_without_changing_global_locale(): void
    {
        $initialLocale = app()->getLocale();
        $this->post('/admin/locale/cs')->assertRedirect('/admin')->assertSessionHas('admin_locale', 'cs');
        $this->get('/admin/products/create')->assertOk()->assertSee('Parametry a konfigurace')->assertSee('Název')
            ->assertSee('Zveřejnění')->assertDontSee('Ключ дедупликации');
        $this->assertSame($initialLocale, app()->getLocale());
        $this->get('/admin/categories/create')->assertOk()->assertSee('Formulář kategorie');
        $this->get('/admin/ai-settings-page')->assertOk()->assertSee('Uložit nastavení AI');
        $this->post('/admin/locale/ru')->assertSessionHas('admin_locale', 'ru');
        $this->get('/admin/products/create')->assertOk()->assertSee('Характеристики и конфигурации');
    }

    public function test_catalog_names_are_shown_in_the_interface_language_with_the_shops_fallback(): void
    {
        // Names the operator typed in Russian keep their translations; the admin reads them in its
        // own language, as the storefront does: the language, the shop's main one, English, stored.
        $category = Category::create(['name' => 'Тестовые модули', 'slug' => 'test-modules', 'is_active' => true, 'product_type_affinity' => 'component']);
        $category->translations()->create(['locale' => 'cs', 'name' => 'Testovací moduly']);
        $category->translations()->create(['locale' => 'en', 'name' => 'Test modules']);
        $definition = AttributeDefinition::query()->create(['key' => 'test_rate', 'label' => 'Тестовая скорость', 'data_type' => 'text',
            'translations' => ['en' => 'Test rate', 'uk' => 'Тестова швидкість']]);
        $this->post('/admin/locale/cs');
        $this->get('/admin/categories')->assertOk()->assertSee('Testovací moduly')->assertDontSee('Тестовые модули');
        $this->get('/admin/attribute-definitions')->assertOk()->assertSee('Test rate')->assertDontSee('Тестовая скорость');
        $this->get('/admin/attribute-definitions/'.$definition->id.'/edit')->assertOk()->assertSee('Upravit Test rate');
        $this->post('/admin/locale/uk');
        $this->get('/admin/categories')->assertOk()->assertSee('Testovací moduly');
        $this->get('/admin/attribute-definitions')->assertOk()->assertSee('Тестова швидкість');
        $this->post('/admin/locale/ru');
        $this->get('/admin/categories')->assertOk()->assertSee('Тестовые модули');
        $this->get('/admin/attribute-definitions')->assertOk()->assertSee('Тестовая скорость');
        // A starter name the dictionary knows reads as that language's name.
        app()->setLocale('uk');
        $this->assertSame('Процесор', LocalizedName::pick([], 'Процессор'));
    }

    public function test_a_livewire_update_keeps_the_interface_language_after_the_middleware_is_replayed(): void
    {
        // Livewire replays the middleware before hydrating a component and returns at once; the
        // language must outlast that, or a list's tabs come back Russian after the first click.
        $session = $this->app['session.store'];
        $session->put('admin_locale', 'cs');
        $request = Request::create('/livewire/update', 'POST');
        $request->setLaravelSession($session);
        $update = (new Route('POST', 'livewire/update', fn () => null))->name('livewire.update');
        $request->setRouteResolver(fn () => $update);
        $this->app->instance('request', $request);
        app()->setLocale('ru');
        (new SetAdminLocale)->handle($request, fn () => new Response);
        $this->assertSame('cs', app()->getLocale());

        // An ordinary request puts the application's language back when it is done.
        $request->setRouteResolver(fn () => null);
        app()->setLocale('ru');
        (new SetAdminLocale)->handle($request, fn () => new Response);
        $this->assertSame('ru', app()->getLocale());
    }

    public function test_locale_is_allowlisted_and_admin_only(): void
    {
        $this->post('/admin/locale/invalid')->assertNotFound();
        $this->actingAs(User::factory()->create(['name' => 'outsider', 'is_admin' => false]));
        $this->post('/admin/locale/cs')->assertForbidden();
    }

    public function test_expired_session_cannot_change_locale(): void
    {
        auth()->logout();
        $this->post('/admin/locale/cs')->assertForbidden()->assertSessionMissing('admin_locale');
    }

    public function test_czech_form_validation_and_persistent_livewire_middleware(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        $this->assertContains(SetAdminLocale::class, Livewire::getPersistentMiddleware());
        app()->setLocale('cs');
        Livewire::test(CreateProduct::class)->call('create')->assertHasFormErrors(['title' => 'required'])
            ->assertSee('je povinné');
    }
}
