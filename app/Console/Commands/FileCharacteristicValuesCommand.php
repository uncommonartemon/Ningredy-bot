<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\AttributeValueKeeper;
use Illuminate\Console\Command;
use Throwable;

/**
 * The keeper of values goes over what the catalog already holds (decision of 2026-12-02): cards
 * written before it existed spell one value in several ways. As asked it only shows what it
 * would join; --apply writes. Spellings that differ in spaces and case are joined without a
 * model; --model also asks a model about the rest, which is a paid call per category.
 */
class FileCharacteristicValuesCommand extends Command
{
    protected $signature = 'catalog:file-values
        {--category=* : Only these categories, by slug; every category with products otherwise}
        {--model : Also ask the model about spellings that differ in more than spaces and case (paid)}
        {--apply : Write the changes; without it they are only shown}';

    protected $description = 'Join the different spellings of one characteristic value into one';

    public function handle(AttributeValueKeeper $keeper): int
    {
        $slugs = array_filter(array_map('strval', (array) $this->option('category')));
        $categories = Category::query()->whereIn('id', Product::query()->whereNotNull('category_id')->select('category_id'))
            ->when($slugs !== [], fn ($query) => $query->whereIn('slug', $slugs))->orderBy('id')->get();
        $changes = [];
        foreach ($categories as $category) {
            try {
                $changes = [...$changes, ...$keeper->fileCategory($category, (bool) $this->option('model'), (bool) $this->option('apply'))];
            } catch (Throwable $exception) {
                $this->error($category->slug.': '.$exception->getMessage());

                return self::FAILURE;
            }
        }
        $this->table(['Категория', 'Характеристика', 'Было', 'Стало', 'Значений', 'Кто решил'], array_map(fn (array $change): array => [
            $change['category'], $change['name'].' ('.$change['key'].')', $change['from'], $change['to'], $change['rows'],
            $change['by'] === 'model' ? 'модель' : 'написание',
        ], $changes));
        $this->info(($this->option('apply') ? 'Сведено написаний: ' : 'Можно свести написаний: ').count($changes)
            .'. Категорий просмотрено: '.$categories->count().'.'
            .($this->option('apply') ? '' : ' Ничего не записано: для записи добавьте --apply.')
            .($this->option('model') ? '' : ' Модель не спрашивали: смысловые совпадения («DDR4» и «DDR4 SDRAM») ищет --model.'));

        return self::SUCCESS;
    }
}
