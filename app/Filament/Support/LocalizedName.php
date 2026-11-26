<?php

namespace App\Filament\Support;

use App\Models\AttributeDefinition;
use App\Models\AttributeGroup;
use App\Models\Category;
use App\Services\Products\CatalogLocales;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Lang;

/**
 * The name of a category, a group of characteristics or a characteristic as the admin shows it:
 * in the interface language (decision of 2026-11-27).
 *
 * The order is the storefront's (resources/js/i18n.js): the interface language, the shop's main
 * language, English, then the name as stored. A starter name the interface dictionary already
 * knows counts as that language's name, as the storefront's own texts do for starter keys. In the
 * Russian interface the stored name follows a Russian translation at once: it is the operator's
 * own text, and Russian is the language the admin is written in, so nothing changes there.
 *
 * Inputs that edit a stored name keep the stored name; only what is shown passes through here.
 */
final class LocalizedName
{
    /** The record's name in the interface language; null for anything that is not a catalog name. */
    public static function of(?Model $record): ?string
    {
        return match (true) {
            $record instanceof Category => self::pick($record->translations->pluck('name', 'locale')->all(), $record->name),
            $record instanceof AttributeDefinition => self::pick((array) ($record->translations ?? []), $record->label),
            $record instanceof AttributeGroup => self::pick((array) ($record->translations ?? []), $record->name),
            default => null,
        };
    }

    /**
     * Options of a select or a filter: id => name in the interface language, in the given order.
     *
     * @param  Builder<Model>  $query
     * @return array<int|string, string>
     */
    public static function options(Builder $query): array
    {
        if ($query->getModel() instanceof Category) {
            $query->with('translations');
        }

        return $query->get()->mapWithKeys(fn (Model $record): array => [$record->getKey() => (string) self::of($record)])->all();
    }

    /**
     * For a column or entry of a related name ('category.name', 'group.name', 'parent.name'):
     * the related record's name in the interface language.
     */
    public static function ofRelation(string $relation): \Closure
    {
        return fn (?Model $record, mixed $state): mixed => ($related = $record?->{$relation}) instanceof Model
            ? self::of($related) : $state;
    }

    /**
     * A group or a characteristic as AttributePresentation hands it on: its stored name under
     * $name and its names by language under $translations.
     *
     * @param  array<string, mixed>|null  $item
     */
    public static function ofPresented(?array $item, string $name = 'name', string $translations = 'translations'): ?string
    {
        return $item === null ? null : self::pick((array) ($item[$translations] ?? []), (string) ($item[$name] ?? ''));
    }

    /** @param  array<string, mixed>  $translations */
    public static function pick(array $translations, ?string $stored): string
    {
        $stored = trim((string) $stored);
        foreach (self::locales() as $locale) {
            $name = $translations[$locale] ?? null;
            if (is_string($name) && trim($name) !== '') {
                return trim($name);
            }
            if ($stored !== '' && Lang::hasForLocale($stored, $locale)) {
                return __($stored, [], $locale);
            }
        }

        return $stored;
    }

    /** @return list<string> */
    public static function locales(): array
    {
        $locale = app()->getLocale();
        if ($locale === 'ru') {
            return ['ru'];
        }
        $main = once(fn (): ?string => CatalogLocales::storefrontLocales()[0] ?? null);

        return array_values(array_unique(array_filter([$locale, $main, CatalogLocales::CONTENT_SOURCE])));
    }
}
