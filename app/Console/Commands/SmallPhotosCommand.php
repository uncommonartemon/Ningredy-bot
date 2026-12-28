<?php

namespace App\Console\Commands;

use App\Models\ProductMedia;
use App\Services\Catalog\OfferPhotos;
use App\Services\Photos\SmallPhotos;
use App\Services\Photos\UndrawablePhoto;
use Illuminate\Console\Command;
use Throwable;

/**
 * Clears away the small copies of photos that were deleted or replaced; the scheduler runs it daily. With --make it also
 * draws the copies the storefront's photos lack, so that after an update the first visitor does not wait for them.
 */
class SmallPhotosCommand extends Command
{
    protected $signature = 'catalog:small-photos
        {--make : Also draw the missing copies of the photos the storefront shows}';

    protected $description = 'Delete small copies of product photos that are gone or replaced; with --make draw the missing ones';

    public function handle(SmallPhotos $photos): int
    {
        $this->info('Удалено устаревших уменьшенных копий: '.$photos->prune().'.');
        if (! $this->option('make')) {
            return self::SUCCESS;
        }
        $made = 0;
        $unreadable = 0;
        $failed = 0;
        foreach (OfferPhotos::shown(ProductMedia::query())->where('disk', 'public')->whereNotNull('path')->lazyById(200) as $media) {
            try {
                $made += $photos->make($media->disk, $media->path);
            } catch (UndrawablePhoto $exception) {
                // Named and left: the site shows its original, and no run will ever read it. Counted as a failure it would
                // make every run fail, and one that failed for a reason to act on would look like the others.
                $unreadable++;
                $this->warn($media->path.': '.$exception->getMessage());
            } catch (Throwable $exception) {
                // The others still get theirs.
                $failed++;
                $this->warn($media->path.': '.$exception->getMessage());
            }
        }
        $this->info('Сделано уменьшенных копий: '.$made.'. Фото не читается: '.$unreadable.'. Не удалось: '.$failed.'.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
