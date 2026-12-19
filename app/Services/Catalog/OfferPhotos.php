<?php

namespace App\Services\Catalog;

use App\Models\ProductMedia;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Whose photos an offer shows (decision of 2026-12-14). Photos are mostly bound to one configuration, and an offer
 * split off for another condition or price has none of its own: its page showed an empty gallery and its card no
 * picture. An offer shows its own photos (a used item photographed with its scratch); without them, the product's
 * shared photos; without those, the photos of a configuration that looks the same - the main one, also while it is sold
 * out and hidden, else the oldest one that has photos. One of another colour lends none: the buyer would be shown an
 * item that is not the one sold. The page's gallery, the card's picture and the picture of the page's head all ask here.
 */
final class OfferPhotos
{
    /** The verdicts under which a photo may be shown. */
    public const array APPROVED = ['verified', 'source_verified', 'manual'];

    /**
     * The photos the storefront may show, with the configuration each belongs to: approved pictures, shared or of a
     * configuration that is on sale. A switched off configuration lends its photos to nobody.
     *
     * @template TQuery of Builder|Relation
     *
     * @param  TQuery  $media
     * @return TQuery
     */
    public static function shown(Builder|Relation $media): Builder|Relation
    {
        return $media->with('variant:id,color,is_default')->where('type', 'image')->whereIn('verification_status', self::APPROVED)
            ->where(fn (Builder $owner): Builder => $owner->whereNull('product_variant_id')
                ->orWhereIn('product_variant_id', ProductVariant::query()->available()->select('id')));
    }

    /**
     * The configuration whose photos the offer shows; null for the product's shared photos, and for none at all.
     *
     * @param  Collection<int, ProductMedia>  $photos  the product's photos, as `shown()` reads them
     */
    public static function source(Collection $photos, ?ProductVariant $offer): ?int
    {
        $photos = self::approved($photos);
        $owners = $photos->map(fn (ProductMedia $photo): ?int => self::owner($photo))->unique();
        if ($offer !== null && $owners->containsStrict($offer->id)) {
            return $offer->id;
        }
        if ($owners->containsStrict(null)) {
            return null;
        }

        return $photos->map(fn (ProductMedia $photo): ?ProductVariant => $photo->variant)->filter()->unique('id')
            ->filter(fn (ProductVariant $owner): bool => self::looksAs($owner, $offer))
            ->sortBy([['is_default', 'desc'], ['id', 'asc']])->first()?->id;
    }

    /** Whether the photos of one configuration show the other: two colours named differently are two looks. */
    private static function looksAs(ProductVariant $owner, ?ProductVariant $offer): bool
    {
        $colours = array_map(fn (?string $colour): string => Str::lower(Str::squish((string) $colour)), [$owner->color, $offer?->color]);

        return in_array('', $colours, true) || $colours[0] === $colours[1];
    }

    /**
     * The photos of that configuration, or the shared ones for null, in the order they are shown.
     *
     * @param  Collection<int, ProductMedia>  $photos
     * @return Collection<int, ProductMedia>
     */
    public static function of(Collection $photos, ?int $source): Collection
    {
        return self::approved($photos)->filter(fn (ProductMedia $photo): bool => self::owner($photo) === $source)->values();
    }

    /**
     * @param  Collection<int, ProductMedia>  $photos
     * @return Collection<int, ProductMedia>
     */
    private static function approved(Collection $photos): Collection
    {
        // Photos loaded through `shown()` pass as they are, the columns it reads being left unselected; photos loaded
        // otherwise leave their documents and rejected frames out.
        return $photos->filter(function (ProductMedia $photo): bool {
            $columns = $photo->getAttributes();

            return (! array_key_exists('type', $columns) || $columns['type'] === 'image')
                && (! array_key_exists('verification_status', $columns) || in_array($columns['verification_status'], self::APPROVED, true));
        });
    }

    private static function owner(ProductMedia $photo): ?int
    {
        return $photo->product_variant_id === null ? null : (int) $photo->product_variant_id;
    }
}
