<?php

namespace App\Filament\Schemas;

use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Filament\Support\ActionErrors;
use App\Filament\Support\ConfigurationOptions;
use App\Filament\Support\NoticeLines;
use App\Filament\Support\SiteNotice;
use App\Models\StockUnit;
use App\Services\Catalog\SiteChange;
use App\Services\Catalog\StockUnits;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * A write-off written in one step (decision of 2026-12-12): items that left the stock without a sale - lost, broken,
 * used for parts, not found when the shelf was counted - with why and when. It stands beside the sale wherever the
 * sale stands, because it is the other way an item leaves: a quantity lowered by hand records a sale, and a missing
 * item recorded as sold is money the shop never got. One definition for every place: the product's page and the
 * lists of the stock.
 */
final class WriteOffAction
{
    /**
     * The reasons offered while one is typed; any other may be written.
     *
     * @return list<string>
     */
    public static function reasons(): array
    {
        return [__('Сломана'), __('Потеряна'), __('Не найдена при пересчёте'), __('Ушла на запчасти'), __('Брак, возвращена поставщику')];
    }

    /**
     * On a unit's row in the product's table of units, beside «Продать»: that very unit. Drawn as the row's own
     * small button with a hint, where the bin of a row stands: the table has no room for a second word.
     */
    public static function forUnit(): Action
    {
        $unit = fn (array $arguments, Repeater $component): ?StockUnit => StockUnit::query()->find(SaleAction::idOfRow($arguments, $component));

        return self::window(Action::make('writeOffUnit')->iconButton()->size(Size::Small)->tooltip(__('Списать')))
            ->visible(fn (array $arguments, Repeater $component): bool => SaleAction::idOfRow($arguments, $component) !== null)
            ->modalHeading(fn (array $arguments, Repeater $component): string => __('Списать штуку :code', ['code' => $unit($arguments, $component)?->code]))
            ->schema(self::fields())
            ->action(function (array $data, array $arguments, Repeater $component) use ($unit): void {
                $found = $unit($arguments, $component);
                $site = SiteChange::ofUnits([$found?->id]);
                self::done($found === null ? 0 : app(StockUnits::class)->writeOff($found, $data), $site);
            });
    }

    /**
     * In the header of a configuration's block on the product page, beside «Продать» and «Новая закупка»: how many
     * items, and which ones when it matters. Only a saved configuration with something in stock has it.
     */
    public static function forVariant(): Action
    {
        return self::window(Action::make('writeOffVariant')->button()->size(Size::Small))
            ->visible(fn (array $arguments, Repeater $component): bool => SaleAction::idOfRow($arguments, $component) !== null
                && (int) (($component->getRawState() ?? [])[$arguments['item'] ?? '']['quantity'] ?? 0) > 0)
            ->modalHeading(__('Списание'))
            ->schema(fn (array $arguments, Repeater $component): array => [
                TextInput::make('quantity')->label(__('Сколько штук'))->integer()->minValue(1)->required(),
                // Two near-identical items are two units with their own purchase: naming the one that is gone keeps the books true.
                Select::make('unit_ids')->label(__('Какие именно штуки'))->multiple()->placeholder(__('любые'))
                    ->options(fn (): array => ConfigurationOptions::units(SaleAction::idOfRow($arguments, $component)))
                    ->helperText(__('Если не выбрать, уйдут штуки, о которых ничего не записано, затем самые старые.'))
                    ->live()
                    ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                        if (count((array) $state) > (int) $get('quantity')) {
                            $set('quantity', count((array) $state));
                        }
                    }),
                ...self::fields(),
            ])
            ->fillForm(['quantity' => 1, 'unit_ids' => [], 'at' => now()->toDateString()])
            ->action(function (array $data, array $arguments, Repeater $component, mixed $livewire): void {
                $site = SiteChange::ofLines([['variant_id' => SaleAction::idOfRow($arguments, $component)]]);
                try {
                    $units = app(StockUnits::class)->writeOffSome(
                        ['variant_id' => SaleAction::idOfRow($arguments, $component), 'quantity' => $data['quantity'] ?? 1, 'unit_ids' => $data['unit_ids'] ?? []], $data);
                } catch (ValidationException $exception) {
                    throw ActionErrors::under($livewire, $exception);
                }
                self::done($units->count(), $site);
            });
    }

    /** In a unit's own menu in the lists of the stock; a unit in stock only. */
    public static function forRecord(): Action
    {
        return self::window(Action::make('writeOff'))
            ->visible(fn (StockUnit $record): bool => $record->status === StockUnit::IN_STOCK)
            ->modalHeading(fn (StockUnit $record): string => __('Списать штуку :code', ['code' => $record->code]))
            ->schema(self::fields())
            ->action(function (StockUnit $record, array $data): void {
                $site = SiteChange::ofUnits([$record->id]);
                self::done(app(StockUnits::class)->writeOff($record, $data), $site);
            });
    }

    /** For the units ticked in a list of the stock; the ones that already left are passed by. */
    public static function bulk(): BulkAction
    {
        $action = self::window(BulkAction::make('writeOffUnits'))
            ->modalHeading(__('Списать отмеченные штуки'))
            ->schema(self::fields())
            ->action(function (Collection $records, array $data): void {
                $site = SiteChange::ofUnits($records->modelKeys());
                self::done(app(StockUnits::class)->writeOff($records, $data), $site);
            });
        assert($action instanceof BulkAction);

        return $action->deselectRecordsAfterCompletion();
    }

    /**
     * Why and when. The rule that there is a why is `StockUnits::whyWrittenOff()`; the field says it before the press.
     *
     * @return list<Component>
     */
    public static function fields(): array
    {
        return [
            TextInput::make('reason')->label(__('Причина'))->required()->maxLength(255)->datalist(self::reasons())
                ->placeholder(__('сломана, потеряна, не найдена при пересчёте…')),
            DatePicker::make('at')->label(__('Дата списания'))->maxDate(now())->default(now()->toDateString())->required(),
        ];
    }

    /**
     * What every window of a write-off says before it runs: what goes, and that it is not a sale.
     *
     * @template TAction of Action
     *
     * @param  TAction  $action
     * @return TAction
     */
    private static function window(Action $action): Action
    {
        return $action->label(__('Списать'))->icon(Heroicon::OutlinedArchiveBoxXMark)->color('gray')
            ->modalDescription(__('Штука уходит из наличия без продажи: в выручку и прибыль она не попадает, её закупка считается списанной. Количество на сайте уменьшится само. Вернуть её можно в «Единицах склада».'))
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel(__('Списать'));
    }

    /** How many left, and whether the site stopped showing their product with the last of them (decision of 2026-12-23). */
    private static function done(int $written, SiteChange $site): void
    {
        if ($written === 0) {
            Notification::make()->warning()->title(__('Списывать нечего: этих штук нет в наличии.'))->send();

            return;
        }
        Notification::make()->success()->title(__('Списано: :count шт.', ['count' => $written]))
            ->body(NoticeLines::body(SiteNotice::lines($site)))
            ->actions([Action::make('open')->label(__('Открыть списанные'))->url(StockUnitResource::getUrl('index', ['tab' => StockUnit::WRITTEN_OFF]))])
            ->send();
    }
}
