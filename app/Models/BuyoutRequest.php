<?php

namespace App\Models;

use App\Services\Buyout\BuyoutLink;
use App\Services\Buyout\BuyoutPhotos;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Facades\DB;

/**
 * What somebody offers to the shop from the buyout page (decision of 2026-12-23): the thing, its condition, the wished
 * price, how it would come and how to reach the person; and the shop's own answer - a status, a price, a message to the
 * seller and a note for itself. The seller follows it by a secret link and answers there (decision of 2026-12-24). The
 * pictures lie on a private disk and go with the request, whoever deletes it.
 */
class BuyoutRequest extends Model
{
    use Prunable;

    public const string NEW = 'new';

    public const string OFFERED = 'offered';

    /** The seller agreed to the price. */
    public const string AGREED = 'agreed';

    /** The thing is with the shop. */
    public const string ARRIVED = 'arrived';

    public const string BOUGHT = 'bought';

    /** The shop does not buy it. */
    public const string DECLINED = 'declined';

    /** The seller declined the price or took the offer back. */
    public const string WITHDRAWN = 'withdrawn';

    /** In the order a request goes through them. @var list<string> */
    public const array STATUSES = [self::NEW, self::OFFERED, self::AGREED, self::ARRIVED, self::BOUGHT, self::DECLINED, self::WITHDRAWN];

    /** What the seller did last on the request's page (`seller_answer`). */
    public const string SAID_YES = 'agreed';

    public const string SAID_NO = 'declined';

    public const string TOOK_BACK = 'withdrew';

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
        'email', 'reply', 'city', 'photos', 'offer_price', 'offered_at', 'arrived_at', 'seller_message', 'seller_answer', 'seller_reason', 'note'];

    /** The key of the seller's page opens it to whoever has it: it is in no copy of the row made for something else. */
    protected $hidden = ['link_key', 'link_hash'];

    protected $attributes = ['status' => self::NEW, 'lang' => 'cs', 'quantity' => 1];

    protected function casts(): array
    {
        return ['photos' => 'array', 'details' => 'array', 'price' => 'integer', 'quantity' => 'integer', 'offer_price' => 'float',
            'offered_at' => 'datetime', 'arrived_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (BuyoutRequest $request): void {
            $request->link_key = BuyoutLink::make();
            $request->link_hash = BuyoutLink::hash($request->link_key);
            $request->dateItsSteps();
        });
        static::created(function (BuyoutRequest $request): void {
            $request->number = self::numberOf((int) $request->id);
            $request->saveQuietly();
        });
        // A price named for a new request is an offer, whoever writes it - the button, the chat. So is another price after
        // the seller agreed, declined or sent the thing: nobody has agreed to that one yet.
        static::updating(function (BuyoutRequest $request): void {
            if ($request->isDirty('offer_price') && $request->offer_price !== null && ! $request->isDirty('status')
                && in_array($request->status, [self::NEW, self::AGREED, self::ARRIVED, self::WITHDRAWN], true)) {
                $request->status = self::OFFERED;
            }
            $request->dateItsSteps();
        });
        // After the commit: a deletion that is rolled back keeps its pictures.
        static::deleted(function (BuyoutRequest $request): void {
            $photos = $request->photoNames();
            DB::afterCommit(fn () => app(BuyoutPhotos::class)->delete($photos));
        });
    }

    /** The day a price was named, from which its last day is counted, and the day the thing came: kept with the status, whoever writes it. */
    private function dateItsSteps(): void
    {
        if ($this->status === self::OFFERED && $this->isDirty(['status', 'offer_price']) && ! $this->isDirty('offered_at')) {
            $this->offered_at = now();
        }
        if (! $this->isDirty('status')) {
            return;
        }
        if ($this->status === self::ARRIVED) {
            $this->arrived_at ??= now();
        } elseif (in_array($this->status, [self::NEW, self::AGREED], true)) {
            // Begun anew, or waited for again: the thing is not here.
            $this->arrived_at = null;
        }
        if ($this->status === self::NEW) {
            $this->offered_at = null;
        }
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
     * What came to nothing and has not moved for a year (`model:prune`, daily): new, offered, agreed, declined, withdrawn.
     * A request the shop bought from stays, it belongs to the purchase; and so does one whose thing came to the shop,
     * however it ended: nobody has written down that the thing went back.
     */
    public function prunable(): Builder
    {
        return static::query()->whereNotIn('status', [self::ARRIVED, self::BOUGHT])->whereNull('arrived_at')
            ->where('updated_at', '<', now()->subMonths(self::KEPT_MONTHS));
    }
}
