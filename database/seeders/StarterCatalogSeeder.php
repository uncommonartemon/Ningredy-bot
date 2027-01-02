<?php

namespace Database\Seeders;

use App\Models\AttributeDefinition;
use App\Models\Category;
use App\Services\Catalog\AttributeDictionary;
use App\Services\Products\ProductPhotoIdentity;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The catalog's starter dictionaries: the categories the bot sorts every product
 * into and the characteristics its cards are built from. Installation creates them
 * through migrations; a cleanup of the dictionaries removed them for good, and with
 * no category the product search could not answer at all (live 2026-11-01: on
 * another machine every search died in one second after "Общая очистка" with
 * "справочники"). Only what is missing is added; nothing an operator edited changes.
 */
class StarterCatalogSeeder extends Seeder
{
    /** Category slug => the starter row, as tuned on the operator's machine. */
    public const CATEGORIES = [
        'laptops' => ['name' => 'Ноутбуки', 'icon' => 'laptop', 'sort_order' => 1, 'gallery_search_strategy' => 'playwright_first',
            'minimum_verified_images' => 3, 'product_search_hint' => null, 'minimum_image_width' => null, 'product_type_affinity' => 'laptop'],
        'computers' => ['name' => 'Компьютеры', 'icon' => 'computer', 'sort_order' => 2, 'gallery_search_strategy' => 'playwright_first',
            'minimum_verified_images' => 3, 'product_search_hint' => null, 'minimum_image_width' => null, 'product_type_affinity' => 'desktop'],
        'components' => ['name' => 'Комплектующие', 'icon' => 'component', 'sort_order' => 3, 'gallery_search_strategy' => 'playwright_first',
            'minimum_verified_images' => 1, 'product_search_hint' => null, 'minimum_image_width' => 500, 'product_type_affinity' => 'component',
            'photo_identity' => 'label', 'photo_identity_hint' => Category::COMPONENT_PHOTO_IDENTITY_HINT],
        'other-tech' => ['name' => 'Другая техника', 'icon' => 'devices', 'sort_order' => 4, 'gallery_search_strategy' => 'auto',
            'minimum_verified_images' => 3, 'product_search_hint' => null, 'minimum_image_width' => null, 'product_type_affinity' => 'other'],
    ];

    /** The starter categories in the shop's languages (operator, 2026-11-01: the shop speaks Czech and Ukrainian). */
    private const CATEGORY_NAMES = [
        'laptops' => ['cs' => 'Notebooky', 'uk' => 'Ноутбуки', 'en' => 'Laptops'],
        'computers' => ['cs' => 'Počítače', 'uk' => 'Комп’ютери', 'en' => 'Computers'],
        'components' => ['cs' => 'Komponenty', 'uk' => 'Комплектуючі', 'en' => 'Components'],
        'other-tech' => ['cs' => 'Ostatní technika', 'uk' => 'Інша техніка', 'en' => 'Other electronics'],
    ];

    /** Attribute key => the starter definition (create_product_attributes_table). */
    private const ATTRIBUTES = [
        'cpu' => ['label' => 'Процессор', 'data_type' => 'text', 'default_unit' => null, 'sort_order' => 10],
        'gpu' => ['label' => 'Видеокарта', 'data_type' => 'text', 'default_unit' => null, 'sort_order' => 20],
        'ram' => ['label' => 'Оперативная память', 'data_type' => 'number', 'default_unit' => 'GB', 'sort_order' => 30],
        'storage' => ['label' => 'Накопитель', 'data_type' => 'number', 'default_unit' => 'GB', 'sort_order' => 40],
        'display' => ['label' => 'Дисплей', 'data_type' => 'text', 'default_unit' => null, 'sort_order' => 50],
        'screen_size' => ['label' => 'Диагональ', 'data_type' => 'number', 'default_unit' => 'inch', 'sort_order' => 60],
        'refresh_rate' => ['label' => 'Частота экрана', 'data_type' => 'number', 'default_unit' => 'Hz', 'sort_order' => 70],
    ];

    /**
     * The shop's names of the starter characteristics. Without them each took the name of the
     * first card that used it (live: «ram» became «Capacity» from a memory module).
     */
    public const ATTRIBUTE_NAMES = [
        'cpu' => ['en' => 'Processor', 'cs' => 'Procesor', 'uk' => 'Процесор'],
        'gpu' => ['en' => 'Graphics card', 'cs' => 'Grafická karta', 'uk' => 'Відеокарта'],
        'ram' => ['en' => 'Memory', 'cs' => 'Operační paměť', 'uk' => 'Оперативна пам’ять'],
        'storage' => ['en' => 'Storage', 'cs' => 'Úložiště', 'uk' => 'Накопичувач'],
        'display' => ['en' => 'Display', 'cs' => 'Displej', 'uk' => 'Дисплей'],
        'screen_size' => ['en' => 'Screen size', 'cs' => 'Úhlopříčka', 'uk' => 'Діагональ'],
        'refresh_rate' => ['en' => 'Refresh rate', 'cs' => 'Obnovovací frekvence', 'uk' => 'Частота оновлення'],
    ];

    /** The defaults laptops open with (add_default_category_attributes). */
    private const LAPTOP_DEFAULTS = ['gpu', 'cpu', 'display'];

    /**
     * The kinds of goods (decisions of 2026-11-04 and 2026-12-30), each under the starter category it names as its
     * parent: a kind has its parent's product type, icon and photo rules, and the characteristics a card of it carries.
     * `required` ones the card reports as missing when research does not find them; `desired` ones stand in the kind's
     * form without that; the rest are only at hand in the category. A kind without products is not shown to a buyer.
     */
    public const KINDS = [
        'ssd' => ['parent' => 'components', 'name' => 'SSD-накопители', 'sort_order' => 31,
            'names' => ['cs' => 'SSD disky', 'uk' => 'SSD-накопичувачі', 'en' => 'SSD drives'],
            'product_search_hint' => 'Код на наклейке — полный P/N производителя (например HFM512GDJTNG-8310A, MZVLQ512HBLU-00B00); OEM-накопители из ноутбуков ищи по полному коду, суффикс отличает партию.',
            'photo_identity_hint' => 'На наклейке накопителя: P/N (model), объём, интерфейс; виден форм-фактор — длина платы M.2 (2230/2242/2280) или корпус 2.5". Код на наклейке — это и есть товар.',
            'attributes' => ['mpn', 'storage', 'form_factor', 'interface', 'endurance_tbw', 'health_percent', 'power_on_hours', 'data_written_tb'],
            'required' => ['mpn', 'storage', 'form_factor', 'interface']],
        'hdd' => ['parent' => 'components', 'name' => 'Жёсткие диски', 'sort_order' => 32,
            'names' => ['cs' => 'Pevné disky', 'uk' => 'Жорсткі диски', 'en' => 'Hard drives'],
            'product_search_hint' => 'На наклейке диска — модель (ST1000LM035, WD10SPZX), объём и P/N; ищи по модели, затем по P/N.',
            'photo_identity_hint' => 'На наклейке диска: модель, объём, P/N, дата; виден форм-фактор 2.5" или 3.5". Другая модель на наклейке — другой товар.',
            'attributes' => ['mpn', 'storage', 'form_factor', 'interface', 'rpm', 'health_percent', 'power_on_hours'],
            'required' => ['mpn', 'storage', 'form_factor', 'interface', 'rpm']],
        'ram' => ['parent' => 'components', 'name' => 'Оперативная память', 'sort_order' => 33,
            'names' => ['cs' => 'Operační paměť', 'uk' => 'Оперативна пам’ять', 'en' => 'Memory modules'],
            'product_search_hint' => 'На наклейке модуля — P/N (M471A1K43DB1-CTD, MTA8ATF1G64HZ-3G2R1, KVR32S22S8/16), объём, тип DDR и скорость; модули одного объёма разных партий — разные коды.',
            'photo_identity_hint' => 'На наклейке модуля: P/N, объём, DDR4/DDR5, скорость; виден форм-фактор — SO-DIMM (короткий) или DIMM (длинный). Другой P/N на наклейке — другой товар.',
            'attributes' => ['mpn', 'ram', 'memory_type', 'data_rate', 'module_type'],
            'required' => ['mpn', 'ram', 'memory_type', 'data_rate', 'module_type']],
        'cpu' => ['parent' => 'components', 'name' => 'Процессоры', 'sort_order' => 34,
            'names' => ['cs' => 'Procesory', 'uk' => 'Процесори', 'en' => 'Processors'],
            'product_search_hint' => 'На крышке процессора — модель (i5-12400F, Ryzen 5 5600) и код S-spec/OPN (SRL5Y, 100-000000065); ищи по модели и коду.',
            'photo_identity_hint' => 'На крышке процессора выгравированы модель и код S-spec/OPN; сокет виден по корпусу (LGA, PGA, BGA). Другая модель или код — другой товар.',
            'attributes' => ['core_count', 'thread_count', 'base_frequency', 'socket', 'tdp', 'mpn'],
            'required' => ['core_count', 'thread_count', 'base_frequency', 'socket']],
        'gpu' => ['parent' => 'components', 'name' => 'Видеокарты', 'sort_order' => 35,
            'names' => ['cs' => 'Grafické karty', 'uk' => 'Відеокарти', 'en' => 'Graphics cards'],
            'product_search_hint' => 'На наклейке карты — модель и P/N производителя платы (MSI, ASUS, Gigabyte…) и объём видеопамяти; ищи по P/N производителя платы, не только по чипу.',
            'photo_identity_hint' => 'На наклейке карты (сзади платы): модель и P/N производителя платы, серийный номер; видны чип и разъёмы. Карта другого производителя платы или другой модели — другой товар.',
            'attributes' => ['gpu', 'vram', 'memory_type', 'interface', 'mpn'],
            'required' => ['gpu', 'vram', 'memory_type', 'interface']],
        'motherboards' => ['parent' => 'components', 'name' => 'Материнские платы', 'sort_order' => 36,
            'names' => ['cs' => 'Základní desky', 'uk' => 'Материнські плати', 'en' => 'Motherboards'],
            'product_search_hint' => 'На плате напечатана модель (PRIME B550M-A, B650 GAMING PLUS WIFI), на наклейке — P/N и ревизия; ищи по модели целиком, затем по P/N: буквы в конце (WIFI, D4, M, II) — другая плата. Сколько слотов M.2 и какие — в storage_slots.',
            'photo_identity_hint' => 'На самой плате крупно напечатана модель, на наклейке — P/N, ревизия и серийный номер; видны сокет, число слотов памяти и форм-фактор (ATX, Micro-ATX, Mini-ITX). Другая модель или другое окончание модели — другой товар.',
            'attributes' => ['mpn', 'socket', 'motherboard_chipset', 'form_factor', 'memory_type', 'memory_slots', 'storage_slots'],
            'required' => ['socket', 'motherboard_chipset', 'form_factor', 'memory_type'],
            'desired' => ['mpn', 'memory_slots', 'storage_slots']],
        'psu' => ['parent' => 'components', 'name' => 'Блоки питания', 'sort_order' => 37,
            'names' => ['cs' => 'Napájecí zdroje', 'uk' => 'Блоки живлення', 'en' => 'Power supplies'],
            'product_search_hint' => 'На этикетке блока — модель (RM750x, SF600), мощность в ваттах, сертификат 80 PLUS и P/N; ищи по модели вместе с мощностью, затем по P/N: в одной серии несколько мощностей и поколений.',
            'photo_identity_hint' => 'На этикетке блока: модель, мощность в ваттах, таблица токов по линиям, знак 80 PLUS; видны форм-фактор (ATX, SFX, TFX) и разъёмы отстёгивающихся кабелей. Другая модель, мощность или сертификат на этикетке — другой товар.',
            'attributes' => ['mpn', 'power_supply_output_power', 'form_factor', 'power_supply_efficiency_certification', 'power_supply_cabling_configuration'],
            'required' => ['power_supply_output_power', 'form_factor'],
            'desired' => ['mpn', 'power_supply_efficiency_certification', 'power_supply_cabling_configuration']],
        'smart-watches' => ['parent' => 'other-tech', 'name' => 'Умные часы и браслеты', 'sort_order' => 41,
            'names' => ['cs' => 'Chytré hodinky a náramky', 'uk' => 'Розумні годинники та браслети', 'en' => 'Smart watches and bands'],
            'product_search_hint' => 'На задней крышке — номер модели (A2770, SM-R930) и размер корпуса; ищи по P/N или номеру модели вместе с размером: у одной модели несколько размеров, версии с сотовой связью и без неё, разные цвета корпуса и ремешки.',
            'photo_identity_hint' => 'На задней крышке: номер модели и размер корпуса в мм; у браслета номер модели — на внутренней стороне модуля. Другой номер модели или размер — другой товар; цвет корпуса и ремешок должны быть как у заказанного.',
            'attributes' => ['mpn', 'case_size', 'wireless', 'compatible_devices'],
            'required' => [],
            'desired' => ['mpn', 'case_size', 'wireless', 'compatible_devices']],
    ];

    /** The same list under the name the released migrations read it by. */
    public const COMPONENT_KINDS = self::KINDS;

    /**
     * The keys of the starter list, which a merge keeps: the code reads them by name. One merged away before it was
     * on the list is not created again: the dictionary answers what it became.
     *
     * @return list<string>
     */
    public static function attributeKeys(): array
    {
        return [...array_keys(self::ATTRIBUTES), ...array_keys(self::COMPONENT_ATTRIBUTES)];
    }

    /**
     * The type and unit of a characteristic of the starter list, wherever it is created; null for one that is not of it.
     *
     * @return array{0: string, 1: ?string}|null
     */
    public static function attributeType(string $key): ?array
    {
        $row = self::ATTRIBUTES[$key] ?? self::COMPONENT_ATTRIBUTES[$key] ?? null;

        return $row === null ? null : [$row['data_type'], $row['default_unit']];
    }

    /**
     * The characteristics of the kinds, created only when a catalog has none
     * with that key (a definition research created earlier keeps its label and
     * type). Health rows are per unit: a used part's wear belongs to its item.
     */
    public const COMPONENT_ATTRIBUTES = [
        'mpn' => ['label' => 'Код производителя (P/N)', 'data_type' => 'text', 'default_unit' => null, 'sort_order' => 5,
            'translations' => ['en' => 'Manufacturer part number', 'cs' => 'Číslo dílu výrobce', 'uk' => 'Номер деталі виробника']],
        'form_factor' => ['label' => 'Форм-фактор', 'data_type' => 'text', 'default_unit' => null, 'sort_order' => 80,
            'translations' => ['en' => 'Form factor', 'cs' => 'Formát (form factor)', 'uk' => 'Форм-фактор']],
        'interface' => ['label' => 'Интерфейс', 'data_type' => 'text', 'default_unit' => null, 'sort_order' => 90,
            'translations' => ['en' => 'Interface', 'cs' => 'Rozhraní', 'uk' => 'Інтерфейс']],
        'memory_type' => ['label' => 'Тип памяти', 'data_type' => 'text', 'default_unit' => null, 'sort_order' => 100,
            'translations' => ['en' => 'Memory type', 'cs' => 'Typ paměti', 'uk' => 'Тип пам’яті']],
        'module_type' => ['label' => 'Тип модуля', 'data_type' => 'text', 'default_unit' => null, 'sort_order' => 110,
            'translations' => ['en' => 'Module type', 'cs' => 'Typ modulu', 'uk' => 'Тип модуля']],
        'data_rate' => ['label' => 'Скорость памяти', 'data_type' => 'number', 'default_unit' => 'MT/s', 'sort_order' => 120,
            'translations' => ['en' => 'Data rate', 'cs' => 'Datová rychlost', 'uk' => 'Швидкість передавання даних']],
        'rpm' => ['label' => 'Скорость вращения', 'data_type' => 'number', 'default_unit' => 'rpm', 'sort_order' => 130,
            'translations' => ['en' => 'Spindle speed', 'cs' => 'Otáčky', 'uk' => 'Швидкість обертання']],
        'core_count' => ['label' => 'Ядра', 'data_type' => 'number', 'default_unit' => null, 'sort_order' => 140,
            'translations' => ['en' => 'CPU core count', 'cs' => 'Počet jader procesoru', 'uk' => 'Кількість ядер процесора']],
        'thread_count' => ['label' => 'Потоки', 'data_type' => 'number', 'default_unit' => null, 'sort_order' => 150,
            'translations' => ['en' => 'CPU thread count', 'cs' => 'Počet vláken procesoru', 'uk' => 'Кількість потоків процесора']],
        'base_frequency' => ['label' => 'Базовая частота', 'data_type' => 'number', 'default_unit' => 'GHz', 'sort_order' => 160,
            'translations' => ['en' => 'Base frequency', 'cs' => 'Základní frekvence', 'uk' => 'Базова частота']],
        'socket' => ['label' => 'Сокет', 'data_type' => 'text', 'default_unit' => null, 'sort_order' => 170,
            'translations' => ['en' => 'Socket', 'cs' => 'Patice (socket)', 'uk' => 'Сокет']],
        'tdp' => ['label' => 'TDP', 'data_type' => 'number', 'default_unit' => 'W', 'sort_order' => 180,
            'translations' => ['en' => 'Thermal design power', 'cs' => 'Tepelný návrhový výkon', 'uk' => 'Теплова розрахункова потужність']],
        'vram' => ['label' => 'Видеопамять', 'data_type' => 'number', 'default_unit' => 'GB', 'sort_order' => 190,
            'translations' => ['en' => 'Video memory', 'cs' => 'Videopaměť', 'uk' => 'Відеопам’ять']],
        'health_percent' => ['label' => 'Здоровье (SMART)', 'data_type' => 'number', 'default_unit' => '%', 'sort_order' => 200, 'is_variant' => true,
            'translations' => ['en' => 'Health (SMART)', 'cs' => 'Zdraví (SMART)', 'uk' => 'Здоров’я (SMART)']],
        'power_on_hours' => ['label' => 'Наработка', 'data_type' => 'number', 'default_unit' => 'h', 'sort_order' => 210, 'is_variant' => true,
            'translations' => ['en' => 'Power-on hours', 'cs' => 'Odpracované hodiny', 'uk' => 'Напрацювання']],
        'data_written_tb' => ['label' => 'Записано на этом экземпляре', 'data_type' => 'number', 'default_unit' => 'TB', 'sort_order' => 220, 'is_variant' => true,
            'translations' => ['en' => 'Data written on this unit', 'cs' => 'Zapsáno na tomto kuse', 'uk' => 'Записано на цьому екземплярі']],
        'endurance_tbw' => ['label' => 'Ресурс записи (TBW)', 'data_type' => 'number', 'default_unit' => 'TB', 'sort_order' => 195,
            'translations' => ['en' => 'Rated endurance (TBW)', 'cs' => 'Životnost zápisu (TBW)', 'uk' => 'Ресурс запису (TBW)']],
        'motherboard_chipset' => ['label' => 'Чипсет', 'data_type' => 'text', 'default_unit' => null, 'sort_order' => 230,
            'translations' => ['en' => 'Motherboard chipset', 'cs' => 'Čipová sada', 'uk' => 'Чипсет']],
        'memory_slots' => ['label' => 'Слоты памяти', 'data_type' => 'number', 'default_unit' => null, 'sort_order' => 240,
            'translations' => ['en' => 'Memory slots', 'cs' => 'Paměťové sloty', 'uk' => 'Слоти пам’яті']],
        'storage_slots' => ['label' => 'Слоты для накопителей', 'data_type' => 'text', 'default_unit' => null, 'sort_order' => 250,
            'translations' => ['en' => 'Storage slots', 'cs' => 'Sloty pro úložiště', 'uk' => 'Слоти для накопичувачів']],
        'power_supply_output_power' => ['label' => 'Мощность блока питания', 'data_type' => 'number', 'default_unit' => 'W', 'sort_order' => 260,
            'translations' => ['en' => 'Power supply output power', 'cs' => 'Výkon zdroje', 'uk' => 'Потужність блока живлення']],
        'power_supply_efficiency_certification' => ['label' => 'Сертификат эффективности', 'data_type' => 'text', 'default_unit' => null, 'sort_order' => 270,
            'translations' => ['en' => 'Power supply efficiency certification', 'cs' => 'Certifikace účinnosti', 'uk' => 'Сертифікація ефективності']],
        'power_supply_cabling_configuration' => ['label' => 'Модульность кабелей', 'data_type' => 'text', 'default_unit' => null, 'sort_order' => 280,
            'translations' => ['en' => 'Power supply cabling configuration', 'cs' => 'Modularita kabeláže', 'uk' => 'Модульність кабелів']],
        'case_size' => ['label' => 'Размер корпуса часов', 'data_type' => 'number', 'default_unit' => 'mm', 'sort_order' => 290,
            'translations' => ['en' => 'Watch case size', 'cs' => 'Velikost pouzdra', 'uk' => 'Розмір корпусу годинника']],
        'wireless' => ['label' => 'Беспроводная связь', 'data_type' => 'text', 'default_unit' => null, 'sort_order' => 300,
            'translations' => ['en' => 'Wireless', 'cs' => 'Bezdrátové připojení', 'uk' => 'Бездротове підключення']],
        'compatible_devices' => ['label' => 'Совместимые устройства', 'data_type' => 'text', 'default_unit' => null, 'sort_order' => 310,
            'translations' => ['en' => 'Compatible devices', 'cs' => 'Kompatibilní zařízení', 'uk' => 'Сумісні пристрої']],
    ];

    public function run(): void
    {
        $now = now();
        $createdCategories = [];
        foreach (self::CATEGORIES as $slug => $row) {
            if (DB::table('categories')->where('slug', $slug)->exists()) {
                continue;
            }
            $columns = array_filter($row, fn (string $column): bool => Schema::hasColumn('categories', $column), ARRAY_FILTER_USE_KEY);
            $createdCategories[$slug] = DB::table('categories')->insertGetId([...$columns, 'slug' => $slug, 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now]);
        }
        $this->seedNames(self::CATEGORY_NAMES);
        if (! Schema::hasTable('attribute_definitions')) {
            return;
        }
        $ids = $this->definitionIds(array_map(fn (array $row): array => [...$row, 'is_variant' => true], self::ATTRIBUTES));
        if ($createdCategories !== [] && Schema::hasTable('attribute_definition_category')) {
            // A category created here gets the starter characteristics; one that already
            // existed keeps whatever the operator set up for it.
            $definitions = DB::table('attribute_definitions')->whereIn('id', $ids)->orderBy('sort_order')->pluck('id');
            $hasDefault = Schema::hasColumn('attribute_definition_category', 'is_default');
            foreach ($createdCategories as $slug => $categoryId) {
                foreach ($definitions as $sort => $id) {
                    DB::table('attribute_definition_category')->insert([
                        'attribute_definition_id' => $id, 'category_id' => $categoryId, 'sort_order' => $sort,
                        ...($hasDefault ? ['is_default' => $slug === 'laptops' && array_intersect(array_keys($ids, (int) $id, true), self::LAPTOP_DEFAULTS) !== []] : []),
                    ]);
                }
            }
        }
        $this->seedKinds();
    }

    /** The name the released migrations call it by. */
    public function seedComponentKinds(): void
    {
        $this->seedKinds();
    }

    /**
     * The kinds, each under its parent, and their characteristics. Without its parent category there
     * is nothing to hang a kind on; a kind that exists keeps its rows, whatever the operator made of them.
     */
    private function seedKinds(): void
    {
        if (! Schema::hasColumn('categories', 'parent_id') || ! Schema::hasTable('attribute_definitions')) {
            return;
        }
        $parents = DB::table('categories')->whereIn('slug', array_unique(array_column(self::KINDS, 'parent')))->get()->keyBy('slug');
        if ($parents->isEmpty()) {
            return;
        }
        $now = now();
        $definitionIds = $this->definitionIds([...self::ATTRIBUTES, ...self::COMPONENT_ATTRIBUTES]);
        $hasDefault = Schema::hasColumn('attribute_definition_category', 'is_default');
        $names = [];
        foreach (self::KINDS as $slug => $kind) {
            if (! isset($parents[$kind['parent']]) || DB::table('categories')->where('slug', $slug)->exists()) {
                continue;
            }
            $names[$slug] = $kind['names'];
            $parent = self::CATEGORIES[$kind['parent']];
            $shelf = $parents[$kind['parent']];
            $row = ['name' => $kind['name'], 'icon' => $parent['icon'], 'sort_order' => $kind['sort_order'], 'parent_id' => $shelf->id,
                'gallery_search_strategy' => $parent['gallery_search_strategy'], 'minimum_verified_images' => $parent['minimum_verified_images'],
                'minimum_image_width' => $parent['minimum_image_width'],
                // A kind is seeded as its shelf stands, without a type under a shelf that has none.
                'product_type_affinity' => $shelf->product_type_affinity ?? null,
                'product_search_hint' => $kind['product_search_hint'],
                'photo_identity' => $parent['photo_identity'] ?? ProductPhotoIdentity::PAGE, 'photo_identity_hint' => $kind['photo_identity_hint']];
            $columns = array_filter($row, fn (string $column): bool => Schema::hasColumn('categories', $column), ARRAY_FILTER_USE_KEY);
            $categoryId = DB::table('categories')->insertGetId([...$columns, 'slug' => $slug, 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now]);
            if (! Schema::hasTable('attribute_definition_category')) {
                continue;
            }
            // Two keys the shop joined into one characteristic are one field of the form.
            foreach (collect($kind['attributes'])->groupBy(fn (string $key): int => $definitionIds[$key], preserveKeys: true) as $id => $keys) {
                $required = $keys->intersect($kind['required'])->isNotEmpty();
                DB::table('attribute_definition_category')->insert([
                    'attribute_definition_id' => $id, 'category_id' => $categoryId, 'sort_order' => $keys->keys()->first(),
                    'is_required' => $required, ...($hasDefault ? ['is_default' => $required || $keys->intersect($kind['desired'] ?? [])->isNotEmpty()] : []),
                ]);
            }
        }
        $this->seedNames($names);
    }

    /**
     * The definition each starter characteristic is in this shop: the one the dictionary knows by its key or as another
     * name, else the one that has its whole English name. Nothing looser: a name that only sounds like the key («Case
     * size» of a computer case) is another property. Only one the dictionary does not know is created.
     *
     * @param  array<string, array<string, mixed>>  $rows  key => the starter definition
     * @return array<string, int> key => id
     */
    private function definitionIds(array $rows): array
    {
        $dictionary = new AttributeDictionary;
        $now = now();
        $translated = Schema::hasColumn('attribute_definitions', 'translations');
        $ids = [];
        foreach ($rows as $key => $row) {
            $names = $row['translations'] ?? self::ATTRIBUTE_NAMES[$key];
            $ids[$key] = (int) (($dictionary->known($key) ?? $dictionary->named($names['en']))?->id ?? DB::table('attribute_definitions')->insertGetId([
                'key' => $key, 'label' => $row['label'], 'data_type' => $row['data_type'], 'default_unit' => $row['default_unit'],
                'is_filterable' => AttributeDefinition::filterableByDefault($key), 'is_variant' => $row['is_variant'] ?? false,
                'sort_order' => $row['sort_order'], 'created_at' => $now, 'updated_at' => $now,
                ...($translated ? ['translations' => json_encode($names, JSON_UNESCAPED_UNICODE)] : []),
            ]));
        }

        return $ids;
    }

    /** @param  array<string, array<string, string>>  $names  slug => locale => name */
    private function seedNames(array $names): void
    {
        if (! Schema::hasTable('category_translations')) {
            return;
        }
        $now = now();
        foreach ($names as $slug => $localized) {
            $categoryId = DB::table('categories')->where('slug', $slug)->value('id');
            foreach ($categoryId === null ? [] : $localized as $locale => $name) {
                if (! DB::table('category_translations')->where('category_id', $categoryId)->where('locale', $locale)->exists()) {
                    DB::table('category_translations')->insert(['category_id' => $categoryId, 'locale' => $locale, 'name' => $name,
                        'created_at' => $now, 'updated_at' => $now]);
                }
            }
        }
    }
}
