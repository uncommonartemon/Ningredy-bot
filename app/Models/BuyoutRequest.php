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

    /** What a valuation asks further, all of it optional: kept together in `details` under these names. @var list<string> */
    public const array AGES = ['under_1', '1_3', '3_5', 'over_5', 'unknown'];

    /** @var list<string> */
    public const array EXTRAS = ['charger', 'box', 'receipt'];

    /** Whether the person signed out and took the lock off: `no` and `unknown` are asked about before the thing is sent. @var list<string> */
    public const array ACCOUNTS = ['yes', 'no', 'unknown'];

    /** The kinds that can be locked to somebody's account. @var list<string> */
    public const array KINDS_WITH_ACCOUNTS = ['notebook', 'phone', 'tablet', 'computer'];

    /** How the person wants the answer. @var list<string> */
    public const array REPLIES = ['call', 'message', 'email'];

    public const int MOST_PIECES = 999;

    /** A request that came to nothing is kept this long after its last change; the page's privacy text says the same. */
    public const int KEPT_MONTHS = 12;

    protected $fillable = ['status', 'lang', 'kind', 'model', 'condition', 'description', 'price', 'quantity', 'details', 'handover', 'name', 'phone',
        'email', 'reply', 'city', 'photos', 'offer_price', 'note'];

    protected $attributes = ['status' => self::NEW, 'lang' => 'cs', 'quantity' => 1];

    protected function casts(): array
    {
        return ['photos' => 'array', 'details' => 'array', 'price' => 'integer', 'quantity' => 'integer', 'offer_price' => 'float'];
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
