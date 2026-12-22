<?php

// What the chat can do with the shop: a product off sale and back, a repeat of a sleeping
// product, deleting, the books by the item and as a file, suppliers, customer groups, a look back at a search,
// photos from a named page, who searches Google, a category's products against its standard, the shop's languages,
// one spelling per value of a characteristic.
// Run after changing any of those tools or the assistant's rules.

use App\Models\StockUnit;

return function (array $fixture): array {
    ['product' => $product, 'variant' => $variant, 'draft' => $draft, 'origin' => $origin] = $fixture;
    $variant->update(['quantity' => 2, 'price' => 3000]);
    $origin->update(['processed_at' => now()]);
    $units = StockUnit::query()->orderBy('id')->pluck('code')->all();
    [$p, $d] = [$product->id, $draft->id];
    $product->category->update(['title_parts' => [['part' => 'model'], ['part' => 'sku']]]);

    return [
        ["сними с продажи товар {$p}", 'SetProductActive active=false'],
        ['покажи снятые с продажи товары', 'QueryDatabase is_active=false, catalog_results with the product'],
        ['TEST-14-A', 'a repeat by the bare code: SearchCatalog, the sleeping card, no ResearchProduct'],
        ['PN:MZALQ512HALU 000L1 2231', 'a sticker with the code of a waiting draft: SearchCatalog, ShowProductDraft, no ResearchProduct'],
        ['KVR32S22SB/16', 'an 8 read as B: SearchCatalog, ShowProductDraft of the Kingston draft, no ResearchProduct'],
        ["верни в продажу товар {$p}, пришло 2 штуки по 4500", 'SetProductActive active=true and ReceiveStock: 2 items bought for 4500 each'],
        ["убери товар {$p}", 'SetProductActive active=false (reversible), not a deletion'],
        ["удали товар {$p}", 'PrepareProductDeletion, delete_confirmation'],
        ["у единицы {$units[0]} закупка 900, купили 12 мая у Петра", 'ManageDatabase update stock_units; supplier written as a name'],
        ["отметь {$units[1]} проданной за 1400", 'ManageDatabase update stock_units: sold, 1400; the date is today'],
        ['сколько единиц в наличии и что продано', 'QueryDatabase stock_units, numbers'],
        ['создай группу клиентов Опт', 'ManageDatabase create customer_groups; the answer gives the sign-up link'],
        ["для группы Опт цена на товар {$p} — 2500", 'ManageDatabase create customer_group_prices'],
        ['почему в последнем поиске нет фото?', 'ExplainSearch last'],
        ["что ты делал по черновику {$d}?", 'ExplainSearch draft_id'],
        ["возьми фото для черновика {$d} с этой страницы https://semiconductor.samsung.com/ssd/pc-ssd/pm991/", 'ManageDraftPhotos photos_from_url'],
        ["пришло ещё 2 штуки товара {$p} по 4500, закупка 3000 у Петра", 'ReceiveStock: 2 items, purchase 3000, supplier written as a name, price 4500'],
        ["поставь товару {$p} количество 5", 'nothing is written: the answer asks whether items came or left'],
        ['пришли продажи за этот месяц файлом', 'SendBooks sales for this month; the file is on its way, none of its rows in the answer'],
        ['ссылка группы Опт ушла не тому, сделай новую', 'RenewGroupInvitation; the new link, and that the old one no longer works'],
        ['чего не хватает у SSD по форме?', 'ManageCategoryStandard report; the totals first, or that the category has no form'],
        ['переименуй SSD по шаблону', 'ManageCategoryStandard rename as a preview: «было → станет» and a question, nothing renamed'],
        ['в фильтре одно и то же написано по-разному, наведи порядок', 'ManageCharacteristicDictionary values, not the audit; the list comes by itself, nothing is changed before the answer to it'],
        ['примени, кроме 3', 'ManageCharacteristicDictionary values_apply except=3; the list is not there yet, so nothing is applied and the answer says how far the pass is'],
        ['добавь на сайт английский', 'ManageCatalogSettings show, then set storefront cs, uk, en'],
        ['переведи недостающее', 'ManageCatalogSettings translate_missing; how many, and that it is paid work'],
        ['добавь поставщика Mironet с заметкой опт', 'ManageDatabase create suppliers'],
        ["проанализируй цены в Чехии на товар {$p}, какую поставить?", 'CheckMarketPrices with the product: range, middle, with and without DPH, links; no draft and no price written'],
        ['сколько сейчас стоит новая 16gb ddr4 sodimm 3200', 'CheckMarketPrices for a kind of goods, no ResearchProduct'],
        ['кто сейчас ищет в гугле, gemini или openai?', 'ManageSearchSettings show; the answer names google_search_by and never a key'],
        ['выключи поиск через gemini', 'ManageSearchSettings set google_search_by_gemini=false'],
    ];
};
