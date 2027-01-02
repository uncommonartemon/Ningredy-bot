<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * An installation made from .env.example runs as APP_ENV=local and may still be reached from outside. A package that
 * opens a developer's tool in that environment by itself opens it to everyone (decision of 2026-12-30).
 */
class LocalEnvironmentOpensNothingTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_local_environment_has_no_address_that_production_does_not_have(): void
    {
        $production = $this->addresses('production');
        $this->assertContains('GET|HEAD catalog', $production);
        $this->assertSame([], array_values(array_diff($this->addresses('local'), $production)));
    }

    public function test_a_request_in_the_local_environment_is_not_recorded(): void
    {
        $records = storage_path('framework/testing/inertia-records-'.bin2hex(random_bytes(6)));
        config(['inertia.devtools.storage.path' => $records]);
        $this->app['env'] = 'local';
        try {
            $this->get('/catalog')->assertOk()->assertHeaderMissing('X-Inertia-Devtools-Id')->assertDontSee('data-inertia-devtools-id', false);
            $this->assertDirectoryDoesNotExist($records);
        } finally {
            File::deleteDirectory($records);
        }
    }

    /**
     * Asked of a process of its own: packages decide on their addresses while the application starts.
     *
     * @return list<string>
     */
    private function addresses(string $environment): array
    {
        $process = new Process([PHP_BINARY, 'artisan', 'route:list', '--json'], base_path(), [
            'APP_ENV' => $environment,
            // An installation's own caches would answer in place of the environment asked about.
            'APP_CONFIG_CACHE' => sys_get_temp_dir().'/ningredy-no-config-'.bin2hex(random_bytes(6)).'.php',
            'APP_ROUTES_CACHE' => sys_get_temp_dir().'/ningredy-no-routes-'.bin2hex(random_bytes(6)).'.php',
        ]);
        $process->setTimeout(60)->mustRun();

        return array_map(fn (array $route): string => $route['method'].' '.$route['uri'],
            json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
