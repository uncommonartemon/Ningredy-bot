<?php

namespace App\Filament\Support;

use App\Services\Catalog\CatalogFilterQuery;
use App\Services\Catalog\ProductAttributeFilters;
use App\Services\Catalog\YesNo;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Illuminate\Database\Eloquent\Builder;

/**
 * The product list filtered by characteristics, as the storefront is (decision of 2026-11-12).
 * The characteristics depend on the category: a laptop is filtered by memory and screen, a
 * drive by interface and speed. So the fields appear once a category is chosen in the
 * category filter, each with the values that category's products carry - those of its kind's
 * form (decision of 2026-12-17).
 */
final class CharacteristicsFilter
{
    /** The category filter's value, as a field inside this filter reads it. */
    private const string CATEGORY = '../category_id.value';

    public static function make(): Filter
    {
        $filters = fn (): ProductAttributeFilters => app(ProductAttributeFilters::class);

        return Filter::make('characteristics')
            ->columnSpanFull()
            ->schema(fn (): array => [
                Fieldset::make(__('Характеристики'))->columns(['default' => 1, 'md' => 2, 'xl' => 4])->schema([
                    Text::make(fn (Get $get): string => match (true) {
                        blank($get(self::CATEGORY)) => __('Выберите категорию — здесь появятся фильтры по её характеристикам.'),
                        $filters()->severalKinds($get(self::CATEGORY)) => __('В этой категории товары разных видов. Выберите вид — здесь появятся фильтры по его характеристикам.'),
                        default => __('У товаров этой категории пока нет характеристик, по которым стоит фильтровать.'),
                    })
                        ->visible(fn (Get $get): bool => $filters()->forCategory($get(self::CATEGORY)) === [])
                        ->columnSpanFull(),
                    // A value chosen before - saved with the list, or ticked before the category's kind changed its
                    // form - keeps its field, so it still filters and can be taken off: removing a chip resets only
                    // the fields that are shown.
                    ...collect($filters()->labels())->map(fn (string $label, string $key): Select => Select::make($key)
                        ->label(fn (Get $get): string => $filters()->forCategory($get(self::CATEGORY))[$key]['label'] ?? $label)
                        ->multiple()->searchable()
                        ->options(fn (Get $get): array => self::options($key, $get($key), $filters()->forCategory($get(self::CATEGORY))[$key]['options'] ?? []))
                        ->visible(fn (Get $get): bool => isset($filters()->forCategory($get(self::CATEGORY))[$key]) || self::chosen([$key => $get($key)]) !== []))
                        ->values()->all(),
                ]),
            ])
            ->query(function (Builder $query, array $data): void {
                $chosen = self::chosen($data);
                if ($chosen !== []) {
                    $query->whereHas('variants', fn (Builder $variants) => app(CatalogFilterQuery::class)->attributes($variants, $chosen));
                }
            })
            ->indicateUsing(function (array $data) use ($filters): array {
                $labels = $filters()->labels();

                return collect(self::chosen($data))->map(fn (array $values, string $key): Indicator => Indicator::make(
                    ($labels[$key] ?? $key).': '.implode(', ', array_map(fn (string $value): string => $filters()->optionName($key, $value), $values)),
                )->removeField($key))->values()->all();
            });
    }

    /**
     * A field's options: the values the category offers, and whatever is chosen besides, named as
     * the list names it. A `Select` shows only a value that is among its options.
     *
     * @param  array<string, string>  $offered
     * @return array<string, string>
     */
    private static function options(string $key, mixed $chosen, array $offered): array
    {
        foreach (is_array($chosen) ? $chosen : [] as $value) {
            if (is_string($value) && $value !== '' && ! isset($offered[$value]) && ! isset($offered[YesNo::cell($value)])) {
                $offered[$value] = app(ProductAttributeFilters::class)->optionName($key, $value);
            }
        }

        return $offered;
    }

    /**
     * This filter with nothing chosen: every field there, each with an empty list. Never a bare
     * empty array - that reaches the browser as a list, and a list silently loses the values
     * chosen in its fields before «Применить фильтры» is pressed (seen on 2026-12-02: a
     * characteristic chosen right after a category was not applied).
     *
     * @return array<string, list<string>>
     */
    public static function blank(): array
    {
        return array_map(fn (): array => [], app(ProductAttributeFilters::class)->labels());
    }

    /**
     * The values chosen in this filter's fields: key => non-empty list of values. A table saved
     * before «Да» and «Нет» were one row each (decision of 2026-12-14) may still hold an old
     * spelling such as «no (unbuffered)»: it stands for «Нет» now.
     *
     * @return array<string, list<string>>
     */
    public static function chosen(mixed $data): array
    {
        $chosen = [];
        foreach (is_array($data) ? $data : [] as $key => $values) {
            if (! is_string($key) || preg_match('/^[a-z0-9_]{1,100}$/', $key) !== 1 || ! is_array($values)) {
                continue;
            }
            $values = array_values(array_unique(array_map(YesNo::cell(...),
                array_filter($values, fn (mixed $value): bool => is_string($value) && $value !== '' && mb_strlen($value) <= 255))));
            if ($values !== []) {
                $chosen[$key] = $values;
            }
        }

        return $chosen;
    }
}
