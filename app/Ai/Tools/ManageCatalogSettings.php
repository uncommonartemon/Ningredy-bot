<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\RecordsOperations;
use App\Models\TelegramUpdate;
use App\Services\Catalog\CatalogPortion;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/**
 * How the site's catalog page shows its products, from the chat, through the same setting as
 * the admin page «Настройки → Витрина» (decision of 2026-12-05).
 */
class ManageCatalogSettings implements Tool
{
    use RecordsOperations;

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'How many products the site\'s catalog shows at once («сколько товаров на странице каталога», «порция каталога», «показать ещё»): '
            .'portion, from '.CatalogPortion::MIN.' to '.CatalogPortion::MAX.'. The catalog shows that many, adds two more portions by itself while the visitor '
            .'scrolls, then offers the next one by the «Показать ещё» button; there are no numbered pages and the visitor does not choose the size. '
            .'action=show reads the number; action=set changes it to portion.';
    }

    public function handle(Request $request): Stringable|string
    {
        $action = (string) $request->string('action');
        try {
            if ($action === 'show') {
                return $this->json(['ok' => true, ...$this->shown()]);
            }
            if ($action !== 'set') {
                return $this->json(['ok' => false, 'error' => 'Unknown action.']);
            }
            $portion = $request['portion'] ?? null;
            if ($portion === null) {
                return $this->json(['ok' => false, 'error' => 'No portion was given.']);
            }

            return $this->json($this->recordOperation($this->update, class_basename(self::class), 'set_catalog_portion', ['portion' => $portion],
                function () use ($portion): array {
                    $before = CatalogPortion::size();
                    CatalogPortion::save($portion);

                    return ['before' => $before, ...$this->shown()];
                }));
        } catch (Throwable $exception) {
            return $this->json(['ok' => false, 'error' => mb_substr($exception->getMessage(), 0, 800)]);
        }
    }

    /** @return array{portion: int, min: int, max: int} */
    private function shown(): array
    {
        return ['portion' => CatalogPortion::size(), 'min' => CatalogPortion::MIN, 'max' => CatalogPortion::MAX];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['show', 'set'])->required(),
            'portion' => $schema->integer()->min(CatalogPortion::MIN)->max(CatalogPortion::MAX)->description('For set: products in one portion of the catalog.'),
        ];
    }
}
