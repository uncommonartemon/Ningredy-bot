<?php

namespace App\Console\Commands;

use App\Exceptions\CorrectionFailedException;
use App\Services\Catalog\CatalogCorrections;
use Illuminate\Console\Command;
use JsonException;

/**
 * A reviewed list of corrections applied by tested code (decision of 2026-12-19): the file says «was → becomes» line
 * by line, the service checks each line against the catalog when its turn comes and changes what still matches. As
 * asked it only shows what each line would do - every line in one transaction that is taken back; --apply writes.
 */
class CatalogCorrectionsCommand extends Command
{
    protected $signature = 'catalog:corrections
        {file : The reviewed list, a JSON file}
        {--apply : Write the changes; without it they are only shown}';

    protected $description = 'Apply a reviewed list of catalog corrections (shown only, unless --apply)';

    /** How each list is titled in the output. */
    private const array TITLES = [
        'places' => 'Места товаров', 'brands' => 'Бренды', 'values' => 'Значения', 'joins' => 'Написания значений', 'merges' => 'Объединение характеристик',
        'characteristics' => 'Характеристики', 'groups' => 'Группы', 'translations' => 'Переводы значений', 'examples' => 'Примеры в формах',
        'form' => 'Формы категорий', 'categories' => 'Категории', 'texts' => 'Тексты товаров',
    ];

    public function handle(CatalogCorrections $corrections): int
    {
        $file = (string) $this->argument('file');
        if (! is_file($file) || ! is_readable($file)) {
            $this->error('Нет файла '.$file.'.');

            return self::FAILURE;
        }
        try {
            $plan = json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $this->error('Файл не читается как JSON: '.$exception->getMessage().'.');

            return self::FAILURE;
        }
        if (! is_array($plan) || ($plan !== [] && array_is_list($plan))) {
            $this->error('В файле должен быть объект со списками: '.implode(', ', CatalogCorrections::LISTS).'.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        try {
            $result = $corrections->run($plan, $apply);
        } catch (CorrectionFailedException $exception) {
            $this->error('Строка '.$exception->correction.' ('.self::TITLES[$exception->list].') не выполнилась: '.$exception->getPrevious()?->getMessage());
            $this->line('Ничего не записано: весь список отменён.');

            return self::FAILURE;
        }

        foreach (CatalogCorrections::LISTS as $list) {
            $lines = array_values(array_filter($result['done'], fn (array $line): bool => $line['list'] === $list));
            if ($lines === []) {
                continue;
            }
            $this->line('');
            $this->info(self::TITLES[$list].' ('.count($lines).')');
            foreach ($lines as $line) {
                $this->line('  '.$line['text']);
            }
        }
        foreach (['skipped' => 'Пропущено', 'left_out' => 'Отложено решением рецензента'] as $part => $title) {
            if ($result[$part] === []) {
                continue;
            }
            $this->line('');
            $this->warn($title.' ('.count($result[$part]).')');
            foreach ($result[$part] as $line) {
                $this->line('  '.$line['line'].' · '.self::TITLES[$line['list']].': '.$line['text']);
            }
        }
        $this->line('');
        if ($result['unknown'] !== []) {
            $this->line('Неизвестные списки не читались: '.implode(', ', $result['unknown']).'.');
        }
        $this->line(($apply ? 'Выполнено' : 'Выполнилось бы').': '.count($result['done']).'; пропущено: '.count($result['skipped'])
            .'; отложено решением: '.count($result['left_out']).'.');
        if (! $apply) {
            $this->info('Ничего не записано: это показ. Записать — php artisan catalog:corrections '.$file.' --apply');

            return self::SUCCESS;
        }
        $this->info($result['done'] === [] ? 'Ничего не изменилось: каждая строка уже выполнена или не подходит.'
            : 'Записано. '.($result['queued'] === [] ? 'Переводить нечего.'
                : 'Переводы недостающих языков заказаны для товаров: '.implode(', ', $result['queued']).'.'));

        return self::SUCCESS;
    }
}
