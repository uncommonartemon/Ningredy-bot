<?php

namespace App\Models;

use App\Services\Buyout\BuyoutPhotos;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Facades\DB;

/**
 * What somebody offers to the shop from the buyout page (decision of 2026-12-23): the thing, its condition, the wished
 * price, how it would come and how to reach the person; and the shop's own answer - a status, a price and a note. The
 * pictures lie on a private disk and go with the request, whoever deletes it.
 */
class BuyoutRequest extends Model
{
    use Prunable;

    public const string NEW = 'new';

    public const string OFFERED = 'offered';

    public const string BOUGHT = 'bought';

    public const string DECLINED = 'declined';

    /** @var list<string> */
    public const array STATUSES = [self::NEW, self::OFFERED, self::BOUGHT, self::DECLINED];

    /** @var list<string> */
    public const array KINDS = ['notebook', 'phone', 'tablet', 'computer', 'monitor', 'component', 'other'];

    /** @var list<string> */
    public const array CONDITIONS = ['works', 'defects', 'broken'];

    public const string POST = 'post';

    public const string PERSON = 'person';

    /** A request that came to nothing is kept this long after its last change; the page's privacy text says the same. */
    public const int KEPT_MONTHS = 12;

    protected $fillable = ['status', 'lang', 'kind', 'model', 'condition', 'description', 'price', 'handover', 'name', 'phone',
        'email', 'city', 'photos', 'offer_price', 'note'];

    protected $attributes = ['status' => self::NEW, 'lang' => 'cs'];

    protected function casts(): array
    {
        return ['photos' => 'array', 'price' => 'integer', 'offer_price' => 'float'];
    }

    protected static function booted(): void
    {
        static::created(function (BuyoutRequest $request): void {
            $request->number = self::numberOf((int) $request->id);
            $request->saveQuietly();
        });
        // A price named for a new request is an offer, whoever writes it - the button, the chat.
        static::updating(function (BuyoutRequest $request): void {
            if ($request->isDirty('offer_price') && $request->offer_price !== null
                && ! $request->isDirty('status') && $request->status === self::NEW) {
                $request->status = self::OFFERED;
            }
        });
        // After the commit: a deletion that is rolled back keeps its pictures.
        static::deleted(function (BuyoutRequest $request): void {
            $photos = $request->photoNames();
            DB::afterCommit(fn () => app(BuyoutPhotos::class)->delete($photos));
        });
    }

    public static function numberOf(int $id): string
    {
        return sprintf('V-%06d', $id);
    }

    /** @return list<string> */
    public function photoNames(): array
    {
        return array_values(array_filter((array) $this->photos, is_string(...)));
    }

    /**
     * What came to nothing and has not moved for a year (`model:prune`, daily). A request the shop bought from stays:
     * it belongs to the purchase.
     */
    public function prunable(): Builder
    {
        return static::query()->where('status', '!=', self::BOUGHT)
            ->where('updated_at', '<', now()->subMonths(self::KEPT_MONTHS));
    }
}
