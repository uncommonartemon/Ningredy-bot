<?php

namespace App\Filament\Pages;

use App\Filament\Clusters\Settings;
use App\Filament\Pages\LocalizedPage as Page;
use App\Filament\Resources\BuyoutRequests\BuyoutRequestResource;
use App\Services\Buyout\BuyoutSite;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;

/**
 * The buyout page's own facts (decision of 2026-12-23): who buys, how to reach them, where to bring things; and its terms
 * (decision of 2026-12-24), each said on the page only when it is set here.
 */
class BuyoutSettingsPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $slug = 'buyout-settings';

    protected static ?string $navigationLabel = 'Выкуп';

    protected static ?string $title = 'Выкуп';

    protected static ?string $cluster = Settings::class;

    protected static ?int $navigationSort = 6;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill(BuyoutSite::get());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')->label(__('Предпросмотр'))->icon(Heroicon::OutlinedEye)->color('gray')
                ->url(route('filament.admin.buyout.preview'))->openUrlInNewTab(),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Страница'))->columns(['default' => 1, 'lg' => 2])->schema([
                TextEntry::make('host')->label(__('Домен'))
                    ->state(fn (): string => BuyoutSite::host() ?? __('Не задан: впишите BUYOUT_HOST в .env на сервере. До этого страницу видно только в предпросмотре.')),
                TextEntry::make('state')->label(__('Форма'))->badge()
                    ->state(fn (): string => self::formState())->color(fn (): string => BuyoutSite::forPage()['open'] ? 'success' : 'warning'),
                TextInput::make('name')->label(__('Название сайта'))->maxLength(BuyoutSite::LINES['name'])->placeholder(trans('buyout.brand', [], 'cs'))
                    ->helperText(__('Стоит вверху страницы вместо логотипа. Пока пусто, там «Výkup techniky».')),
                Toggle::make('closed')->label(__('Не принимать заявки'))->inline(false)
                    ->helperText(__('Страница остаётся, вместо формы стоит строка о том, что она закрыта.')),
            ]),
            Section::make(__('Кто выкупает'))
                ->description(__('Это видят посетители внизу страницы и в тексте о персональных данных. Форма открывается, когда заполнены имя и телефон или почта.'))
                ->columns(['default' => 1, 'lg' => 2])->schema([
                    TextInput::make('legal_name')->label(__('Название фирмы или имя предпринимателя'))->maxLength(BuyoutSite::LINES['legal_name']),
                    TextInput::make('company_id')->label('IČO')->maxLength(BuyoutSite::LINES['company_id']),
                    TextInput::make('legal_address')->label(__('Юридический адрес'))->maxLength(BuyoutSite::LINES['legal_address']),
                    TextInput::make('visits')->label(__('Куда привозить технику'))->maxLength(BuyoutSite::LINES['visits'])
                        ->helperText(__('Если пусто, страница предлагает только почту.')),
                    TextInput::make('parcels')->label(__('Куда слать посылки'))->maxLength(BuyoutSite::LINES['parcels'])
                        ->helperText(__('Продавец видит этот адрес на своей странице, только когда согласился с ценой. Пусто — страница говорит, что адрес будет в нашем ответе.')),
                    TextInput::make('phone')->label(__('Телефон'))->tel()->maxLength(BuyoutSite::LINES['phone']),
                    TextInput::make('email')->label(__('Почта'))->maxLength(BuyoutSite::LINES['email']),
                    TextInput::make('whatsapp')->label('WhatsApp')->tel()->maxLength(BuyoutSite::LINES['whatsapp'])->placeholder('+420 777 000 111')
                        ->helperText(__('Номер с кодом страны. Кнопка WhatsApp появится над формой и внизу страницы. Пусто — кнопки нет.')),
                    TextInput::make('telegram')->label('Telegram')->maxLength(BuyoutSite::LINES['telegram'])->placeholder('@vykup')
                        ->helperText(__('Имя пользователя. Кнопка Telegram появится там же. Пусто — кнопки нет.')),
                ]),
            Section::make(__('Условия'))
                ->description(__('Каждое поле — обещание продавцу: страница говорит его сама, на трёх языках. Пустое поле — страница об этом молчит.'))
                ->columns(['default' => 1, 'lg' => 2])->schema([
                    self::number('reply_hours', __('Отвечаем в течение, часов'), __('На странице: «Ответим в течение 24 часов, считаем только рабочие дни».')),
                    self::number('offer_days', __('Предложенная цена действует, дней'), __('На странице: «Цена, которую мы пришлём, действует 14 дней».')),
                    Select::make('postage')->label(__('Пересылка к нам'))->placeholder(__('Не указано'))
                        ->options(['seller' => __('Платит продавец'), 'shop' => __('Платит магазин'), 'refund' => __('Платит продавец, магазин возвращает после выкупа')])
                        ->helperText(__('На странице: кто платит за пересылку к нам. Пусто — «кто платит, вы найдёте в нашем ответе с ценой».')),
                    Select::make('return_cost')->label(__('Пересылка обратно, если не договорились после проверки'))->placeholder(__('Не указано'))
                        ->options(['shop' => __('Платит магазин'), 'seller' => __('Платит продавец')])
                        ->helperText(__('На странице: «Если после проверки не договоримся, отправим технику назад», и кто за это платит.')),
                    CheckboxList::make('payout')->label(__('Как платим'))
                        ->options(['cash' => __('Наличными при личной передаче'), 'transfer' => __('Переводом на счёт')])
                        ->helperText(__('На странице: «Платим наличными при личной передаче или переводом на счёт». О наличных страница говорит, только если указано, куда привозить технику.')),
                    self::number('payout_days', __('Платим после проверки в течение, рабочих дней'), __('На странице: «Деньги выплатим в течение 3 рабочих дней после проверки».')),
                    CheckboxList::make('kinds_off')->label(__('Временно не выкупаем'))->columns(['default' => 1, 'sm' => 2])->columnSpanFull()
                        ->options(BuyoutRequestResource::kinds())
                        ->helperText(__('Отмеченное остаётся на странице с пометкой «временно не выкупаем», выбрать его в форме нельзя.')),
                    Repeater::make('examples')->label(__('Сколько мы заплатили'))->columnSpanFull()->defaultItems(0)->maxItems(BuyoutSite::MOST_EXAMPLES)
                        ->addActionLabel(__('Добавить покупку'))->reorderable()
                        ->helperText(__('Только настоящие покупки: что купили и сколько за это заплатили. Блок с ценниками появится на странице, когда их три или больше.'))
                        ->table([TableColumn::make(__('Модель')), TableColumn::make(__('Цена, Kč'))->width('11rem')])
                        ->schema([
                            TextInput::make('model')->label(__('Модель'))->maxLength(BuyoutSite::EXAMPLE_MODEL)->required(),
                            TextInput::make('price')->label(__('Цена, Kč'))->integer()->minValue(1)->maxValue(BuyoutSite::EXAMPLE_PRICE)->required(),
                        ]),
                ]),
        ])->statePath('data');
    }

    private static function number(string $field, string $label, string $says): TextInput
    {
        return TextInput::make($field)->label($label)->integer()->minValue(1)->maxValue(BuyoutSite::NUMBERS[$field])->placeholder(__('Не указано'))
            ->helperText($says.' '.__('От 1 до :most.', ['most' => BuyoutSite::NUMBERS[$field]]));
    }

    /** Whether the page takes requests now, and what it waits for if not; as saved, not as typed. */
    private static function formState(): string
    {
        $site = BuyoutSite::get();

        return match (true) {
            ! BuyoutSite::isReady($site) => __('Закрыта: заполните, кто выкупает, и телефон или почту'),
            $site['closed'] => __('Закрыта вами'),
            default => __('Открыта'),
        };
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('buyout-settings-form')
                ->livewireSubmitHandler('save')
                ->footer([Actions::make([
                    Action::make('saveBuyout')->label(__('Сохранить настройки'))->icon('heroicon-m-check')->submit('save'),
                ])]),
        ]);
    }

    public function save(): void
    {
        try {
            $saved = BuyoutSite::save(array_intersect_key($this->form->getState(), array_flip(BuyoutSite::FIELDS)));
        } catch (InvalidArgumentException $exception) {
            Notification::make()->title(__('Не сохранено'))->body(e($exception->getMessage()))->danger()->send();

            return;
        }
        $this->form->fill($saved);

        Notification::make()->title(__('Настройки сохранены'))->success()->send();
    }
}
