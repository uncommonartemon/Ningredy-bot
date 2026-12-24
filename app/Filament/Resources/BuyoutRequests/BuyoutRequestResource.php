<?php

namespace App\Filament\Resources\BuyoutRequests;

use App\Filament\Clusters\Stock;
use App\Filament\Resources\BuyoutRequests\Pages\ListBuyoutRequests;
use App\Filament\Resources\BuyoutRequests\Pages\ViewBuyoutRequest;
use App\Filament\Resources\LocalizedResource as Resource;
use App\Filament\Support\NoticeLines;
use App\Models\BuyoutRequest;
use App\Services\Catalog\ProductSearch;
use App\Services\Support\MailLink;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;

/**
 * What people offer to the shop from the buyout page (decision of 2026-12-23). A request comes from the page only; here it
 * is read, answered - a price, a refusal, a purchase - and deleted. Writing or calling the person is done by hand: the
 * contact stands as links.
 */
class BuyoutRequestResource extends Resource
{
    protected static ?string $model = BuyoutRequest::class;

    protected static ?string $slug = 'buyout-requests';

    protected static ?string $navigationLabel = 'Заявки на выкуп';

    protected static ?string $modelLabel = 'заявка на выкуп';

    protected static ?string $pluralModelLabel = 'заявки на выкуп';

    protected static ?string $cluster = Stock::class;

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'number';

    protected static ?int $globalSearchSort = 12;

    public static function getNavigationBadge(): ?string
    {
        $new = BuyoutRequest::query()->where('status', BuyoutRequest::NEW)->count();

        return $new > 0 ? (string) $new : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return __('Новые заявки');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /** By the number a person names on the phone, by what is offered and by the person. */
    public static function getGloballySearchableAttributes(): array
    {
        return ['number', 'model', 'name', 'phone', 'email'];
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return [__('Что предлагают') => $record->model, __('Статус') => self::statuses()[$record->status] ?? $record->status];
    }

    /** @return array<string, string> */
    public static function statuses(): array
    {
        return [BuyoutRequest::NEW => __('Новая'), BuyoutRequest::OFFERED => __('Цена предложена'),
            BuyoutRequest::BOUGHT => __('Выкуплено'), BuyoutRequest::DECLINED => __('Отказ')];
    }

    /** @return array<string, string> */
    public static function kinds(): array
    {
        return ['notebook' => __('Ноутбук'), 'phone' => __('Телефон'), 'tablet' => __('Планшет'), 'computer' => __('Компьютер'),
            'monitor' => __('Монитор'), 'component' => __('Комплектующие'), 'other' => __('Другое')];
    }

    /** @return array<string, string> */
    public static function conditions(): array
    {
        return ['works' => __('Работает'), 'defects' => __('С дефектами'), 'broken' => __('Не работает')];
    }

    /** @return array<string, string> */
    public static function handovers(): array
    {
        return [BuyoutRequest::POST => __('Почтой'), BuyoutRequest::PERSON => __('Лично')];
    }

    /** @return array<string, string> */
    public static function ages(): array
    {
        return ['under_1' => __('Меньше года'), '1_3' => __('1–3 года'), '3_5' => __('3–5 лет'), 'over_5' => __('Больше 5 лет'), 'unknown' => __('Человек не знает')];
    }

    /** @return array<string, string> */
    public static function extras(): array
    {
        return ['charger' => __('Зарядка'), 'box' => __('Коробка'), 'receipt' => __('Чек о покупке')];
    }

    /** @return array<string, string> */
    public static function accounts(): array
    {
        return ['yes' => __('Вышел, блокировки нет'), 'no' => __('Ещё не вышел'), 'unknown' => __('Не знает, вышел ли')];
    }

    /** @return array<string, string> */
    public static function replies(): array
    {
        return ['call' => __('Позвонить'), 'message' => __('Написать сообщение'), 'email' => __('Написать на почту')];
    }

    /** One of the request's details in words, or null when the person did not say it. */
    private static function detail(BuyoutRequest $record, string $name): ?string
    {
        $said = $record->details[$name] ?? null;

        return match (true) {
            $said === null => null,
            $name === 'age' => self::ages()[$said] ?? null,
            $name === 'accounts' => self::accounts()[$said] ?? null,
            $name === 'extras' => implode(', ', array_intersect_key(self::extras(), array_flip((array) $said))) ?: null,
            default => (string) $said,
        };
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            BuyoutRequest::NEW => 'warning', BuyoutRequest::OFFERED => 'info', BuyoutRequest::BOUGHT => 'success', default => 'gray',
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('id'))
            ->columns([
                TextColumn::make('number')->label(__('Номер'))->fontFamily(FontFamily::Mono)->copyable()->sortable(['id']),
                TextColumn::make('model')->label(__('Что предлагают'))->wrap()->extraHeaderAttributes(['style' => 'min-width: 10rem'])
                    ->description(fn (BuyoutRequest $record): string => implode(' · ', array_filter([self::kinds()[$record->kind] ?? $record->kind,
                        $record->quantity > 1 ? __(':count шт.', ['count' => $record->quantity]) : null, self::detail($record, 'age'), self::detail($record, 'extras')]))),
                TextColumn::make('condition')->label(__('Состояние'))->badge()
                    ->formatStateUsing(fn (string $state): string => self::conditions()[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'works' => 'success', 'defects' => 'warning', default => 'danger',
                    })
                    // What is locked to an account cannot be sold on: seen before the price is named.
                    ->description(fn (BuyoutRequest $record): ?string => ($record->details['accounts'] ?? null) === 'no' ? self::accounts()['no'] : null),
                // The two prices and the way with the town stand in one column each: the row's buttons stay in sight.
                TextColumn::make('price')->label(__('Хочет получить'))->money('CZK', decimalPlaces: 0)->alignEnd()->placeholder('—')->sortable()
                    ->description(fn (BuyoutRequest $record): ?string => $record->offer_price === null ? null
                        : __('наша цена: :price', ['price' => Number::currency($record->offer_price, 'CZK', app()->getLocale(), 0)])),
                TextColumn::make('handover')->label(__('Передача'))
                    ->formatStateUsing(fn (string $state): string => self::handovers()[$state] ?? $state)
                    ->description(fn (BuyoutRequest $record): ?string => implode(' · ', array_filter([$record->city, self::replies()[$record->reply ?? ''] ?? null])) ?: null),
                TextColumn::make('created_at')->label(__('Дата'))->date('d.m.Y')->dateTimeTooltip('d.m.Y H:i')->sortable(),
                // On the other tabs the tab itself says it.
                TextColumn::make('status')->label(__('Статус'))->badge()
                    ->visible(fn (ListBuyoutRequests $livewire): bool => $livewire->activeTab === 'all')
                    ->formatStateUsing(fn (string $state): string => self::statuses()[$state] ?? $state)
                    ->color(fn (string $state): string => self::statusColor($state)),
            ])
            ->searchable()
            ->searchUsing(function (Builder $query, string $search): Builder {
                // What a person typed is signs, not wildcards, as in the search of products.
                $has = ProductSearch::has(trim($search));

                return $query->where(function (Builder $any) use ($has): void {
                    foreach (['number', 'model', 'name', 'phone', 'email', 'city', 'note'] as $index => $column) {
                        $has($any, $column, $index === 0 ? 'and' : 'or');
                    }
                });
            })
            ->searchPlaceholder(__('Номер, модель, имя, телефон, почта, город'))
            ->recordActions([ViewAction::make()->iconButton(), ActionGroup::make(self::answers())])
            ->emptyStateIcon(Heroicon::OutlinedInboxArrowDown)
            ->emptyStateHeading(__('Заявок нет'))
            ->emptyStateDescription(__('Заявки приходят со страницы выкупа. Её адрес, контакты и предпросмотр — в «Настройки → Выкуп».'));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Что предлагают'))->columns(['default' => 1, 'sm' => 2, 'lg' => 4])->columnSpanFull()->schema([
                TextEntry::make('model')->label(__('Марка и модель'))->copyable(),
                TextEntry::make('kind')->label(__('Вид техники'))->formatStateUsing(fn (string $state): string => self::kinds()[$state] ?? $state),
                TextEntry::make('condition')->label(__('Состояние'))->formatStateUsing(fn (string $state): string => self::conditions()[$state] ?? $state),
                TextEntry::make('price')->label(__('Хочет получить'))->money('CZK', decimalPlaces: 0)->placeholder(__('не указано')),
                TextEntry::make('quantity')->label(__('Количество'))->formatStateUsing(fn (int $state): string => __(':count шт.', ['count' => $state])),
                TextEntry::make('age')->label(__('Возраст'))->state(fn (BuyoutRequest $record): ?string => self::detail($record, 'age'))->placeholder(__('не указано')),
                TextEntry::make('extras')->label(__('В комплекте'))->state(fn (BuyoutRequest $record): ?string => self::detail($record, 'extras'))->placeholder(__('не указано')),
                TextEntry::make('accounts')->label(__('Аккаунты и блокировка'))->state(fn (BuyoutRequest $record): ?string => self::detail($record, 'accounts'))->placeholder(__('не указано')),
                TextEntry::make('specs')->label(__('Параметры'))->state(fn (BuyoutRequest $record): ?string => self::detail($record, 'specs'))->placeholder('—')->columnSpanFull(),
                TextEntry::make('description')->label(__('Описание'))->placeholder('—')->columnSpanFull()->formatStateUsing(self::inLines(...)),
                // The pictures lie on a private disk: the admin's own address gives them out.
                ImageEntry::make('photos')->label(__('Фото'))->placeholder(__('Фото не приложены'))->columnSpanFull()->imageHeight(160)
                    ->state(fn (BuyoutRequest $record): array => self::photoAddresses($record))
                    ->url(fn (?string $state): ?string => $state)->openUrlInNewTab(),
            ]),
            Section::make(__('Кто предлагает'))->columns(['default' => 1, 'sm' => 2, 'lg' => 3])->columnSpanFull()->schema([
                TextEntry::make('name')->label(__('Имя')),
                TextEntry::make('phone')->label(__('Телефон'))->placeholder('—')->color('primary')
                    ->url(fn (?string $state): ?string => $state === null ? null : 'tel:'.preg_replace('/[^\d+]/', '', $state)),
                TextEntry::make('email')->label(__('Почта'))->placeholder('—')->color('primary')
                    ->url(fn (?string $state): ?string => $state === null ? null : MailLink::to($state)),
                TextEntry::make('reply')->label(__('Как ответить'))->placeholder(__('не указано'))
                    ->formatStateUsing(fn (string $state): string => self::replies()[$state] ?? $state),
                TextEntry::make('city')->label(__('Город'))->placeholder('—'),
                TextEntry::make('handover')->label(__('Передача'))->formatStateUsing(fn (string $state): string => self::handovers()[$state] ?? $state),
                TextEntry::make('lang')->label(__('Язык заявки'))->formatStateUsing(fn (string $state): string => (string) trans('buyout.language', [], $state)),
            ]),
            Section::make(__('Наш ответ'))->columns(['default' => 1, 'sm' => 2, 'lg' => 4])->columnSpanFull()->schema([
                TextEntry::make('status')->label(__('Статус'))->badge()
                    ->formatStateUsing(fn (string $state): string => self::statuses()[$state] ?? $state)
                    ->color(fn (string $state): string => self::statusColor($state)),
                TextEntry::make('offer_price')->label(__('Наша цена'))->money('CZK', decimalPlaces: 0)->placeholder('—'),
                TextEntry::make('created_at')->label(__('Получено'))->dateTime('d.m.Y H:i'),
                TextEntry::make('updated_at')->label(__('Последнее изменение'))->dateTime('d.m.Y H:i'),
                TextEntry::make('note')->label(__('Заметка'))->placeholder('—')->columnSpanFull()->formatStateUsing(self::inLines(...)),
            ]),
        ]);
    }

    /** A text somebody wrote in lines, shown in the same lines. */
    private static function inLines(string $state): HtmlString
    {
        return new HtmlString(nl2br(e($state)));
    }

    /** @return list<string> */
    public static function photoAddresses(BuyoutRequest $record): array
    {
        return array_map(fn (int $photo): string => route('filament.admin.buyout.photo', ['request' => $record->id, 'photo' => $photo]),
            array_keys($record->photoNames()));
    }

    /**
     * What the shop does with a request, for a row of the list and for the request's page alike.
     *
     * @return list<Action>
     */
    public static function answers(): array
    {
        return [
            Action::make('offer')->label(__('Предложить цену'))->icon(Heroicon::OutlinedBanknotes)
                ->visible(fn (BuyoutRequest $record): bool => $record->status !== BuyoutRequest::BOUGHT)
                ->modalHeading(fn (BuyoutRequest $record): string => __('Цена по заявке :number', ['number' => $record->number]))
                ->modalDescription(__('Цена и заметка остаются в заявке. Человеку они сами не уходят: напишите или позвоните ему по контакту из заявки.'))
                ->modalSubmitActionLabel(__('Записать цену'))
                ->fillForm(fn (BuyoutRequest $record): array => ['offer_price' => $record->offer_price, 'note' => $record->note])
                ->schema([
                    TextInput::make('offer_price')->label(__('Наша цена'))->suffix('Kč')->numeric()->minValue(0)->maxValue(9999999999.99)->required(),
                    self::noteField(__('Заметка')),
                ])
                ->action(fn (BuyoutRequest $record, array $data) => self::write($record,
                    ['status' => BuyoutRequest::OFFERED, 'offer_price' => $data['offer_price'], 'note' => $data['note'] ?? null], __('Цена записана'))),
            Action::make('bought')->label(__('Выкуплено'))->icon(Heroicon::OutlinedCheckCircle)->color('success')
                ->visible(fn (BuyoutRequest $record): bool => $record->status !== BuyoutRequest::BOUGHT)
                ->action(fn (BuyoutRequest $record) => self::write($record, ['status' => BuyoutRequest::BOUGHT], __('Отмечено как выкупленное'),
                    __('Саму вещь запишите на склад отдельно, в «Закупках».'))),
            Action::make('decline')->label(__('Отказать'))->icon(Heroicon::OutlinedNoSymbol)->color('gray')
                ->visible(fn (BuyoutRequest $record): bool => ! in_array($record->status, [BuyoutRequest::DECLINED, BuyoutRequest::BOUGHT], true))
                ->modalHeading(fn (BuyoutRequest $record): string => __('Отказ по заявке :number', ['number' => $record->number]))
                ->modalDescription(__('Причина остаётся в заметке заявки, человеку она не отправляется. Через двенадцать месяцев без изменений заявка удалится сама вместе с фото.'))
                ->modalSubmitActionLabel(__('Отказать'))
                ->fillForm(fn (BuyoutRequest $record): array => ['note' => $record->note])
                ->schema([self::noteField(__('Причина'))->required()])
                ->action(fn (BuyoutRequest $record, array $data) => self::write($record,
                    ['status' => BuyoutRequest::DECLINED, 'note' => $data['note']], __('Отказ записан'))),
            Action::make('backToNew')->label(__('Вернуть в новые'))->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')
                ->visible(fn (BuyoutRequest $record): bool => $record->status !== BuyoutRequest::NEW)
                ->action(fn (BuyoutRequest $record) => self::write($record, ['status' => BuyoutRequest::NEW], __('Заявка снова среди новых'))),
            DeleteAction::make()
                ->modalHeading(fn (BuyoutRequest $record): string => __('Удалить заявку :number?', ['number' => $record->number]))
                ->modalDescription(__('Заявка исчезнет вместе с фото и контактом человека, вернуть её нельзя. Склад и закупки не изменятся.'))
                ->modalSubmitActionLabel(__('Удалить')),
        ];
    }

    private static function noteField(string $label): Textarea
    {
        return Textarea::make('note')->label($label)->rows(3)->maxLength(2000);
    }

    /** @param  array<string, mixed>  $values */
    private static function write(BuyoutRequest $record, array $values, string $done, ?string $next = null): void
    {
        $record->update($values);
        Notification::make()->success()->title($done)->body(NoticeLines::body([$record->number.' · '.$record->model, $next]))->send();
    }

    public static function getPages(): array
    {
        return ['index' => ListBuyoutRequests::route('/'), 'view' => ViewBuyoutRequest::route('/{record}')];
    }
}
