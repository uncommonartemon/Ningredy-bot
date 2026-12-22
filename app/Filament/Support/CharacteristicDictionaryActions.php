<?php

namespace App\Filament\Support;

use App\Filament\Schemas\RelatedCatalogForms;
use App\Models\AttributeDefinition;
use App\Models\CharacteristicQuestion;
use App\Services\Catalog\AttributeDictionary;
use App\Services\Catalog\AttributeKeeper;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use RuntimeException;
use Throwable;

/**
 * The admin's hands on the characteristic dictionary (decision of 2026-11-13): merge a duplicate
 * into the characteristic that stays, and let the dictionary's model propose merges and groups
 * for the whole list, applied only as ticked.
 */
final class CharacteristicDictionaryActions
{
    public static function merge(): Action
    {
        return Action::make('mergeCharacteristic')->label(__('Объединить с…'))->icon('heroicon-o-arrows-pointing-in')->color('gray')
            ->modalHeading(fn (AttributeDefinition $record): string => __('Объединить «:name» с другой характеристикой', ['name' => LocalizedName::of($record)]))
            ->modalDescription(fn (AttributeDefinition $record): string => __('Значения (:count) переедут в выбранную характеристику, а «:name» станет её другим названием: бот больше не создаст её отдельно. Где у товара уже есть значение выбранной характеристики, остаётся оно.',
                ['count' => $record->values()->count(), 'name' => LocalizedName::of($record)]))
            ->schema([
                Select::make('into')->label(__('Оставить характеристику'))->required()->searchable()
                    ->options(fn (AttributeDefinition $record): array => array_filter(array_map(
                        fn (array $options): array => array_diff_key($options, [$record->id => true]), RelatedCatalogForms::attributeOptions()))),
            ])
            ->action(function (AttributeDefinition $record, array $data): void {
                $into = AttributeDefinition::query()->find($data['into'] ?? null);
                try {
                    throw_if($into === null, RuntimeException::class, __('Выбранной характеристики уже нет.'));
                    $result = app(AttributeDictionary::class)->merge($record, $into);
                } catch (RuntimeException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();

                    return;
                }
                Notification::make()->success()
                    ->title(__('Объединено: :from → :into', ['from' => $result['from'], 'into' => $result['into']]))
                    ->body(self::mergeLine($result))->send();
            });
    }

    public static function review(): Action
    {
        // The same audit as /audit in Telegram (decision of 2026-11-13): what the model is sure of is
        // ticked, what it doubts is marked and left to the operator; an unticked proposal is a «no».
        $sure = fn (array $items): array => array_keys(array_filter($items, fn (array $item): bool => ($item['certainty'] ?? null) === 'sure'));

        return Action::make('reviewDictionary')->label(__('Аудит характеристик'))->icon('heroicon-o-sparkles')->color('gray')
            ->modalHeading(__('Аудит характеристик'))
            ->modalDescription(__('Модель прочитала все характеристики с их значениями и товарами. Бесспорное уже отмечено, сомнительное помечено ⚠ — решите сами. Объединение переносит значения и делает старое название другим названием оставшейся характеристики; группа ставится только характеристикам без группы. Без галочки — значит «нет»: это больше не предложу.'))
            ->modalSubmitActionLabel(__('Применить отмеченное'))
            ->mountUsing(function (Schema $schema) use ($sure): void {
                // The model looks deeper with its tools for minutes, and a web request is cut at
                // 30 seconds of wall time on Windows: this one waits for its answer. Only a web
                // request: the console has no limit, and one set here would cut the whole process
                // ten minutes later - a full test run died that way in another test.
                if (! app()->runningInConsole()) {
                    set_time_limit(600);
                }
                try {
                    $review = app(AttributeKeeper::class)->review();
                    $schema->fill(['review' => json_encode($review, JSON_UNESCAPED_UNICODE), 'error' => null,
                        'merges' => $sure($review['merges']), 'groups' => $sure($review['groups'])]);
                } catch (Throwable $exception) {
                    report($exception);
                    $schema->fill(['review' => json_encode(['merges' => [], 'groups' => []]), 'merges' => [], 'groups' => [],
                        'error' => __('Модель не ответила: :reason', ['reason' => mb_substr($exception->getMessage(), 0, 300)])]);
                }
            })
            ->schema([
                Hidden::make('review'),
                Hidden::make('error'),
                Text::make(fn (Get $get): string => (string) ($get('error') ?: __('Модель не нашла дублей и характеристик, которым нужна группа.')))
                    ->visible(fn (Get $get): bool => filled($get('error')) || self::proposals($get, 'merges') === [] && self::proposals($get, 'groups') === []),
                CheckboxList::make('merges')->label(__('Объединить'))->bulkToggleable()
                    ->options(fn (Get $get): array => array_map(fn (array $merge): string => self::doubt($merge).$merge['from'].' → '.$merge['into'].' — '.$merge['reason'],
                        self::proposals($get, 'merges')))
                    ->visible(fn (Get $get): bool => self::proposals($get, 'merges') !== []),
                CheckboxList::make('groups')->label(__('Поставить в группу'))->bulkToggleable()
                    ->options(fn (Get $get): array => array_map(fn (array $group): string => self::doubt($group).$group['key'].' → '.$group['group']['name'].' — '.$group['reason'],
                        self::proposals($get, 'groups')))
                    ->visible(fn (Get $get): bool => self::proposals($get, 'groups') !== []),
            ])
            ->action(function (array $data): void {
                $review = json_decode((string) ($data['review'] ?? ''), true);
                $picked = fn (string $kind): array => array_values(array_intersect_key((array) ($review[$kind] ?? []),
                    array_flip(array_map('intval', (array) ($data[$kind] ?? [])))));
                $result = app(AttributeKeeper::class)->apply($picked('merges'), $picked('groups'));
                // What was left unticked is a «no», kept like a «no» pressed in Telegram.
                foreach ([CharacteristicQuestion::MERGE => 'merges', CharacteristicQuestion::GROUP => 'groups'] as $kind => $field) {
                    $ticked = array_flip(array_map('intval', (array) ($data[$field] ?? [])));
                    foreach ((array) ($review[$field] ?? []) as $index => $proposal) {
                        if (! isset($ticked[$index])) {
                            unset($proposal['certainty']);
                            CharacteristicQuestion::query()->create(['kind' => $kind, 'payload' => $proposal, 'status' => 'declined',
                                'answered_by' => (string) auth()->user()?->name, 'answered_at' => now()]);
                        }
                    }
                }
                $lines = array_map(fn (array $merge): string => $merge['from'].' → '.$merge['into'].': '.self::mergeLine($merge), $result['merged']);
                $lines[] = __('Поставлено в группы: :count.', ['count' => $result['grouped']]);
                array_push($lines, ...array_map(fn (string $skipped): string => __('Не сделано: :what', ['what' => $skipped]), $result['skipped']));
                Notification::make()->title(__('Словарь обновлён'))->body(NoticeLines::body($lines))
                    ->{$result['skipped'] === [] ? 'success' : 'warning'}()->send();
            });
    }

    private static function doubt(array $proposal): string
    {
        return ($proposal['certainty'] ?? null) === 'sure' ? '' : '⚠ '.__('сомнительно').': ';
    }

    /** @return array<int, array<string, mixed>> */
    private static function proposals(Get $get, string $kind): array
    {
        $review = json_decode((string) ($get('review') ?? ''), true);

        return is_array($review) && is_array($review[$kind] ?? null) ? $review[$kind] : [];
    }

    /** @param  array{into: string, moved: int, dropped: int, swapped: bool}  $result */
    private static function mergeLine(array $result): string
    {
        return __('перенесено значений: :moved, совпало с уже записанными: :dropped.', ['moved' => $result['moved'], 'dropped' => $result['dropped']])
            .($result['swapped'] ? ' '.__('Ключ :key встроенный, поэтому осталась эта характеристика.', ['key' => $result['into']]) : '');
    }
}
