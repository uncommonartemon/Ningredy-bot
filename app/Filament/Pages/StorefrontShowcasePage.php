<?php

namespace App\Filament\Pages;

use App\Filament\Pages\LocalizedPage as Page;
use App\Models\Product;
use App\Services\Catalog\ShopContacts;
use App\Services\Catalog\StorefrontShowcase;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use UnitEnum;

/**
 * Decision of 2026-11-27: the shop picks the products its start page shows first. The first
 * three are the plates of the first screen; all of them lead the row of new products.
 */
class StorefrontShowcasePage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static string|UnitEnum|null $navigationGroup = 'Настройки';

    protected static ?string $navigationLabel = 'Витрина';

    protected static ?string $title = 'Витрина';

    protected static ?int $navigationSort = 5;

    private const SEARCH_RESULTS = 50;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill(['products' => array_map('strval', StorefrontShowcase::ids()), 'contacts' => $this->contactsState()]);
    }

    /** The contacts as the form holds them: every weekday has its row, open or not. */
    private function contactsState(): array
    {
        $contacts = ShopContacts::get();
        $contacts['hours'] = collect(range(1, 7))->mapWithKeys(fn (int $day): array => [$day => [
            'open' => isset($contacts['hours'][$day]), 'from' => $contacts['hours'][$day]['from'] ?? null, 'to' => $contacts['hours'][$day]['to'] ?? null,
        ]])->all();

        return $contacts;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Главная страница сайта'))->schema([
                Select::make('products')->label(__('Товары на главной'))
                    ->multiple()->searchable()->reorderable()->maxItems(StorefrontShowcase::LIMIT)
                    ->getSearchResultsUsing(fn (string $search): array => $this->options($this->found($search)))
                    ->getOptionLabelsUsing(fn (array $values): array => $this->options(
                        Product::query()->whereIn('id', $values)->get()))
                    ->searchPrompt(__('Название, бренд, модель или код'))
                    ->noSearchResultsMessage(__('Таких товаров нет'))
                    ->helperText(__('Первые три — карточки на первом экране сайта; все выбранные идут первыми в ряду новых товаров, в этом порядке. Товар, снятый с продажи или без фото, на сайте пропускается. Если ничего не выбрано, главная сама берёт новые товары с фото.')),
            ]),
            // How a visitor reaches the shop (decision of 2026-11-29): the site shows what is filled.
            Section::make(__('Контакты магазина'))
                ->description(__('Сайт показывает заполненное: контакты внизу каждой страницы и способы написать или позвонить под ценой товара. Пока здесь пусто, на сайте нет способа связаться с магазином.'))
                ->statePath('contacts')->columns(['default' => 1, 'lg' => 2])->schema([
                    TextInput::make('phone')->label(__('Телефон'))->tel()->maxLength(40)->placeholder('+420 777 123 456'),
                    TextInput::make('email')->label(__('Почта'))->maxLength(160),
                    TextInput::make('telegram')->label('Telegram')->maxLength(120)->helperText(__('Имя пользователя (@shop) или ссылка t.me/shop.')),
                    TextInput::make('whatsapp')->label('WhatsApp')->maxLength(40)->helperText(__('Номер в международном формате, например +420 777 123 456.')),
                    TextInput::make('address')->label(__('Адрес'))->maxLength(255),
                    TextInput::make('map_url')->label(__('Ссылка на карту'))->maxLength(500)->helperText(__('Адрес на сайте станет ссылкой на это место.')),
                    Fieldset::make(__('Часы работы'))->columnSpanFull()->columns(1)->schema(collect([
                        1 => __('Понедельник'), 2 => __('Вторник'), 3 => __('Среда'), 4 => __('Четверг'), 5 => __('Пятница'), 6 => __('Суббота'), 7 => __('Воскресенье'),
                    ])->map(fn (string $name, int $day): Grid => Grid::make(['default' => 3])->schema([
                        Toggle::make("hours.{$day}.open")->label($name)->inline()->live(),
                        TextInput::make("hours.{$day}.from")->hiddenLabel()->type('time')->visible(fn (Get $get): bool => (bool) $get("hours.{$day}.open")),
                        TextInput::make("hours.{$day}.to")->hiddenLabel()->type('time')->visible(fn (Get $get): bool => (bool) $get("hours.{$day}.open")),
                    ]))->values()->all()),
                    TextInput::make('legal_name')->label(__('Продавец'))->maxLength(160)->helperText(__('Название фирмы или имя предпринимателя.')),
                    TextInput::make('company_id')->label('IČO')->maxLength(40),
                    TextInput::make('vat_id')->label('DIČ')->maxLength(40),
                    TextInput::make('legal_note')->label(__('Запись о регистрации'))->maxLength(255)->helperText(__('Строка о записи в реестре, как её обязан указывать продавец. Показывается как написана.')),
                ]),
        ])->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('storefront-showcase-form')
                ->livewireSubmitHandler('save')
                ->footer([Actions::make([
                    Action::make('saveShowcase')->label(__('Сохранить витрину'))->icon('heroicon-m-check')->submit('save'),
                ])]),
        ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();
        try {
            ShopContacts::save(array_intersect_key((array) ($data['contacts'] ?? []), array_flip(ShopContacts::FIELDS)));
            $saved = StorefrontShowcase::save((array) ($data['products'] ?? []));
        } catch (InvalidArgumentException $exception) {
            // A value that is not what its field holds: nothing of it is saved, and the page says which.
            Notification::make()->title(__('Не сохранено'))->body($exception->getMessage())->danger()->send();

            return;
        }
        $this->form->fill(['products' => array_map('strval', $saved), 'contacts' => $this->contactsState()]);

        Notification::make()->title(__('Витрина сохранена'))->success()->send();
    }

    /** @return Collection<int, Product> products whose title, brand, model or a code holds the words */
    private function found(string $search): Collection
    {
        $term = '%'.addcslashes(trim($search), '%_\\').'%';

        return Product::query()
            ->where(fn (Builder $match) => $match->where('title', 'like', $term)->orWhere('model', 'like', $term)
                ->orWhereHas('brand', fn (Builder $brand) => $brand->where('name', 'like', $term))
                ->orWhereHas('variants', fn (Builder $variant) => $variant
                    ->where(fn (Builder $code) => $code->where('sku', 'like', $term)->orWhere('mpn', 'like', $term)->orWhere('gtin', 'like', $term))))
            ->orderByDesc('is_active')->orderByDesc('published_at')->orderByDesc('id')
            ->limit(self::SEARCH_RESULTS)->get();
    }

    /**
     * One line per product: what it is, its price and whether the site can show it.
     *
     * @param  Collection<int, Product>  $products
     * @return array<string, string>
     */
    private function options(Collection $products): array
    {
        $products->loadMissing(['brand:id,name', 'variants' => fn ($query) => $query->available()->orderByDesc('is_default')->orderBy('id')])
            ->loadCount(['media as photos_count' => fn (Builder $media) => $media->where('type', 'image')
                ->whereIn('verification_status', ['verified', 'source_verified', 'manual'])]);

        return $products->mapWithKeys(function (Product $product): array {
            $variant = $product->variants->whereNotNull('price')->first();

            return [(string) $product->id => implode(' · ', array_filter([
                '#'.$product->id.' '.$product->title,
                $product->brand?->name,
                $variant ? number_format((float) $variant->price, 0, ',', ' ').' '.($variant->currency ?: 'CZK') : __('без цены'),
                $product->isOnSale() ? __('в продаже') : __('снят с продажи'),
                $product->photos_count > 0 ? __('с фото') : __('без фото'),
            ]))];
        })->all();
    }
}
