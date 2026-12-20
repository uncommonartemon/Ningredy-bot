<?php

namespace App\Filament\Resources\Brands\Schemas;

use App\Models\Brand;
use Closure;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class BrandForm
{
    public static function configure(Schema $schema): Schema
    {
        // Without an explicit columns(1), EditRecord/CreateRecord default
        // this top-level schema to columns(2), halving the usable width.
        // The layout follows the product page: details left, status right.
        return $schema->dense()
            ->columns(1)
            ->components([
                Grid::make(['default' => 1, 'lg' => 3])->schema([
                    Section::make(__('Бренд'))
                        ->schema([
                            TextInput::make('name')->label(__('Название'))->required()->maxLength(255)->unique(ignoreRecord: true)
                                ->rules([fn (?Brand $record): Closure => self::notAnotherBrand($record)]),
                            TextInput::make('country')->label(__('Страна')),
                            TextInput::make('website_url')->label(__('Сайт'))->url(),
                            // Another spelling of the maker (decision of 2026-12-19): a card approved under it gets this brand.
                            TagsInput::make('aliases')->label(__('Другие написания'))->placeholder(__('Добавьте написание'))
                                ->helperText(__('Так этот бренд могут написать в карточке: бот поставит товару этот бренд и не создаст второй.'))
                                ->nestedRecursiveRules(['string', 'max:255'])->rules([fn (?Brand $record): Closure => self::notAnotherBrand($record)])->columnSpanFull(),
                        ])
                        ->gridContainer()->columns(['default' => 1, '@md' => 2, '@xl' => 3])
                        ->columnSpan(['default' => 1, 'lg' => 2]),
                    Section::make(__('Публикация'))
                        ->schema([
                            Toggle::make('is_active')->label(__('Активен'))->default(true),
                        ]),
                ]),
            ]);
    }

    /**
     * A name or a spelling another brand already answers to is that brand: said under the field, before the model
     * refuses it. The brand's own form and the brand made from the product's form ask the same.
     */
    public static function notAnotherBrand(?Brand $record = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($record): void {
            foreach (array_filter((array) $value, fn (mixed $name): bool => is_string($name) && trim($name) !== '') as $name) {
                $other = Brand::spelledAs($name, $record?->exists ? (int) $record->id : null);
                if ($other !== null) {
                    $fail(__('«:name» — это бренд «:other»: один производитель — один бренд.', ['name' => $name, 'other' => $other->name]));
                }
            }
        };
    }
}
