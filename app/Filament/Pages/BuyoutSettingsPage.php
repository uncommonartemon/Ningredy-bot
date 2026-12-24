<?php

namespace App\Filament\Pages;

use App\Filament\Clusters\Settings;
use App\Filament\Pages\LocalizedPage as Page;
use App\Services\Buyout\BuyoutSite;
use Filament\Actions\Action;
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

/** The buyout page's own facts (decision of 2026-12-23): who buys, how to reach them, where to bring things. */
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
                    TextInput::make('phone')->label(__('Телефон'))->tel()->maxLength(BuyoutSite::LINES['phone']),
                    TextInput::make('email')->label(__('Почта'))->maxLength(BuyoutSite::LINES['email']),
                ]),
        ])->statePath('data');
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
