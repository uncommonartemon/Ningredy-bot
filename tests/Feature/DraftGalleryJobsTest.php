<?php

namespace Tests\Feature;

use App\Jobs\ContinueDraftGallerySearch;
use App\Jobs\RestageDraftGalleryPhotos;
use App\Jobs\TopUpDraftGalleryPhotos;
use App\Jobs\TrainDraftGalleryRecipe;
use App\Models\AiRun;
use App\Models\ProductDraft;
use App\Models\TelegramUpdate;
use App\Services\Ai\ProductSearchCostBudget;
use App\Services\Ai\ProductSearchTimeBudget;
use App\Services\Products\ProductImageStorage;
use App\Services\Telegram\DraftTelegramPresenter;
use App\Services\Telegram\TelegramClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

class DraftGalleryJobsTest extends TestCase
{
    use RefreshDatabase;

    public function test_gallery_job_overlap_locks_expire_after_the_job_timeout(): void
    {
        $jobs = [
            new ContinueDraftGallerySearch(11, '100', 21, 21),
            new RestageDraftGalleryPhotos(12, '100', 22, 22),
            new TopUpDraftGalleryPhotos(13, '100', 23, 23),
            new TrainDraftGalleryRecipe(14, 24, '100', null, 24),
        ];

        foreach ($jobs as $job) {
            $middleware = $job->middleware()[0];

            $this->assertSame($job->timeout + 60, $middleware->expiresAfter);
        }
    }

    public function test_restage_job_blacklists_current_gallery_before_searching_again(): void
    {
        $draft = $this->draft();
        Cache::put("draft-gallery-restage:{$draft->id}:queued", true, 600);
        $images = $this->mock(ProductImageStorage::class, function (MockInterface $mock) use ($draft): void {
            $mock->shouldReceive('excludeCurrentDraftGallery')
                ->once()
                ->withArgs(fn (ProductDraft $argument): bool => $argument->is($draft));
            $mock->shouldReceive('stage')
                ->once()
                ->andReturn(0);
        });
        $presenter = $this->mock(DraftTelegramPresenter::class);
        $presenter->shouldReceive('sendReview')->once();
        $telegram = $this->telegramMock();

        (new RestageDraftGalleryPhotos($draft->id, '100', $draft->telegram_update_id, $draft->telegram_update_id))->handle($images, $presenter, $telegram);

        $this->assertFalse(Cache::has("draft-gallery-restage:{$draft->id}:queued"));
    }

    public function test_restage_job_reports_unfinished_reconciliation_instead_of_a_success_message(): void
    {
        // Regression: a real run reported "Галерея обновлена" (done) for a
        // draft whose specifications were never actually checked against
        // the newly chosen photo source - publishing stays blocked
        // (ProductDraftWorkflow::approve()) but the operator was told the
        // opposite. Mirrors the check ContinueDraftGallerySearch already
        // makes before announcing success.
        $draft = $this->draft();
        $images = $this->mock(ProductImageStorage::class, function (MockInterface $mock) use ($draft): void {
            $mock->shouldReceive('excludeCurrentDraftGallery')->once();
            $mock->shouldReceive('stage')->once()->andReturnUsing(function () use ($draft): int {
                // What a real stage() call leaves behind when photos were
                // found but reconciliation against the chosen source did
                // not complete.
                $draft->update([
                    'primary_source_url' => 'https://shop.example/product',
                    'gallery_search_stop_reason' => 'specifications_unreconciled',
                ]);

                return 3;
            });
        });
        $presenter = $this->mock(DraftTelegramPresenter::class);
        $presenter->shouldReceive('sendReview')->once();

        $capturedTexts = [];
        $telegram = $this->mock(TelegramClient::class, function (MockInterface $mock) use (&$capturedTexts): void {
            $mock->shouldReceive('sendMessage')
                ->atLeast()->once()
                ->andReturnUsing(function (string $chatId, string $text) use (&$capturedTexts): array {
                    $capturedTexts[] = $text;

                    return ['result' => ['message_id' => 10]];
                });
            $mock->shouldReceive('editMessageText')
                ->zeroOrMoreTimes()
                ->andReturnUsing(function (int|string $chatId, int $messageId, string $text) use (&$capturedTexts): array {
                    $capturedTexts[] = $text;

                    return ['ok' => true];
                });
        });

        (new RestageDraftGalleryPhotos($draft->id, '100', $draft->telegram_update_id, $draft->telegram_update_id))->handle($images, $presenter, $telegram);

        $combined = implode(' | ', $capturedTexts);
        $this->assertStringContainsString('Сверка не завершена', $combined);
        $this->assertStringNotContainsString('Галерея обновлена', $combined);
    }

    public function test_top_up_job_appends_photos_without_replacing_the_gallery(): void
    {
        $draft = $this->draft();
        Cache::put("draft-gallery-topup:{$draft->id}:queued", true, 600);
        $images = $this->mock(ProductImageStorage::class);
        $images->shouldReceive('topUpDraftMedia')
            ->once()
            ->andReturn(2);
        $images->shouldNotReceive('stage');
        $presenter = $this->mock(DraftTelegramPresenter::class);
        $presenter->shouldReceive('sendReview')->once();
        $telegram = $this->telegramMock();

        (new TopUpDraftGalleryPhotos($draft->id, '100', $draft->telegram_update_id, $draft->telegram_update_id))->handle($images, $presenter, $telegram);

        $this->assertFalse(Cache::has("draft-gallery-topup:{$draft->id}:queued"));
    }

    public function test_continue_job_reuses_original_progress_message_and_calls_resume_pipeline(): void
    {
        $draft = $this->draft();
        $draft->telegramUpdate()->update(['payload' => ['_progress_message_id' => 77]]);
        $continueUpdate = TelegramUpdate::query()->create([
            'update_id' => random_int(100_000, 999_999),
            'telegram_user_id' => '1',
            'chat_id' => '100',
            'payload' => [],
            'status' => 'completed',
        ]);
        Cache::put("draft-gallery-continue:{$draft->id}:queued", true, 600);
        $images = $this->mock(ProductImageStorage::class);
        $images->shouldReceive('continueStage')
            ->once()
            ->withArgs(fn (ProductDraft $argument, mixed $progress, int $updateId): bool => $argument->is($draft) && is_callable($progress) && $updateId === $continueUpdate->id
            )
            ->andReturn(0);
        $presenter = $this->mock(DraftTelegramPresenter::class);
        $presenter->shouldReceive('sendReview')->once();
        $telegram = $this->mock(TelegramClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('editMessageText')
                ->twice()
                ->withArgs(fn (string $chatId, int $messageId): bool => $chatId === '100' && $messageId === 77)
                ->andReturn(['ok' => true]);
            $mock->shouldNotReceive('sendMessage');
        });

        (new ContinueDraftGallerySearch($draft->id, '100', $continueUpdate->id, $draft->telegram_update_id))
            ->handle($images, $presenter, $telegram);

        $this->assertFalse(Cache::has("draft-gallery-continue:{$draft->id}:queued"));
    }

    public function test_continue_job_automatically_chains_another_cycle_when_still_exhausted(): void
    {
        // 'exhausted' means this cycle's sources came up short but the
        // request's own budget isn't spent - the job must queue its own
        // next cycle instead of reporting back and waiting for a button.
        Queue::fake();
        $draft = $this->draft();
        $continueUpdate = TelegramUpdate::query()->create([
            'update_id' => random_int(100_000, 999_999),
            'telegram_user_id' => '1',
            'chat_id' => '100',
            'payload' => [],
            'status' => 'completed',
        ]);
        $images = $this->mock(ProductImageStorage::class);
        $images->shouldReceive('continueStage')
            ->once()
            ->andReturnUsing(function (ProductDraft $argument): int {
                $argument->update([
                    'gallery_status' => 'missing',
                    'gallery_search_stop_reason' => 'exhausted',
                ]);

                return 0;
            });
        $presenter = $this->mock(DraftTelegramPresenter::class);
        $presenter->shouldNotReceive('sendReview');
        $telegram = $this->telegramMock();

        (new ContinueDraftGallerySearch($draft->id, '100', $continueUpdate->id, $draft->telegram_update_id))
            ->handle($images, $presenter, $telegram);

        Queue::assertPushed(
            ContinueDraftGallerySearch::class,
            fn (ContinueDraftGallerySearch $job): bool => $job->draftId === $draft->id
                && $job->chatId === '100'
                && $job->telegramUpdateId === $continueUpdate->id
                && $job->expectedDraftTelegramUpdateId === $draft->telegram_update_id,
        );
    }

    public function test_continue_job_does_not_queue_more_reconciliation_after_internal_recovery(): void
    {
        Queue::fake();
        $draft = $this->draft();
        $continueUpdate = TelegramUpdate::query()->create([
            'update_id' => random_int(100_000, 999_999),
            'telegram_user_id' => '1',
            'chat_id' => '100',
            'payload' => [],
            'status' => 'completed',
        ]);
        $images = $this->mock(ProductImageStorage::class);
        $images->shouldReceive('continueStage')
            ->once()
            ->andReturnUsing(function (ProductDraft $argument): int {
                $argument->update([
                    'gallery_status' => 'partial',
                    'gallery_search_stop_reason' => 'specifications_unreconciled',
                    'specifications_reconciliation_attempts' => 2,
                ]);

                return 3;
            });
        $presenter = $this->mock(DraftTelegramPresenter::class);
        $presenter->shouldReceive('sendReview')->once();
        $telegram = $this->telegramMock();

        (new ContinueDraftGallerySearch($draft->id, '100', $continueUpdate->id, $draft->telegram_update_id))
            ->handle($images, $presenter, $telegram);

        Queue::assertNotPushed(ContinueDraftGallerySearch::class);
    }

    public function test_continue_job_stops_auto_chaining_a_reconciliation_retry_once_the_attempt_cap_is_reached(): void
    {
        // A repeat with no new data must not chain forever
        // (PROJECT_STRATEGY.md's "no new observable progress" rule) - once
        // the draft's own attempt counter reaches the cap, the job must
        // report back and wait for a manual tap instead of re-queuing
        // itself, the same way cost_budget/time_budget already do.
        Queue::fake();
        $draft = $this->draft();
        $continueUpdate = TelegramUpdate::query()->create([
            'update_id' => random_int(100_000, 999_999),
            'telegram_user_id' => '1',
            'chat_id' => '100',
            'payload' => [],
            'status' => 'completed',
        ]);
        $images = $this->mock(ProductImageStorage::class);
        $images->shouldReceive('continueStage')
            ->once()
            ->andReturnUsing(function (ProductDraft $argument): int {
                $argument->update([
                    'gallery_status' => 'partial',
                    'gallery_search_stop_reason' => 'specifications_unreconciled',
                    'specifications_reconciliation_attempts' => 3,
                ]);

                return 3;
            });
        $presenter = $this->mock(DraftTelegramPresenter::class);
        $presenter->shouldReceive('sendReview')->once();
        $telegram = $this->telegramMock();

        (new ContinueDraftGallerySearch($draft->id, '100', $continueUpdate->id, $draft->telegram_update_id))
            ->handle($images, $presenter, $telegram);

        Queue::assertNotPushed(ContinueDraftGallerySearch::class);
    }

    public function test_queued_gallery_job_cannot_mutate_a_reused_draft_id(): void
    {
        $draft = $this->draft();
        $images = $this->mock(ProductImageStorage::class);
        $images->shouldNotReceive('continueStage');
        $presenter = $this->mock(DraftTelegramPresenter::class);
        $presenter->shouldNotReceive('sendReview');
        $telegram = $this->mock(TelegramClient::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('different draft generation');

        (new ContinueDraftGallerySearch(
            $draft->id,
            '100',
            $draft->telegram_update_id,
            $draft->telegram_update_id + 1000,
        ))->handle($images, $presenter, $telegram);
    }

    public function test_time_slice_renews_and_chains_with_the_same_money_ledger(): void
    {
        Queue::fake();
        $draft = $this->draft();
        $id = $draft->telegram_update_id;
        $this->mock(ProductSearchCostBudget::class, function (MockInterface $mock) use ($id): void {
            $mock->shouldReceive('hasRemaining')->with($id)->twice()->andReturn(true);
        });
        $this->mock(ProductSearchTimeBudget::class, function (MockInterface $mock) use ($id): void {
            $mock->shouldReceive('canStart')->with($id, 120)->once()->andReturn(false);
            $mock->shouldReceive('restartSession')->with($id)->once();
        });
        $images = $this->mock(ProductImageStorage::class);
        $images->shouldReceive('continueStage')->once()->andReturnUsing(function (ProductDraft $argument, mixed $progress, int $updateId) use ($id): int {
            $this->assertSame($id, $updateId);
            $argument->update(['gallery_status' => 'missing', 'gallery_search_stop_reason' => 'time_budget']);

            return 0;
        });
        $presenter = $this->mock(DraftTelegramPresenter::class);
        $presenter->shouldNotReceive('sendReview');
        (new ContinueDraftGallerySearch($draft->id, '100', $id, $id))->handle($images, $presenter, $this->telegramMock());
        Queue::assertPushed(ContinueDraftGallerySearch::class, fn ($job): bool => $job->telegramUpdateId === $id && $job->expectedDraftTelegramUpdateId === $id);
        $this->assertSame('processing', $draft->telegramUpdate->fresh()->status);
        $this->assertNull($draft->telegramUpdate->fresh()->processed_at);
    }

    public function test_time_slice_does_not_renew_or_chain_when_money_is_spent(): void
    {
        Queue::fake();
        $draft = $this->draft();
        $id = $draft->telegram_update_id;
        $this->mock(ProductSearchCostBudget::class, function (MockInterface $mock) use ($id): void {
            $mock->shouldReceive('hasRemaining')->with($id)->twice()->andReturn(false);
        });
        $this->mock(ProductSearchTimeBudget::class, function (MockInterface $mock) use ($id): void {
            $mock->shouldReceive('canStart')->with($id, 120)->once()->andReturn(false);
            $mock->shouldNotReceive('restartSession');
        });
        $images = $this->mock(ProductImageStorage::class);
        $images->shouldReceive('continueStage')->once()->andReturnUsing(function (ProductDraft $argument): int {
            $argument->update(['gallery_status' => 'missing', 'gallery_search_stop_reason' => 'time_budget']);

            return 0;
        });
        $presenter = $this->mock(DraftTelegramPresenter::class);
        $presenter->shouldReceive('sendReview')->once();
        (new ContinueDraftGallerySearch($draft->id, '100', $id, $id))->handle($images, $presenter, $this->telegramMock());
        Queue::assertNotPushed(ContinueDraftGallerySearch::class);
    }

    public function test_presenter_queues_one_continuation_instead_of_sending_a_pause(): void
    {
        Queue::fake();
        $draft = $this->draft();
        $draft->update(['gallery_status' => 'missing', 'gallery_search_stop_reason' => 'time_budget']);
        $this->mock(ProductSearchCostBudget::class, function (MockInterface $mock): void {
            $mock->shouldReceive('hasRemaining')->twice()->andReturn(true);
        });
        $telegram = $this->mock(TelegramClient::class);
        $telegram->shouldNotReceive('sendMessage');
        $telegram->shouldNotReceive('sendMediaGroupFiles');
        $presenter = app(DraftTelegramPresenter::class);
        $presenter->sendReview($telegram, '100', $draft, searchMayGoOn: true);
        $presenter->sendReview($telegram, '100', $draft, searchMayGoOn: true);
        Queue::assertPushed(ContinueDraftGallerySearch::class, 1);
        $this->assertSame('processing', $draft->telegramUpdate->fresh()->status);
        $this->assertNull($draft->telegramUpdate->fresh()->processed_at);
    }

    private function draft(): ProductDraft
    {
        $update = TelegramUpdate::query()->create([
            'update_id' => random_int(100_000, 999_999),
            'telegram_user_id' => '1',
            'chat_id' => '100',
            'payload' => [],
            'status' => 'completed',
        ]);
        $run = AiRun::query()->create([
            'telegram_update_id' => $update->id,
            'provider' => 'fake',
            'model' => 'fake',
            'status' => 'completed',
            'prompt' => 'test',
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        return ProductDraft::query()->create([
            'telegram_update_id' => $update->id,
            'ai_run_id' => $run->id,
            'status' => 'pending_review',
            'requested_by_telegram_user_id' => '1',
            'title' => 'Test product',
            'specifications' => [],
            'sources' => [],
            'image_urls' => [],
            'confidence' => 1,
        ]);
    }

    private function telegramMock(): TelegramClient
    {
        return $this->mock(TelegramClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('sendMessage')
                ->atLeast()
                ->once()
                ->andReturn(['result' => ['message_id' => 10]]);
            $mock->shouldReceive('editMessageText')
                ->zeroOrMoreTimes()
                ->andReturn(['ok' => true]);
        });
    }
}
