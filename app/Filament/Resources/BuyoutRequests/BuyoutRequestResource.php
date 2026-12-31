<?php

namespace App\Filament\Resources\BuyoutRequests;

use App\Filament\Clusters\Stock;
use App\Filament\Resources\BuyoutRequests\Pages\ListBuyoutRequests;
use App\Filament\Resources\BuyoutRequests\Pages\ViewBuyoutRequest;
use App\Filament\Resources\LocalizedResource as Resource;
use App\Filament\Support\NoticeLines;
use App\Filament\Support\SearchHint;
use App\Models\BuyoutRequest;
use App\Services\Buyout\BuyoutLink;
use App\Services\Buyout\BuyoutProgress;
use App\Services\Catalog\ProductSearch;
use App\Services\Support\MailLink;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Hidden;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;

/**
 * What people offer to the shop from the buyout page (decision of 2026-12-23). A request comes from the page only; here it
 * is read, answered - a price, a refusal, a purchase - and deleted. The seller sees the answer on the page of the secret link
 * (decision of 2026-12-24); writing or calling the person, with that link, is done by hand: the contact stands as links.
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
            BuyoutRequest::AGREED => __('Продавец согласен'), BuyoutRequest::ARRIVED => __('Техника у нас'),
            BuyoutRequest::BOUGHT => __('Выкуплено'), BuyoutRequest::DECLINED => __('Отказ'), BuyoutRequest::WITHDRAWN => __('Продавец отказался')];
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

    /** What the seller did last on the request's page, in words. */
    private static function sellerSaid(BuyoutRequest $record): ?string
    {
        return match ($record->seller_answer) {
            BuyoutRequest::SAID_YES => __('Согласился с ценой'), BuyoutRequest::SAID_NO => __('Отказался от цены'),
            BuyoutRequest::TOOK_BACK => __('Отозвал заявку'), default => null,
        };
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            BuyoutRequest::NEW => 'warning', BuyoutRequest::OFFERED => 'info', BuyoutRequest::AGREED, BuyoutRequest::ARRIVED => 'primary', BuyoutRequest::BOUGHT => 'success', default => 'gray',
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
            ->searchPlaceholder(SearchHint::typed(BuyoutRequest::class))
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
                TextEntry::make('offer_price')->label(__('Наша цена'))->money('CZK', decimalPlaces: 0)->placeholder('—')
                    // The day is the one the seller's page shows.
                    ->helperText(fn (BuyoutRequest $record): ?string => $record->status !== BuyoutRequest::OFFERED || ($day = BuyoutProgress::lastDay($record)) === null ? null
                        : ($day->isPast() ? __('Срок цены вышел :date', ['date' => $day->format('d.m.Y')]) : __('Действует до :date', ['date' => $day->format('d.m.Y')]))),
                TextEntry::make('created_at')->label(__('Получено'))->dateTime('d.m.Y H:i'),
                TextEntry::make('updated_at')->label(__('Последнее изменение'))->dateTime('d.m.Y H:i'),
                TextEntry::make('seller_message')->label(__('Сообщение продавцу'))->placeholder('—')->columnSpanFull()->formatStateUsing(self::inLines(...)),
                TextEntry::make('note')->label(__('Заметка'))->placeholder('—')->columnSpanFull()->formatStateUsing(self::inLines(...))
                    ->helperText(__('Заметку продавец не видит.')),
            ]),
            Section::make(__('Страница продавца'))->columns(['default' => 1, 'lg' => 3])->columnSpanFull()
                ->description(__('По этой ссылке продавец видит статус, цену и сообщение и сам отвечает. Отправьте её вместе с ценой. Кто знает ссылку, может ответить за продавца.'))
                ->schema([
                    TextEntry::make('link')->label(__('Ссылка'))->columnSpan(['default' => 1, 'lg' => 2])->state(fn (BuyoutRequest $record): ?string => BuyoutLink::address($record))
                        ->placeholder(__('Появится, когда у страницы выкупа будет домен'))->fontFamily(FontFamily::Mono)->copyable()->copyMessage(__('Ссылка скопирована')),
                    TextEntry::make('seller_answer')->label(__('Ответ продавца'))->state(fn (BuyoutRequest $record): ?string => self::sellerSaid($record))->placeholder('—'),
                    TextEntry::make('seller_reason')->label(__('Причина продавца'))->columnSpanFull()->formatStateUsing(self::inLines(...))
                        ->visible(fn (BuyoutRequest $record): bool => $record->seller_reason !== null),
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
                ->modalDescription(__('Цена и сообщение сразу видны на странице продавца, срок цены считается с сегодняшнего дня. Сам сайт ничего не отправляет: пошлите продавцу ссылку из заявки или позвоните.'))
                ->modalSubmitActionLabel(__('Записать цену'))
                ->fillForm(fn (BuyoutRequest $record): array => ['offer_price' => $record->offer_price, 'seller_message' => $record->seller_message, 'note' => $record->note, 'seen' => $record->status])
                ->schema([
                    TextInput::make('offer_price')->label(__('Наша цена'))->suffix('Kč')->numeric()->minValue(0)->maxValue(9999999999.99)->required(),
                    self::messageField(),
                    self::noteField(__('Заметка'))->helperText(__('Заметку продавец не видит.')),
                    Hidden::make('seen'),
                ])
                ->action(fn (BuyoutRequest $record, array $data) => self::write($record,
                    // The day is written each time: the same price named again stands for its whole term again.
                    ['status' => BuyoutRequest::OFFERED, 'offer_price' => $data['offer_price'], 'offered_at' => now(),
                        'seller_message' => $data['seller_message'] ?? null, 'note' => $data['note'] ?? null], __('Цена записана'), seen: $data['seen'] ?? null)),
            // Also while the price is only offered: a seller may agree on the phone and send the thing.
            Action::make('arrived')->label(__('Техника у нас'))->icon(Heroicon::OutlinedInboxArrowDown)
                ->visible(fn (BuyoutRequest $record): bool => $record->arrived_at === null && in_array($record->status, [BuyoutRequest::OFFERED, BuyoutRequest::AGREED], true))
                ->action(fn (BuyoutRequest $record) => self::write($record, ['status' => BuyoutRequest::ARRIVED], __('Отмечено: техника у нас'),
                    __('Если после проверки цена другая, предложите её заново: продавец ответит на своей странице.'))),
            Action::make('bought')->label(__('Выкуплено'))->icon(Heroicon::OutlinedCheckCircle)->color('success')
                ->visible(fn (BuyoutRequest $record): bool => $record->status !== BuyoutRequest::BOUGHT)
                ->action(fn (BuyoutRequest $record) => self::write($record, ['status' => BuyoutRequest::BOUGHT], __('Отмечено как выкупленное'),
                    __('Продавец видит «выкуплено и оплачено». Саму вещь запишите на склад отдельно, в «Закупках».'))),
            Action::make('decline')->label(__('Отказать'))->icon(Heroicon::OutlinedNoSymbol)->color('gray')
                ->visible(fn (BuyoutRequest $record): bool => ! in_array($record->status, [BuyoutRequest::DECLINED, BuyoutRequest::BOUGHT, BuyoutRequest::WITHDRAWN], true))
                ->modalHeading(fn (BuyoutRequest $record): string => __('Отказ по заявке :number', ['number' => $record->number]))
                ->modalDescription(__('Страница продавца скажет, что мы не выкупаем, и покажет сообщение, если вы его напишете. Причина остаётся в заметке, продавец её не видит. Через двенадцать месяцев без изменений заявка удалится сама вместе с фото, если техника к нам не приходила.'))
                ->modalSubmitActionLabel(__('Отказать'))
                ->fillForm(fn (BuyoutRequest $record): array => ['note' => $record->note, 'seller_message' => $record->seller_message, 'seen' => $record->status])
                ->schema([self::noteField(__('Причина'))->required(), self::messageField(), Hidden::make('seen')])
                ->action(fn (BuyoutRequest $record, array $data) => self::write($record,
                    ['status' => BuyoutRequest::DECLINED, 'note' => $data['note'], 'seller_message' => $data['seller_message'] ?? null], __('Отказ записан'), seen: $data['seen'] ?? null)),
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

    private static function messageField(): Textarea
    {
        return Textarea::make('seller_message')->label(__('Сообщение продавцу'))->rows(3)->maxLength(1000)
            ->helperText(__('Необязательно. Продавец увидит его на своей странице.'));
    }

    /**
     * The seller may answer while a window of the admin is open. `seen` is the status that window was opened with: when it is
     * another one by now, nothing is written over the answer.
     *
     * @param  array<string, mixed>  $values
     */
    private static function write(BuyoutRequest $record, array $values, string $done, ?string $next = null, ?string $seen = null): void
    {
        $written = DB::transaction(function () use ($record, $values, $seen): bool {
            $now = BuyoutRequest::query()->lockForUpdate()->findOrFail($record->id);

            return $now->status === ($seen ?? $record->status) && $now->update($values);
        });
        $record->refresh();
        if (! $written) {
            Notification::make()->warning()->title(__('Не записано: заявка изменилась'))
                ->body(NoticeLines::body([$record->number.' · '.(self::statuses()[$record->status] ?? $record->status), __('Посмотрите ответ продавца и решите заново.')]))->send();

            return;
        }
        Notification::make()->success()->title($done)->body(NoticeLines::body([$record->number.' · '.$record->model, $next]))->send();
    }

    public static function getPages(): array
    {
        return ['index' => ListBuyoutRequests::route('/'), 'view' => ViewBuyoutRequest::route('/{record}')];
    }
}
