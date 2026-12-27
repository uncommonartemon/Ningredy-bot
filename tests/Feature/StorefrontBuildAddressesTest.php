<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Tests\TestCase;

/** How a page names the files of the build: which ones, and by what address. */
class StorefrontBuildAddressesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_page_names_its_own_script_and_styles_in_the_head(): void
    {
        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true);
        $product = Product::query()->create(['category_id' => Category::query()->where('slug', 'ssd')->value('id'), 'title' => 'Drive',
            'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);
        $product->variants()->create(['quantity' => 1, 'condition' => 'new', 'price' => 1000, 'currency' => 'CZK', 'stock_status' => 'in_stock', 'is_active' => true]);

        foreach (['/' => 'Home', '/catalog' => 'Catalog/Index', "/products/{$product->slug}" => 'Products/Show', '/cart' => 'Cart/Show',
            '/account/login' => 'Account/Login', '/no-such-page' => 'Errors/NotFound'] as $address => $component) {
            $answer = $this->get($address);
            $this->assertSame($component, $answer->viewData('page')['component']);
            $head = strstr($answer->getContent(), '</head>', true);
            foreach ($this->filesOf($manifest, "resources/js/Pages/{$component}.vue") as $file) {
                $this->assertStringContainsString("\"/build/{$file}\"", $head, "{$address}: {$file}");
            }
            // Vite's own loader asks for a stylesheet by its literal address: with the host in front of it here, the page
            // would attach the same sheet a second time, after the ones that come later.
            preg_match_all('~(?:href|src)="([^"]*/build/[^"]*)"~', $head, $named);
            $this->assertNotSame([], $named[1]);
            $this->assertSame([], array_values(array_filter($named[1], fn (string $url): bool => ! str_starts_with($url, '/build/'))), $address);
        }
    }

    public function test_a_page_is_named_for_every_component_the_shop_can_open(): void
    {
        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true);
        $pages = glob(resource_path('js/Pages/{*,*/*}.vue'), GLOB_BRACE);
        $this->assertNotSame([], $pages);
        foreach ($pages as $page) {
            $this->assertArrayHasKey('resources/js/Pages/'.str_replace('\\', '/', substr($page, strlen(resource_path('js/Pages/')))), $manifest);
        }
    }

    public function test_files_given_out_from_another_address_are_named_as_the_build_names_them(): void
    {
        // The build puts ASSET_URL in front of every address of its own; the page has to write the same.
        config(['app.asset_url' => 'https://files.example/shop/']);

        $this->assertStringStartsWith('https://files.example/shop/build/assets/app-', app(Vite::class)->asset('resources/js/app.js'));
    }

    /**
     * The files of a page and of all it imports.
     *
     * @param  array<string, array<string, mixed>>  $manifest
     * @param  list<string>  $seen
     * @return list<string>
     */
    private function filesOf(array $manifest, string $key, array &$seen = []): array
    {
        if (in_array($key, $seen, true)) {
            return [];
        }
        $seen[] = $key;
        $files = [$manifest[$key]['file'], ...($manifest[$key]['css'] ?? [])];
        foreach ($manifest[$key]['imports'] ?? [] as $import) {
            array_push($files, ...$this->filesOf($manifest, $import, $seen));
        }

        return $files;
    }
}
