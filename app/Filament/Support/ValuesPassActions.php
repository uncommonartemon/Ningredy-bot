<?php

namespace App\Filament\Support;

use App\Models\AiOperation;
use App\Models\Category;
use App\Services\Catalog\CatalogMap;
use App\Services\Catalog\ValuesPass;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The values of the catalog put in order from the admin (decision of 2026-12-22, `ValuesPass`): one button in the header
 * of the characteristics and a window for each state of the last pass. Nothing waits - which categories to go over; a
 * pass is under way - how far it is; a result waits - its proposals, each ticked. The window turns from one into the next
 * by itself, so the page defines the two that take the place of the first (`ListAttributeDefinitions`).
 */
final class ValuesPassActions
{
    /** The button: opens the window of the state things are in, and starts a pass when nothing waits. */
    public static function button(): Action
    {
        return Action::make('fileValues')->label(__('Свести значения'))->icon('heroicon-o-arrows-pointing-in')->color('gray')
            ->modalHeading(__('Свести значения'))
            ->modalDescription(__('Модель сравнит значения внутри каждой категории и найдёт разные написания одного и того же: это платный запрос на каждую категорию, вместе — несколько минут. Сначала будет список «было → станет»; пока вы его не примените, ничего не изменится.'))
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel(__('Найти разные написания'))
            ->mountUsing(function (Schema $schema, array $arguments, mixed $livewire): void {
                $values = app(ValuesPass::class);
                if ($values->running() !== null) {
                    $livewire->replaceMountedAction('valuesRunning');
                } elseif (! ($arguments['anew'] ?? false) && ($waiting = $values->waiting()) !== null) {
                    $livewire->replaceMountedAction('valuesFound', ['pass' => $waiting->id]);
                } else {
                    $schema->fill(['categories' => []]);
                }
            })
            ->schema([
                Select::make('categories')->label(__('Категории'))->multiple()->searchable()
                    ->options(fn (): array => app(CatalogMap::class)->options())
                    ->placeholder(__('Все категории с товарами'))
                    ->helperText(__('Категория берётся вместе со своими подкатегориями.')),
                Text::make(fn (): string => (string) self::lastTime())->visible(fn (): bool => self::lastTime() !== null),
            ])
            ->action(function (array $data, mixed $livewire): void {
                $slugs = Category::query()->whereIn('id', $data['categories'] ?? [])->pluck('slug')->all();
                if (app(ValuesPass::class)->start($slugs, self::who()) === null) {
                    throw ActionErrors::under($livewire, ValidationException::withMessages(['categories' => __('Здесь нет товаров: сравнивать нечего.')]));
                }
                $livewire->replaceMountedAction('valuesRunning');
            });
    }

    /** While a pass is under way: how far it is. The window asks every few seconds and turns into the result. */
    public static function running(): Action
    {
        return Action::make('valuesRunning')
            ->modalHeading(__('Свести значения'))
            ->modalDescription(__('Модель идёт по категориям. Окно можно закрыть: список «было → станет» будет ждать здесь, до вашего решения ничего не изменится.'))
            ->modalWidth(Width::TwoExtraLarge)
            ->schema([
                Text::make(function (): string {
                    $pass = app(ValuesPass::class)->last();
                    [$done, $of] = $pass === null ? [0, 0] : ValuesPass::progress($pass);

                    return __('Просмотрено категорий: :done из :of.', ['done' => $done, 'of' => $of]);
                })->extraAttributes(['wire:poll.5s' => 'valuesPassMoved']),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Закрыть'));
    }

    /** What was found, each proposal ticked: what stays ticked is written, exactly as it stands here. Closed, the list waits. */
    public static function found(): Action
    {
        return Action::make('valuesFound')
            ->modalHeading(__('Свести значения'))
            ->modalDescription(__('Отмеченное будет переписано во всех товарах категории, и вернуть прежнее написание будет нельзя. Снимите отметку там, где это не одно и то же.'))
            ->modalWidth(Width::FourExtraLarge)
            ->stickyModalFooter()
            ->fillForm(fn (array $arguments): array => ['take' => self::groups($arguments)
                ->mapWithKeys(fn (Collection $proposals, int $index): array => ['c'.$index => array_map(strval(...), $proposals->pluck('number')->all())])->all()])
            ->schema(fn (array $arguments): array => self::proposals($arguments))
            ->modalSubmitActionLabel(__('Применить отмеченное'))
            ->modalCancelActionLabel(__('Закрыть'))
            ->extraModalFooterActions([
                Action::make('findAnew')->label(__('Искать заново'))->color('gray')
                    ->action(fn (mixed $livewire) => $livewire->replaceMountedAction('fileValues', ['anew' => true])),
            ])
            ->action(function (array $data, array $arguments, Action $action, mixed $livewire): void {
                $values = app(ValuesPass::class);
                $pass = $values->waiting();
                if ($pass === null || $pass->id !== (int) ($arguments['pass'] ?? 0)) {
                    // Applied from the chat meanwhile, or looked for anew: the window shows how things stand now.
                    Notification::make()->warning()->title(__('Этот список уже применён или заменён новым'))->send();
                    $livewire->replaceMountedAction('fileValues');

                    return;
                }
                $numbers = array_map(intval(...), array_merge(...array_values((array) ($data['take'] ?? []))));
                if ($numbers === []) {
                    Notification::make()->warning()->title(__('Ничего не отмечено'))->send();
                    $action->halt();
                }
                self::tell($pass, $values->apply($pass, $numbers, self::who()));
            });
    }

    /** @return list<Component> */
    private static function proposals(array $arguments): array
    {
        $pass = self::pass($arguments);
        if ($pass === null) {
            return [];
        }
        $groups = self::groups($arguments);
        $failures = app(ValuesPass::class)->failures($pass);
        $part = fn (string $by, string $heading): Section => Section::make($heading)->compact()
            ->visible($groups->contains(fn (Collection $proposals): bool => $proposals->first()['by'] === $by))
            ->schema($groups->filter(fn (Collection $proposals): bool => $proposals->first()['by'] === $by)
                ->map(fn (Collection $proposals, int $index): CheckboxList => CheckboxList::make('take.c'.$index)
                    ->label($proposals->first()['category_name'])->bulkToggleable()
                    ->options($proposals->mapWithKeys(fn (array $proposal): array => [$proposal['number'] => __(':characteristic: «:from» → «:to», значений: :count',
                        ['characteristic' => $proposal['characteristic'], 'from' => $proposal['from'], 'to' => $proposal['to'], 'count' => $proposal['rows']])])->all()))
                ->values()->all());

        return [
            Text::make(__('Просмотрено категорий: :seen. Можно свести написаний: :count, значений: :values.', ['seen' => count($pass->result['done']),
                'count' => $groups->flatten(1)->count(), 'values' => $groups->flatten(1)->sum('rows')])),
            Callout::make(__('Не просмотрены'))->description(implode('; ', $failures))->warning()->visible($failures !== []),
            $part('model', __('Предложила модель — проверьте')),
            $part('spelling', __('Разница только в пробелах, регистре и знаках')),
        ];
    }

    /**
     * What still waits, in the order of the list's numbers: what the model proposed, a group for each category, and
     * then the same of what differs in signs only.
     *
     * @return Collection<int, Collection<int, array<string, mixed>>>
     */
    private static function groups(array $arguments): Collection
    {
        $pass = self::pass($arguments);

        return $pass === null ? collect() : app(ValuesPass::class)->proposals($pass, ValuesPass::open($pass))
            ->groupBy(fn (array $proposal): string => $proposal['by'].' '.$proposal['category'])->values();
    }

    private static function pass(array $arguments): ?AiOperation
    {
        return AiOperation::query()->where('action', ValuesPass::ACTION)->find($arguments['pass'] ?? 0);
    }

    /** The previous pass in one line: when, who, what came of it. */
    private static function lastTime(): ?string
    {
        $values = app(ValuesPass::class);
        $pass = $values->last();
        if ($pass === null) {
            return null;
        }
        $applied = ValuesPass::applied($pass->result);
        [$done, $of] = ValuesPass::progress($pass);
        $failures = implode('; ', $values->failures($pass));
        $last = ['when' => Carbon::parse($applied['at'] ?? $pass->executed_at ?? $pass->created_at)->format('d.m.Y H:i'), 'who' => $applied['by'] ?? $pass->payload['by']];

        return match (true) {
            $pass->status === 'running' => __('Прошлый поиск (:when, :who) остановился: просмотрено категорий :done из :of.', [...$last, 'done' => $done, 'of' => $of]),
            $pass->status === 'failed' => __('Прошлый поиск (:when, :who) не удался. :why', [...$last, 'why' => $failures]),
            $applied['at'] !== null => __('Прошлый раз (:when, :who) сведено написаний: :count, значений: :values.', [...$last, 'count' => count($applied['joined']), 'values' => $applied['values']]),
            $pass->result['proposals'] === [] => __('Прошлый раз (:when, :who) сводить было нечего.', $last).($failures === '' ? '' : ' '.__('Не просмотрены').': '.$failures),
            default => __('Прошлый список (:when, :who) не применён, в нём написаний: :count.', [...$last, 'count' => count($pass->result['proposals'])]),
        };
    }

    /**
     * What applying did, and what it did not touch and why.
     *
     * @param  array{joined: list<int>, changed: list<int>, left: list<int>, values: int, failed: list<string>}  $done
     */
    private static function tell(AiOperation $pass, array $done): void
    {
        $changed = app(ValuesPass::class)->proposals($pass, array_slice($done['changed'], 0, 5))
            ->map(fn (array $proposal): string => $proposal['category_name'].' · '.$proposal['characteristic'].': «'.$proposal['from'].'» → «'.$proposal['to'].'»');
        $lines = array_filter([
            $done['left'] === [] ? null : __('Осталось как было: :count.', ['count' => count($done['left'])]),
            $changed->isEmpty() ? null : __('Изменились после поиска и не тронуты (:count): :what', ['count' => count($done['changed']), 'what' => $changed->implode('; ')]),
            ...array_map(fn (string $why): string => __('Не записано — :what', ['what' => $why]), $done['failed']),
        ]);
        // The body is read as HTML, and the values are data: «< 5 ms» must stay what it is.
        $notification = Notification::make()->body($lines === [] ? null : implode('<br>', array_map(e(...), $lines)))
            ->title($done['joined'] === [] ? __('Ничего не сведено') : __('Сведено написаний: :count, значений: :values', ['count' => count($done['joined']), 'values' => $done['values']]));
        ($done['changed'] === [] && $done['failed'] === [] ? $notification->success() : $notification->warning()->persistent())->send();
    }

    private static function who(): string
    {
        return (string) auth()->user()?->name;
    }
}
