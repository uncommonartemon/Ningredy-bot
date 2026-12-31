<?php

namespace Tests\Unit;

use App\Models\Category;
use App\Services\Catalog\CatalogPlacement;
use App\Services\Catalog\CategoryPlacement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * One placement rule on the server (decision of 2026-11-25), for the search's answer and the
 * approval alike: a node that fits stays, the rest goes to the home of the product type and the
 * placement says why. Before, a resolver did the same silently.
 */
class CatalogPlacementTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_kind_that_fits_the_type_stays_and_closes_the_question_of_the_kind(): void
    {
        $placement = app(CatalogPlacement::class)->place('component', 'ram');

        $this->assertSame(['ram', CategoryPlacement::CHOSEN, false], [$placement->slug(), $placement->reason, $placement->awaitsKind()]);
    }

    public function test_a_parent_with_kinds_stays_and_says_its_kind_is_open(): void
    {
        $placement = app(CatalogPlacement::class)->place('component', 'components');

        $this->assertSame(['components', CategoryPlacement::CHOSEN, true], [$placement->slug(), $placement->reason, $placement->awaitsKind()]);
        $this->assertContains('Оперативная память', $placement->kinds);
        $this->assertSame(['requested' => 'components', 'placed' => 'components', 'product_type' => 'component',
            'reason' => CategoryPlacement::CHOSEN, 'awaits_kind' => true], $placement->record());
    }

    public function test_nothing_chosen_goes_to_the_home_of_the_type_and_says_so(): void
    {
        $placement = app(CatalogPlacement::class)->place('component', null);

        $this->assertSame(['components', CategoryPlacement::NONE_CHOSEN, true], [$placement->slug(), $placement->reason, $placement->awaitsKind()]);
        $this->assertTrue($placement->settledByServer());
    }

    public function test_a_category_of_another_type_is_replaced_by_the_home_of_the_product_type(): void
    {
        Category::query()->where('slug', 'laptops')->update(['product_type_affinity' => 'laptop']);
        Category::query()->where('slug', 'computers')->update(['product_type_affinity' => 'desktop']);

        $laptop = app(CatalogPlacement::class)->place('laptop', 'computers');
        $part = app(CatalogPlacement::class)->place('component', 'laptops');

        $this->assertSame(['laptops', CategoryPlacement::TYPE_CONFLICT, false], [$laptop->slug(), $laptop->reason, $laptop->awaitsKind()]);
        $this->assertSame(['components', CategoryPlacement::TYPE_CONFLICT, true], [$part->slug(), $part->reason, $part->awaitsKind()]);
        $this->assertSame('laptops', $part->record()['requested']);
    }

    public function test_an_unknown_slug_is_named_and_the_product_goes_to_the_home_of_its_type(): void
    {
        $placement = app(CatalogPlacement::class)->place('laptop', 'tablets');

        $this->assertSame(['laptops', CategoryPlacement::UNKNOWN], [$placement->slug(), $placement->reason]);
    }

    /** @return array<string, array{string, string, string}> the shelf, its type, the one kind left under it */
    public static function kindsOfAShelf(): array
    {
        return ['watches' => ['other-tech', 'other', 'smart-watches'], 'drives' => ['components', 'component', 'ssd'], 'boards' => ['components', 'component', 'motherboards']];
    }

    /** Headphones landed among the watches: the kind was the only category of the type once its shelf was out of use. */
    #[DataProvider('kindsOfAShelf')]
    public function test_a_kind_is_entered_only_by_its_name_and_is_no_home_for_the_rest_of_its_type(string $shelf, string $type, string $kind): void
    {
        $parent = Category::query()->where('slug', $shelf)->sole();
        Category::query()->where('parent_id', $parent->id)->where('slug', '!=', $kind)->update(['is_active' => false]);

        // Under a shelf in use the rest goes to the shelf, and the kind waits for its name.
        $this->assertSame([$shelf, $kind], [app(CatalogPlacement::class)->place($type, null)->slug(), app(CatalogPlacement::class)->place($type, $kind)->slug()]);

        $parent->update(['is_active' => false]);
        foreach ([[null, CategoryPlacement::NONE_CHOSEN], ['headphones', CategoryPlacement::UNKNOWN], ['laptops', CategoryPlacement::TYPE_CONFLICT]] as [$named, $reason]) {
            $placement = app(CatalogPlacement::class)->place($type, $named);
            $this->assertSame([null, $reason, [$kind]], [$placement->slug(), $placement->reason, $placement->candidates]);
            $this->assertStringContainsString("only this kind: {$kind}. Return its slug only when the product is of that kind.", (string) $placement->problem());
        }
        $this->assertSame([$kind, CategoryPlacement::CHOSEN], [app(CatalogPlacement::class)->place($type, $kind)->slug(), app(CatalogPlacement::class)->place($type, $kind)->reason]);
    }

    /** @return array<string, array{?string}> */
    public static function groupsOverAShelf(): array
    {
        return ['a group without a type' => [null], 'a group of another type' => ['other']];
    }

    /** The top node of its type is a shelf however deep it stands: only a division of a shelf of the same type is a kind. */
    #[DataProvider('groupsOverAShelf')]
    public function test_a_shelf_under_a_group_is_still_the_home_of_its_type(?string $type): void
    {
        $group = Category::query()->create(['name' => 'Devices', 'slug' => 'devices', 'product_type_affinity' => $type, 'is_active' => true, 'sort_order' => 1]);
        Category::query()->where('slug', 'laptops')->update(['parent_id' => $group->id]);

        foreach ([true, false] as $active) {
            $group->update(['is_active' => $active]);
            $this->assertSame('laptops', app(CatalogPlacement::class)->place('laptop', null)->slug());
            $this->assertSame('laptops', app(CatalogPlacement::class)->place('laptop', 'tablets')->slug());
        }
    }

    public function test_a_shelf_of_other_goods_does_not_take_what_a_switched_off_shelf_took(): void
    {
        Category::query()->create(['name' => 'Monitors', 'slug' => 'monitors', 'product_type_affinity' => 'component', 'is_active' => true, 'sort_order' => 6]);
        Category::query()->where('slug', 'components')->update(['is_active' => false]);

        $placement = app(CatalogPlacement::class)->place('component', null);

        $this->assertNull($placement->category);
        $this->assertSame(['monitors', 'ssd', 'hdd', 'ram', 'cpu', 'gpu', 'motherboards', 'psu'], $placement->candidates);
        $this->assertStringContainsString('several nodes of the catalog map', (string) $placement->problem());
    }

    public function test_it_does_not_guess_when_two_homes_accept_the_same_type(): void
    {
        Category::query()->where('slug', 'laptops')->update(['product_type_affinity' => 'laptop']);
        Category::query()->create(['name' => 'Gaming laptops', 'slug' => 'gaming-laptops', 'product_type_affinity' => 'laptop',
            'is_active' => true, 'sort_order' => 50]);

        $placement = app(CatalogPlacement::class)->place('laptop', 'computers');

        $this->assertNull($placement->category);
        $this->assertSame(['laptops', 'gaming-laptops'], $placement->candidates);
        $this->assertStringContainsString('laptops, gaming-laptops', (string) $placement->problem());
    }
}
