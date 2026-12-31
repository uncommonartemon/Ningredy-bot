<?php

namespace App\Filament\Pages;

use App\Filament\Clusters\Settings;
use App\Filament\Pages\LocalizedPage as Page;
use App\Filament\Support\SearchHint;
use App\Models\Product;
use App\Services\Catalog\BuyerNotes;
use App\Services\Catalog\CatalogPortion;
use App\Services\Catalog\ProductSearch;
use App\Services\Catalog\ShopContacts;
use App\Services\Catalog\StorefrontShowcase;
use App\Services\Products\CatalogLocales;
use App\Services\Products\ProductCondition;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Decision of 2026-11-27: the shop picks the products its start page shows first. The first
 * three are what the page's first screen shows for the whole catalog (decision of 2026-12-24).
 */
class StorefrontShowcasePage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationLabel = 'Витрина';

    protected static ?string $title = 'Витрина';

    protected static ?string $cluster = Settings::class;

    protected static ?int $navigationSort = 5;

    private const SEARCH_RESULTS = 50;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public function mount(): void
    {
        $this->fillForm();
    }

    private function fillForm(): void
    {
        $this->form->fill(['products' => array_map('strval', StorefrontShowcase::ids()), 'portion' => CatalogPortion::size(),
            'buyer' => BuyerNotes::get(), 'contacts' => $this->contactsState()]);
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
                        Product::query()->whereIn('id', $values)->withPricedOffer()->get()))
                    ->searchPrompt(SearchHint::typed(Product::class))
                    ->noSearchResultsMessage(__('Таких товаров нет'))
                    ->helperText(__('Первые три показывает окно первого экрана главной, когда выбрана плитка «Весь каталог», в этом порядке; остальные встают на место тех, что сайт пропускает. Товар, снятый с продажи, без цены, без штук в наличии, с выключенной конфигурацией с ценой или без фото, на сайте пропускается. Если ничего не выбрано, главная сама берёт новые товары с фото.')),
            ]),
            // The catalog comes in portions of this size (decision of 2026-12-05).
            Section::make(__('Каталог'))->schema([
                TextInput::make('portion')->label(__('Товаров в одной порции'))
                    ->integer()->minValue(CatalogPortion::MIN)->maxValue(CatalogPortion::MAX)->required()
                    ->helperText(__('Столько товаров каталог показывает сразу и столько же добавляет каждый раз. Две порции добавляются сами при прокрутке, дальше — по кнопке «Показать ещё».')),
            ]),
            // What only the shop knows and a buyer asks beside the price (decision of 2026-12-23): the page shows what is filled.
            Section::make(__('Покупателю'))
                ->description(__('Что страница товара говорит рядом с ценой. Сайт показывает заполненное; пустого на странице нет. Если на одном из языков пусто, покупатель видит текст на основном языке сайта.'))
                ->statePath('buyer')->schema([
                    Select::make('vat')->label(__('НДС в ценах'))->options(['with' => __('Цены с НДС'), 'without' => __('Цены без НДС')])
                        ->placeholder(__('Не указано'))->helperText(__('Маленькая строка под ценой.')),
                    Fieldset::make(__('Что значит состояние товара'))->columns(['default' => 1, 'lg' => 2])->schema(collect(ProductCondition::options())
                        ->flatMap(fn (string $name, string $condition): array => $this->inEachLanguage("conditions.{$condition}", $name))->values()->all()),
                    Fieldset::make(__('Доставка и получение'))->columns(['default' => 1, 'lg' => 2])->schema($this->inEachLanguage('delivery')),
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

    /**
     * One short text in every language the site is offered in.
     *
     * @return list<TextInput>
     */
    private function inEachLanguage(string $path, ?string $name = null): array
    {
        return array_map(fn (string $locale): TextInput => TextInput::make("{$path}.{$locale}")
            ->label(implode(' · ', array_filter([$name, CatalogLocales::STOREFRONT_OPTIONS[$locale]])))->maxLength(BuyerNotes::LENGTH), CatalogLocales::storefrontLocales());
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
            DB::transaction(function () use ($data): void {
                ShopContacts::save(array_intersect_key((array) ($data['contacts'] ?? []), array_flip(ShopContacts::FIELDS)));
                BuyerNotes::save(array_intersect_key((array) ($data['buyer'] ?? []), array_flip(BuyerNotes::FIELDS)));
                CatalogPortion::save($data['portion'] ?? null);
                StorefrontShowcase::save((array) ($data['products'] ?? []));
            });
        } catch (InvalidArgumentException $exception) {
            // A value that is not what its field holds: nothing of it is saved, and the page says which.
            Notification::make()->title(__('Не сохранено'))->body($exception->getMessage())->danger()->send();

            return;
        }
        $this->fillForm();

        Notification::make()->title(__('Витрина сохранена'))->success()->send();
    }

    /** @return Collection<int, Product> products whose title, brand, model or a code holds the words */
    private function found(string $search): Collection
    {
        // The same search as the list of products has (ProductSearch): the words in any order.
        return app(ProductSearch::class)->apply(Product::query()->withPricedOffer(), $search)
            ->orderByDesc('is_active')->orderByDesc('published_at')->orderByDesc('id')
            ->limit(self::SEARCH_RESULTS)->get();
    }

    /**
     * One line per product: what it is, its price and whether the site can show it - on sale, with a price (decision of
     * 2026-12-19: «без цены» says why one is skipped, and so does a configuration with a price that is switched off),
     * with units (decision of 2026-12-23: «нет в наличии», unless it is shown without them on purpose) and with a photo.
     *
     * @param  Collection<int, Product>  $products  read with `withPricedOffer()`: a line asks nothing more
     * @return array<string, string>
     */
    private function options(Collection $products): array
    {
        $products->loadMissing(['brand:id,name', 'variants' => fn ($query) => $query->available()->priced()->orderByDesc('is_default')->orderBy('id')])
            ->loadCount(['media as photos_count' => fn (Builder $media) => $media->where('type', 'image')
                ->whereIn('verification_status', ['verified', 'source_verified', 'manual'])]);

        return $products->mapWithKeys(function (Product $product): array {
            $variant = $product->variants->first();

            return [(string) $product->id => implode(' · ', array_filter([
                '#'.$product->id.' '.$product->title,
                $product->brand?->name,
                match (true) {
                    $variant !== null => number_format((float) $variant->price, 0, ',', ' ').' '.($variant->currency ?: 'CZK'),
                    $product->hasPricedVariant() => __('конфигурация с ценой выключена'),
                    default => __('без цены'),
                },
                $product->isOnSale() ? __('в продаже') : __('снят с продажи'),
                $product->notShownReason() === Product::SOLD_OUT ? __('нет в наличии') : null,
                $product->photos_count > 0 ? __('с фото') : __('без фото'),
            ]))];
        })->all();
    }
}
