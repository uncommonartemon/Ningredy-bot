<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The list of products remembers the filters applied, per account. Since 2026-12-02 the filters
 * say what a product is (category, brand, condition, price, characteristics); where it stands -
 * on the site, off sale, out of stock - is the tabs of the list.
 */
class ProductTablePreferencesTest extends TestCase
{
    use RefreshDatabase;

    public function test_applied_filters_survive_logout_and_a_new_session_and_filter_the_records(): void
    {
        $user = $this->admin();
        $new = $this->product('New laptop', 'new');
        $used = $this->product('Used laptop', 'used');

        Livewire::test(ListProducts::class)
            ->set('tableDeferredFilters.condition.value', 'used')
            ->call('applyTableFilters')
            ->assertCanSeeTableRecords([$used])
            ->assertCanNotSeeTableRecords([$new]);
        $this->assertSame(['condition' => ['value' => 'used']], $user->fresh()->product_table_filters);

        $this->app['auth']->guard()->logout();
        session()->invalidate();
        $this->actingAs($user->fresh());

        Livewire::test(ListProducts::class)
            ->assertSet('tableFilters.condition.value', 'used')
            ->assertSet('tableDeferredFilters.condition.value', 'used')
            ->assertCanSeeTableRecords([$used])
            ->assertCanNotSeeTableRecords([$new]);
    }

    public function test_unapplied_changes_are_not_saved_or_used_on_return(): void
    {
        $user = $this->admin();
        Livewire::test(ListProducts::class)->filterTable('condition', 'new');

        Livewire::test(ListProducts::class)->set('tableDeferredFilters.condition.value', 'refurbished')
            ->assertSet('tableFilters.condition.value', 'new');

        $this->assertSame(['condition' => ['value' => 'new']], $user->fresh()->product_table_filters);
        Livewire::test(ListProducts::class)->assertSet('tableDeferredFilters.condition.value', 'new');
    }

    public function test_preferences_belong_to_the_authenticated_user_even_in_the_same_session(): void
    {
        $first = $this->admin();
        $page = Livewire::test(ListProducts::class)->filterTable('condition', 'used');
        session()->put($page->instance()->getTableFiltersSessionKey(), ['condition' => ['value' => 'refurbished']]);
        session()->put('other-table-filters', ['keep' => true]);

        $second = $this->admin('second-operator');
        Livewire::test(ListProducts::class)->assertSet('tableFilters.condition.value', null)
            ->filterTable('condition', 'new');

        $this->assertSame(['condition' => ['value' => 'used']], $first->fresh()->product_table_filters);
        $this->assertSame(['condition' => ['value' => 'new']], $second->fresh()->product_table_filters);
        $this->assertSame(['keep' => true], session()->get('other-table-filters'));

        config(['services.admin.name' => $first->name]);
        $this->actingAs($first->fresh());
        Livewire::test(ListProducts::class)->assertSet('tableFilters.condition.value', 'used');
    }

    public function test_explicit_url_filters_override_saved_filters_without_merging_them(): void
    {
        $user = $this->admin();
        $brand = Brand::create(['name' => 'Filter brand']);
        Livewire::test(ListProducts::class)->filterTable('condition', 'used')->filterTable('brand_id', $brand->id);

        Livewire::withQueryParams(['filters' => ['condition' => ['value' => 'refurbished']]])
            ->test(ListProducts::class)
            ->assertSet('tableFilters.condition.value', 'refurbished')
            ->assertSet('tableFilters.brand_id.value', null);

        $this->assertSame(['condition' => ['value' => 'refurbished']], $user->fresh()->product_table_filters);
    }

    public function test_explicit_empty_url_filters_clear_preferences(): void
    {
        $user = $this->admin();
        Livewire::test(ListProducts::class)->filterTable('condition', 'used');

        Livewire::withQueryParams(['filters' => []])->test(ListProducts::class)
            ->assertSet('tableFilters.condition.value', null);
        $this->assertSame([], $user->fresh()->product_table_filters);
    }

    public function test_removing_one_chip_preserves_the_others_and_reset_stays_reset(): void
    {
        $user = $this->admin();
        $page = Livewire::test(ListProducts::class)
            ->filterTable('condition', 'used')->filterTable('unpriced')
            ->removeTableFilter('condition');

        $this->assertSame(['unpriced' => ['isActive' => true]], $user->fresh()->product_table_filters);
        Livewire::test(ListProducts::class)->assertSet('tableFilters.unpriced.isActive', true);

        $page->resetTableFilters();
        $this->assertSame([], $user->fresh()->product_table_filters);
        session()->flush();
        Livewire::test(ListProducts::class)->assertSet('tableFilters.condition.value', null)
            ->assertSet('tableFilters.unpriced.isActive', null);
    }

    public function test_all_filters_restore_and_untrusted_or_stale_values_are_discarded(): void
    {
        $user = $this->admin();
        $other = User::factory()->create();
        $category = Category::where('slug', 'laptops')->sole();
        $brand = Brand::create(['name' => 'Filter brand']);
        $filters = [
            'condition' => ['value' => 'used'], 'price' => ['from' => '100', 'until' => '2500.5'], 'unpriced' => ['isActive' => true],
            'category_id' => ['value' => (string) $category->id], 'brand_id' => ['value' => (string) $brand->id],
        ];
        Livewire::test(ListProducts::class)->set('tableDeferredFilters', $filters + [
            'user_id' => $other->id, 'is_admin' => ['value' => true],
            // Filters the list no longer has are not kept either.
            'status' => ['value' => 'draft'], 'is_active' => ['value' => false],
        ])->call('applyTableFilters');
        $this->assertSame($filters, $user->fresh()->product_table_filters);
        $this->assertNull($other->fresh()->product_table_filters);
        $this->assertFalse($other->fresh()->is_admin);

        session()->flush();
        Livewire::test(ListProducts::class)
            ->assertSet('tableFilters.condition.value', 'used')
            ->assertSet('tableFilters.price.from', '100')->assertSet('tableFilters.price.until', '2500.5')
            ->assertSet('tableFilters.unpriced.isActive', true)
            ->assertSet('tableFilters.category_id.value', (string) $category->id)
            ->assertSet('tableFilters.brand_id.value', (string) $brand->id);

        $brand->delete();
        Livewire::withQueryParams(['filters' => [
            'condition' => ['value' => 'not-a-condition'], 'price' => ['from' => 'cheap', 'until' => '-5'],
            'category_id' => ['value' => '-1'], 'brand_id' => ['value' => $brand->id],
            'unpriced' => ['isActive' => 'true'],
        ]])->test(ListProducts::class)->assertSet('tableFilters.brand_id.value', null)
            ->assertSet('tableFilters.condition.value', null)->assertSet('tableFilters.price.from', null)->assertSet('tableFilters.price.until', null)
            ->assertSet('tableFilters.unpriced.isActive', true);
        $this->assertSame(['unpriced' => ['isActive' => true]], $user->fresh()->product_table_filters);
    }

    public function test_the_price_filter_takes_either_edge_and_products_without_a_price_are_found_apart(): void
    {
        $this->admin();
        $cheap = $this->product('Cheap', 'used', 900);
        $dear = $this->product('Dear', 'used', 25000);
        $unpriced = $this->product('Not priced yet', 'used', null);

        Livewire::test(ListProducts::class)->filterTable('price', ['from' => '1000'])
            ->assertCanSeeTableRecords([$dear])->assertCanNotSeeTableRecords([$cheap, $unpriced])
            ->assertSee('Цена от 1000');
        Livewire::test(ListProducts::class)->filterTable('price', ['from' => '500', 'until' => '900'])
            ->assertCanSeeTableRecords([$cheap])->assertCanNotSeeTableRecords([$dear, $unpriced]);
        // The list remembers what was applied: the price is taken off before the next look.
        Livewire::test(ListProducts::class)->resetTableFilters()->filterTable('unpriced')
            ->assertCanSeeTableRecords([$unpriced])->assertCanNotSeeTableRecords([$cheap, $dear]);
    }

    public function test_explicit_url_changes_do_not_reset_search_or_permissions(): void
    {
        $this->admin();
        Livewire::withQueryParams(['search' => 'Needle', 'filters' => ['condition' => ['value' => 'used']]])
            ->test(ListProducts::class)->assertSet('tableSearch', 'Needle')
            ->assertSet('tableFilters.condition.value', 'used');

        $regular = User::factory()->create(['is_admin' => false]);
        $this->actingAs($regular)->get('/admin/products')->assertForbidden();
        $this->assertNull($regular->fresh()->product_table_filters);
    }

    private function admin(string $name = 'ningredy'): User
    {
        config(['services.admin.name' => $name]);
        $user = User::factory()->create(['name' => $name, 'is_admin' => true]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        app()->setLocale('ru');

        return $user;
    }

    private function product(string $title, string $condition, ?int $price = 1000): Product
    {
        $product = Product::create([
            'title' => $title, 'status' => 'published', 'is_active' => true, 'product_type' => 'laptop',
            'category_id' => Category::where('slug', 'laptops')->sole()->id,
        ]);
        $product->variants()->create(['condition' => $condition, 'price' => $price, 'currency' => 'CZK', 'quantity' => 0,
            'stock_status' => 'unknown', 'is_default' => true, 'is_active' => true]);

        return $product;
    }
}
