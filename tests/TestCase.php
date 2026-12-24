<?php

namespace Tests;

use App\Ai\Agents\AttributeDictionaryReviewAgent;
use App\Ai\Agents\AttributeKeeperAgent;
use App\Ai\Agents\FormAdvisorAgent;
use App\Ai\Agents\GalleryFrameReviewAgent;
use App\Ai\Agents\GalleryTextLanguageAgent;
use App\Ai\Agents\ProductCardRecoveryAgent;
use App\Ai\Agents\ProductPhotoApplicabilityAgent;
use App\Ai\Agents\ProductSourceIdentityAgent;
use App\Ai\Agents\RenditionRuleAgent;
use App\Services\Photos\RenditionRules;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\Support\IsolatedEnvironment;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        // Protect direct diagnostic TestCase use outside the PHPUnit CLI too.
        IsolatedEnvironment::prepare();
        $app = parent::createApplication();
        IsolatedEnvironment::assertDatabase($app);

        // RefreshDatabase isolates rows, not files. Install isolation before
        // test traits run: catalog cleanup must never see the real media disk.
        $root = storage_path('framework/testing/application-disks/'.getmypid().'/'.bin2hex(random_bytes(8)));
        foreach ($app['config']->get('filesystems.disks', []) as $name => $disk) {
            if (($disk['driver'] ?? null) === 'local') {
                $app['config']->set("filesystems.disks.{$name}.root", $root.'/'.$name);
                $app['filesystem']->forgetDisk($name);
            }
        }

        return $app;
    }

    /**
     * The language gate runs on every gallery accepted as a set, which is a
     * path a great many tests reach. Left unfaked it made a real API call from
     * each of them - the suite went from two minutes to thirty-five, waiting on
     * timeouts. It answers "nothing foreign found" here so a test says nothing
     * about language unless it means to; any test that cares overrides it with
     * its own fake, exactly as it would for any other agent.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Rendition rules are read once per half minute; each test starts from its own database.
        RenditionRules::forget();

        // Livewire remembers in the process that a component was drawn and then adds its scripts to the next
        // whole page, whatever page that is. A page opened by one test must not mark the pages of the next.
        Livewire::flushState();

        // A missed fake must fail locally, never become a paid provider call
        // or a real Telegram message. Network canaries opt in to their own URL.
        Http::preventStrayRequests();

        // Identity checks run in both source queues. A regression test must
        // never become a paid provider call; tests of the judge override this.
        ProductSourceIdentityAgent::fake(fn (): array => [
            'match' => 'uncertain', 'confidence' => 0.5, 'reason' => 'No identity verdict configured by this test.',
        ])->preventStrayPrompts();

        ProductPhotoApplicabilityAgent::fake(fn (): array => [
            'verdict' => 'uncertain', 'reason' => 'No photo applicability verdict configured by this test.',
            'source_model' => '', 'differences' => [], 'evidence' => [],
            'plausible_target' => true, 'may_inspect_gallery' => true,
            'physical_checks' => array_fill_keys(['platform', 'revision', 'construction', 'dimensions', 'ports', 'color'],
                ['status' => 'unknown', 'evidence' => '']),
        ])->preventStrayPrompts();

        // Card recovery supervision runs only with a measurable search budget.
        // A test that reaches it without configuring a decision gets an honest
        // "blocked", never a paid provider call.
        ProductCardRecoveryAgent::fake(fn (): array => [
            'action' => 'blocked', 'comment' => 'No recovery decision configured by this test.',
            'guidance' => '', 'query_or_url' => '', 'repair_paths' => [], 'blocked_by' => [],
        ])->preventStrayPrompts();

        GalleryTextLanguageAgent::fake(fn (): array => [
            'foreign_text_frames' => [],
            'reason' => 'Иностранного текста не найдено.',
        ]);

        GalleryFrameReviewAgent::fake(fn (): array => [
            'foreign_text_frames' => [], 'non_product_frames' => [], 'uncertain_content_frames' => [],
            'reason' => 'Product frames, no foreign text (test fixture).',
        ])->preventStrayPrompts();

        // Any source whose thumbnails no rendition rule enlarges reaches the learner;
        // it learns nothing unless a test says what the site keeps.
        RenditionRuleAgent::fake(fn (): array => [
            'decision' => 'none', 'find' => '', 'flags' => '', 'replace' => '', 'reason' => 'No rendition rule configured by this test.',
        ])->preventStrayPrompts();

        // Every approval of a card with an unknown characteristic asks the dictionary's keeper.
        // Without a verdict the card is written as it was before the keeper; tests of the
        // keeper give their own.
        AttributeKeeperAgent::fake(fn (): array => ['verdicts' => []])->preventStrayPrompts();
        AttributeDictionaryReviewAgent::fake(fn (): array => ['merges' => [], 'groups' => []])->preventStrayPrompts();
        // After every approval the form advisor looks at what the product has beyond its category's form;
        // it proposes nothing unless a test says what it picks.
        FormAdvisorAgent::fake(fn (): array => ['proposals' => []])->preventStrayPrompts();
    }

    /** Research answer evidence that the source page names this one complete model. */
    protected function observedIdentity(string $model, string $url): array
    {
        return ['basis' => 'full_model', 'model_scope' => 'single_product', 'observed_model' => $model,
            'source_url' => $url, 'source_excerpt' => "Buy {$model} - specifications and price",
            'reason' => 'The page title names this one complete model, not a family.'];
    }

    /**
     * Lets a resolver mock that answers download() also serve the batched
     * downloadMany() the download passes use, one download() per URL - so a
     * test's download() count still says how many photos a pass fetched.
     */
    protected function downloadManyThroughDownload(MockInterface $resolver): void
    {
        $resolver->shouldReceive('downloadMany')->andReturnUsing(function (array $urls, array $refererUrls = [], int $maxBytes = 0) use ($resolver): array {
            $results = [];
            foreach (array_unique($urls) as $url) {
                $failure = null;
                $download = $resolver->download($url, $maxBytes, $failure, $refererUrls[$url] ?? null);
                $results[$url] = ['download' => $download, 'failure' => $failure];
            }

            return $results;
        })->byDefault();
    }
}
