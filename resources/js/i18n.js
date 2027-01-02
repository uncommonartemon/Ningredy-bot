import { computed, ref } from 'vue';

const messages = {
    en: {
        searchLabel: 'Search', allCategories: 'All products', navigation: 'Main navigation',
        selectedFilters: 'Selected filters', removeFilter: 'Remove filter', closeFilters: 'Close filters',
        minimumPrice: 'Minimum price', maximumPrice: 'Maximum price', showResults: 'Show',
        updating: 'Updating products…', viewMode: 'Product view', viewProduct: 'View product',
        photoUnavailable: 'Photo unavailable', showMore: 'Show more', showEarlier: 'Show earlier',
        skipToProducts: 'Skip to products', invalidPriceRange: 'The minimum price must not exceed the maximum price.',
        listNotUpdated: 'The list could not be updated.', tryAgain: 'Try again',
        filterError: 'Could not apply filters. Check the values and try again.',
        updatingFilters: 'Updating filter counts…', afterFilterChange: 'After selecting this option',
        filterCountsHint: 'Numbers in brackets show the product count after selecting an option.',
        priceRange: 'Price range', priceOutsideRange: 'The entered limit is outside the available prices. Its exact value is kept.',
        clearPrice: 'Clear price',
        condition: { new: 'New', used: 'Used', refurbished: 'Refurbished', open_box: 'Open box', unknown: 'Condition unspecified' },
        header: {
            search: 'Search a model or code', searchHint: 'Press / to search', clearSearch: 'Clear the search',
            searchAll: 'Show all results', searchNone: 'Nothing found. Try a shorter model name or a code.', searching: 'Searching…', wholeCatalog: 'The whole catalog',
        },
        notFound: { title: 'Page not found', lead: 'This address leads nowhere: the product may have been sold or taken off sale. Try the search above or choose what you need.' },
        pageTitle: 'Electronics catalog', catalog: 'Electronics catalog',
        filters: 'Filters', filtersActive: 'active', selectedOptions: 'selected', reset: 'Reset', resetFilters: 'Reset filters', clearAll: 'Clear all',
        category: 'Category', price: 'Price', from: 'from', to: 'to', apply: 'Apply', sorting: 'Sorting',
        sortNewest: 'Newest', sortPriceAsc: 'Cheapest', sortPriceDesc: 'Most expensive', sortTitle: 'By title',
        grid: 'Grid', list: 'List', emptyTitle: 'No products found', emptyText: 'Change or reset the filters.', emptySearch: 'Try a shorter model name or a code.',
        shownOf: 'Shown {shown} of {total}', toTop: 'To top', loadingMore: 'Loading more…', breadcrumbs: 'You are here', subcategories: 'Subcategories', moreCount: '{n} more', showLess: 'Show less',
        priceUnavailable: 'Price not available', tech: 'Electronics', catalogProgress: 'Where you are in the catalog', language: 'Interface language',
        stock: { in_stock: 'In stock', out_of_stock: 'Out of stock', preorder: 'Pre-order', unknown: 'Check availability' },
        facets: { brands: 'Brand', types: 'Type', countries: 'Brand country', colors: 'Color', stock: 'Availability', condition: 'Condition' },
        types: { laptop: 'Laptop', desktop: 'Desktop PC', component: 'Component', other: 'Other electronics' },
        photoNotice: {
            otherConfiguration: 'The photos show another configuration in the same body; this product’s configuration is in its specifications.',
            keyboard: {
                differs: 'The keyboard layout in the photos differs from this product’s.',
                unverified: 'The keyboard layout in the photos could not be checked against this product’s.',
            },
            markings: 'Processor or graphics stickers in the photos may differ from the product configuration.',
        },
        account: {
            partnerLogin: 'Partner sign-in', partners: 'For partners', signInTitle: 'Sign in',
            signInLead: 'Sign in to see the prices of your group.', email: 'Email', password: 'Password', signIn: 'Sign in',
            inviteOnly: 'There is no open sign-up: an account is made through an invitation link. Ask us for yours.',
            wrongCredentials: 'Wrong email or password.', throttled: 'Too many attempts. Try again in a minute.',
            checkField: 'Check this field.', joinTitle: 'Sign up', joinLead: 'Your account will see the prices of this group.',
            name: 'Your name', company: 'Company (optional)', companyLabel: 'Company', phone: 'Phone (optional)',
            passwordConfirm: 'Repeat the password', passwordHint: 'At least 8 characters.',
            passwordMismatch: 'The passwords do not match.', emailTaken: 'This email is already registered. Sign in instead.',
            join: 'Create the account', haveAccount: 'Already registered? Sign in', accountTitle: 'Your account', group: 'Group',
            groupPrices: 'You see the prices of your group.', regularPrices: 'You see the ordinary prices.',
            toCatalog: 'To the catalog', signOut: 'Sign out', yourPrice: 'Your price',
        },
        home: {
            link: 'Home', title: 'Laptops and components',
            // The heading of a catalog that does not hold both: by the goods it holds (homeWords.js).
            titles: { laptop: 'Laptops', component: 'Components', other: 'Electronics', laptop_other: 'Laptops and other electronics', component_other: 'Components and other electronics' },
            // As words in a sentence; the server builds the page's title and description of the same ones (StorefrontHead).
            sorts: { ram: 'memory', ssd: 'SSDs', cpu: 'processors', gpu: 'graphics cards', laptop: 'laptops' }, sortsAnd: 'and',
            conditions: { new: 'new', open_box: 'open-box', used: 'used', refurbished: 'refurbished' }, and: 'and',
            everyOffer: 'Condition, price and stock on every offer.',
            factInStock: 'in stock', factPrices: 'prices from', showAll: 'Show all', options: 'Products of the chosen kind',
            choice: { first: 'New', or: { used: 'or used?', open_box: 'or open-box?', refurbished: 'or refurbished?' }, last: 'You choose.', compare: 'Compare.', opened: 'Open-box' }, facts: ['Condition,', 'price,', 'stock.'],
            lead: 'Every offer shows its condition, its price and whether it is in stock. The decision is yours.',
            emptyBench: 'The catalog is being filled. New products appear here as soon as they are confirmed.',
            openCatalog: 'Open the catalog', categories: 'Categories', brands: 'Brands', budgets: 'By budget',
            catalogWord: 'Catalog',
            // What the page answers below its first screen: which part, new or used, what a condition is, who sells, for how much.
            doors: {
                words: ['What’s inside', 'your computer?'],
                lead: 'Memory for a laptop or a desktop? DDR4 or DDR5? For an SSD, size matters; for a processor, the socket.',
                server: 'Server RDIMM memory is listed separately. It doesn’t work in an ordinary PC.', serverLink: 'Server memory',
                laptop: 'Laptop memory, {value}', desktop: 'Desktop memory, {value}', other: 'Memory {format}, {value}',
                size: '{kind} {value}', socket: '{kind}, socket {value}',
            },
            pairs: { lead: 'We show items with the same key specs side by side, so you can see the price difference at a glance.' },
            states: {
                words: ['If it’s used,', 'we say so.'],
                lead: 'The condition is right there with the product. No need to hunt for it in the description.',
                big: { new: ['New'], open_box: ['Open-box'], used: ['Used'], refurbished: ['Refurbished'] },
                link: { new: 'See the new', open_box: 'See open-box goods', used: 'See used goods', refurbished: 'See refurbished goods' },
            },
            seller: { words: ['Who you’re', 'buying from'], company: 'company ID (IČO) {id}', send: 'Put what you like in the cart and send us a link to it – we will arrange the rest directly.' },
            money: { words: ['What’s', 'your budget?'], lead: 'Pick a price range and see what we have in it right now.' },
        },
        product: {
            back: 'Back to catalog', details: 'Product details', specifications: 'Specifications', description: 'About this product',
            model: 'Model', category: 'Category', type: 'Type', country: 'Brand country', color: 'Color', condition: 'Condition',
            warranty: 'Warranty', months: 'months', variant: 'Option', offer: 'Price and purchase', highlights: 'At a glance', allSpecs: 'All specifications',
            otherSpecs: 'Other', onPage: 'On this page', skip: 'Skip to product information', choose: 'Choose one', inReach: 'Price and cart', fullName: 'Full name',
            stockCount: 'In stock: {n} pcs', stockOther: '{state} · {n} pcs', stockLast: 'Last one in stock', soldOut: 'This product is out of stock.', similar: 'Similar products: {kind}',
            more: 'More from the category: {kind}', wholeKind: 'The whole category',
            vat: { with: 'incl. VAT', without: 'excl. VAT' },
        },
        contact: {
            title: 'Contacts', phone: 'Phone', email: 'E-mail', telegram: 'Telegram', whatsapp: 'WhatsApp', address: 'Address', hours: 'Opening hours',
            ask: 'Interested? Write or call.', interest: 'Hello, I am interested in',
            by: { telegram: 'Write on Telegram', whatsapp: 'Write on WhatsApp', phone: 'Call', email: 'Send an e-mail' },
        },
        cart: {
            title: 'Cart', add: 'Add to cart', inCart: 'In cart', choose: 'Choose an option', open: 'Open the cart', newTab: 'Open in a new tab',
            close: 'Close the cart', pieces: 'pcs', empty: 'The cart is empty',
            emptyLead: 'Find a product by its model or code, or add it from the catalog.', missing: 'This cart no longer exists',
            missingLead: 'An address lives half a year after it was last opened. You can start a new cart below.',
            search: 'Add a product: model or code', total: 'Total', less: 'Only {n} left',
            gone: 'No longer on sale', otherOffers: 'Other offers', quantity: 'Quantity', more: 'One more', fewer: 'One fewer',
            remove: 'Remove', removed: 'Removed', undo: 'Undo', notReserved: 'Goods in the cart are not reserved.',
            link: 'Link to the cart', linkLead: 'Whoever has the link sees the cart and can change it.', copy: 'Copy the link',
            copied: 'Copied', share: 'Share', send: 'Interested? Send the cart to the shop.',
            message: 'Hello, I am interested in the goods in this cart:', andMore: 'and other items: {n}',
            other: 'A cart opened by a link. The shop\'s buttons now fill your other cart ({n} pcs).', use: 'Use this one',
            takeAll: 'Add everything to mine', others: 'Your other carts', current: 'Current', fresh: 'New cart',
            full: 'A cart holds at most {n} different items.', failed: 'Could not save. Try again.',
            loading: 'Loading the cart…', notLoaded: 'Could not load the cart.', again: 'Try again',
        },
        attributes: {
            cpu: 'Processor', gpu: 'Graphics card', ram: 'Memory', storage: 'Storage',
            display: 'Display', screen_size: 'Screen size', refresh_rate: 'Refresh rate',
        },
    },
    cs: {
        searchLabel: 'Hledání', allCategories: 'Všechny produkty', navigation: 'Hlavní navigace',
        selectedFilters: 'Vybrané filtry', removeFilter: 'Odebrat filtr', closeFilters: 'Zavřít filtry',
        minimumPrice: 'Minimální cena', maximumPrice: 'Maximální cena', showResults: 'Zobrazit',
        updating: 'Aktualizuji produkty…', viewMode: 'Zobrazení produktů', viewProduct: 'Detail produktu',
        photoUnavailable: 'Fotografie není k dispozici', showMore: 'Zobrazit další', showEarlier: 'Zobrazit předchozí',
        skipToProducts: 'Přejít na produkty', invalidPriceRange: 'Minimální cena nesmí být vyšší než maximální.',
        listNotUpdated: 'Seznam se nepodařilo aktualizovat.', tryAgain: 'Zkusit znovu',
        filterError: 'Filtry se nepodařilo použít. Zkontrolujte hodnoty a zkuste to znovu.',
        updatingFilters: 'Přepočítávám filtry…', afterFilterChange: 'Po výběru této možnosti',
        filterCountsHint: 'Čísla v závorkách ukazují počet produktů po výběru možnosti.',
        priceRange: 'Cenové rozpětí', priceOutsideRange: 'Zadaný limit je mimo dostupné ceny. Jeho přesná hodnota zůstává zachována.',
        clearPrice: 'Vymazat cenu',
        condition: { new: 'Nové', used: 'Použité', refurbished: 'Repasované', open_box: 'Rozbalené', unknown: 'Stav neuveden' },
        header: {
            search: 'Hledat model nebo kód', searchHint: 'Stiskněte / pro hledání', clearSearch: 'Smazat hledání',
            searchAll: 'Zobrazit všechny výsledky', searchNone: 'Nic nenalezeno. Zkuste kratší název modelu nebo kód.', searching: 'Hledám…', wholeCatalog: 'Celý katalog',
        },
        notFound: { title: 'Stránka nenalezena', lead: 'Tato adresa nikam nevede: produkt mohl být prodán nebo stažen z prodeje. Zkuste hledání nahoře nebo si vyberte, co potřebujete.' },
        pageTitle: 'Katalog elektroniky',
        catalog: 'Katalog elektroniky',
        filters: 'Filtry',
        filtersActive: 'aktivní',
        selectedOptions: 'vybráno',
        reset: 'Vymazat',
        resetFilters: 'Vymazat filtry',
        clearAll: 'Vymazat vše',
        category: 'Kategorie',
        price: 'Cena',
        from: 'od',
        to: 'do',
        apply: 'Použít',
        sorting: 'Řazení',
        sortNewest: 'Nejnovější',
        sortPriceAsc: 'Nejlevnější',
        sortPriceDesc: 'Nejdražší',
        sortTitle: 'Podle názvu',
        grid: 'Mřížka',
        list: 'Seznam',
        shownOf: 'Zobrazeno {shown} z {total}',
        toTop: 'Nahoru',
        loadingMore: 'Načítám další…',
        breadcrumbs: 'Jste zde',
        subcategories: 'Podkategorie',
        moreCount: 'Dalších {n}',
        showLess: 'Zobrazit méně',
        emptyTitle: 'Nebyly nalezeny žádné produkty',
        emptyText: 'Upravte nebo vymažte filtry.',
        emptySearch: 'Zkuste kratší název modelu nebo kód.',
        priceUnavailable: 'Cena není uvedena',
        tech: 'Elektronika',
        catalogProgress: 'Kde v katalogu jste',
        language: 'Jazyk rozhraní',
        stock: {
            in_stock: 'Skladem',
            out_of_stock: 'Není skladem',
            preorder: 'Předobjednávka',
            unknown: 'Na dotaz',
        },
        facets: {
            brands: 'Značka', types: 'Typ', countries: 'Země značky', colors: 'Barva', stock: 'Dostupnost', condition: 'Stav',
        },
        types: {
            laptop: 'Notebook', desktop: 'Stolní počítač', component: 'Komponenta', other: 'Ostatní elektronika',
        },
        photoNotice: {
            otherConfiguration: 'Fotografie zachycují jinou konfiguraci ve stejném provedení; konfigurace tohoto produktu je uvedena v parametrech.',
            keyboard: {
                differs: 'Rozložení klávesnice na fotografiích se liší od rozložení tohoto produktu.',
                unverified: 'Rozložení klávesnice na fotografiích nebylo možné porovnat s rozložením tohoto produktu.',
            },
            markings: 'Nálepky procesoru nebo grafiky na fotografiích se mohou lišit od konfigurace produktu.',
        },
        account: {
            partnerLogin: 'Přihlášení pro partnery', partners: 'Pro partnery', signInTitle: 'Přihlášení',
            signInLead: 'Po přihlášení uvidíte ceny své skupiny.', email: 'E-mail', password: 'Heslo', signIn: 'Přihlásit se',
            inviteOnly: 'Registrace je jen na pozvání: účet si vytvoříte přes zvací odkaz. Požádejte nás o něj.',
            wrongCredentials: 'Nesprávný e-mail nebo heslo.', throttled: 'Příliš mnoho pokusů. Zkuste to za minutu.',
            checkField: 'Zkontrolujte toto pole.', joinTitle: 'Registrace', joinLead: 'Váš účet uvidí ceny této skupiny.',
            name: 'Vaše jméno', company: 'Firma (nepovinné)', companyLabel: 'Firma', phone: 'Telefon (nepovinné)',
            passwordConfirm: 'Heslo znovu', passwordHint: 'Alespoň 8 znaků.',
            passwordMismatch: 'Hesla se neshodují.', emailTaken: 'Tento e-mail je už registrován. Přihlaste se.',
            join: 'Vytvořit účet', haveAccount: 'Už máte účet? Přihlaste se', accountTitle: 'Váš účet', group: 'Skupina',
            groupPrices: 'Vidíte ceny své skupiny.', regularPrices: 'Vidíte běžné ceny.',
            toCatalog: 'Do katalogu', signOut: 'Odhlásit se', yourPrice: 'Vaše cena',
        },
        home: {
            link: 'Úvod', title: 'Notebooky a komponenty',
            titles: { laptop: 'Notebooky', component: 'Komponenty', other: 'Elektronické přístroje', laptop_other: 'Notebooky a další elektronika', component_other: 'Komponenty a další elektronika' },
            sorts: { ram: 'paměti', ssd: 'SSD', cpu: 'procesory', gpu: 'grafické karty', laptop: 'notebooky' }, sortsAnd: 'a',
            conditions: { new: 'nové', open_box: 'rozbalené', used: 'použité', refurbished: 'repasované' }, and: 'i',
            everyOffer: 'U každé nabídky vidíte stav, cenu a dostupnost.',
            factInStock: 'skladem', factPrices: 'ceny od', showAll: 'Zobrazit vše', options: 'Produkty z vybrané kategorie',
            choice: { first: 'Nové,', or: { used: 'nebo použité?', open_box: 'nebo rozbalené?', refurbished: 'nebo repasované?' }, last: 'Vyberte si.', compare: 'Porovnejte.', opened: 'Rozbalené,' }, facts: ['Stav,', 'cena,', 'dostupnost.'],
            lead: 'U každé nabídky vidíte stav, cenu i to, jestli je skladem. Rozhodnutí je na vás.',
            emptyBench: 'Katalog právě plníme. Nové produkty se tu objeví hned po přidání.',
            openCatalog: 'Otevřít katalog', categories: 'Kategorie', brands: 'Značky', budgets: 'Podle rozpočtu',
            catalogWord: 'Katalog',
            // What the page answers below its first screen: which part, new or used, what a condition is, who sells, for how much.
            doors: {
                words: ['Co máte', 'v počítači?'],
                lead: 'Paměť do notebooku, nebo do stolního počítače? DDR4, nebo DDR5? U SSD je důležitý rozměr, u procesoru patice.',
                server: 'Serverové paměti RDIMM máme zvlášť. V běžném počítači nefungují.', serverLink: 'Serverové paměti',
                laptop: 'Paměti do notebooku, {value}', desktop: 'Paměti do stolního počítače, {value}', other: 'Paměti {format}, {value}',
                size: '{kind} {value}', socket: '{kind}, patice {value}',
            },
            pairs: { lead: 'Zboží se stejnými hlavními parametry ukazujeme vedle sebe, ať hned vidíte rozdíl v ceně.' },
            states: {
                words: ['Použitému', 'říkáme použité.'],
                lead: 'Stav vidíte hned u zboží. Nemusíte ho hledat v popisu.',
                big: { new: ['Nové'], open_box: ['Rozbalené'], used: ['Použité'], refurbished: ['Repasované'] },
                link: { new: 'Zobrazit nové', open_box: 'Zobrazit rozbalené', used: 'Zobrazit použité', refurbished: 'Zobrazit repasované' },
            },
            seller: { words: ['Od koho', 'kupujete'], company: 'IČO {id}', send: 'Vybrané zboží dejte do košíku a pošlete nám odkaz na něj – domluvíme se napřímo.' },
            money: { words: ['Kolik chcete', 'utratit?'], lead: 'Vyberte cenové rozpětí a podívejte se, co v něm právě máme.' },
        },
        product: {
            back: 'Zpět do katalogu', details: 'Údaje o produktu', specifications: 'Specifikace', description: 'O produktu',
            model: 'Model', category: 'Kategorie', type: 'Typ', country: 'Země značky', color: 'Barva', condition: 'Stav',
            warranty: 'Záruka', months: 'měs.', variant: 'Varianta', offer: 'Cena a nákup', highlights: 'To nejdůležitější', allSpecs: 'Všechny specifikace',
            otherSpecs: 'Ostatní', onPage: 'Na této stránce', skip: 'Přejít k informacím o produktu', choose: 'Vyberte si', inReach: 'Cena a košík', fullName: 'Celý název',
            stockCount: 'Skladem {n} ks', stockOther: '{state} · {n} ks', stockLast: 'Skladem poslední kus', soldOut: 'Toto zboží není skladem.', similar: 'Podobné zboží: {kind}',
            more: 'Další v kategorii {kind}', wholeKind: 'Celá kategorie',
            vat: { with: 's DPH', without: 'bez DPH' },
        },
        contact: {
            title: 'Kontakty', phone: 'Telefon', email: 'E-mail', telegram: 'Telegram', whatsapp: 'WhatsApp', address: 'Adresa', hours: 'Otevírací doba',
            ask: 'Máte zájem? Napište nebo zavolejte.', interest: 'Dobrý den, mám zájem o',
            by: { telegram: 'Napsat na Telegram', whatsapp: 'Napsat na WhatsApp', phone: 'Zavolat', email: 'Napsat e-mail' },
        },
        cart: {
            title: 'Košík', add: 'Do košíku', inCart: 'V košíku', choose: 'Vybrat variantu', open: 'Otevřít košík', newTab: 'Otevřít v nové kartě',
            close: 'Zavřít košík', pieces: 'ks', empty: 'Košík je prázdný',
            emptyLead: 'Najděte zboží podle modelu nebo kódu, nebo ho přidejte z katalogu.', missing: 'Tento košík už neexistuje',
            missingLead: 'Odkaz platí půl roku od posledního otevření. Níže můžete sestavit nový košík.',
            search: 'Přidat zboží: model nebo kód', total: 'Celkem', less: 'Skladem už jen {n} ks',
            gone: 'Už není v prodeji', otherOffers: 'Další nabídky', quantity: 'Počet kusů', more: 'Přidat kus', fewer: 'Ubrat kus',
            remove: 'Odebrat', removed: 'Odebráno', undo: 'Vrátit', notReserved: 'Zboží v košíku není rezervované.',
            link: 'Odkaz na košík', linkLead: 'Kdo má odkaz, košík vidí a může ho měnit.', copy: 'Kopírovat odkaz',
            copied: 'Zkopírováno', share: 'Sdílet', send: 'Máte zájem? Pošlete košík obchodu.',
            message: 'Dobrý den, mám zájem o zboží z košíku:', andMore: 'a další položky: {n}',
            other: 'Košík otevřený z odkazu. Zboží z obchodu teď přidáváte do jiného košíku ({n} ks).', use: 'Přidávat sem',
            takeAll: 'Přidat vše do mého košíku', others: 'Vaše další košíky', current: 'Aktuální', fresh: 'Nový košík',
            full: 'V košíku může být nejvýše {n} různých položek.', failed: 'Nepodařilo se uložit. Zkuste to znovu.',
            loading: 'Načítám košík…', notLoaded: 'Košík se nepodařilo načíst.', again: 'Zkusit znovu',
        },
        attributes: {
            cpu: 'Procesor', gpu: 'Grafická karta', ram: 'Operační paměť', storage: 'Úložiště',
            display: 'Displej', screen_size: 'Úhlopříčka', refresh_rate: 'Obnovovací frekvence',
        },
    },
    uk: {
        searchLabel: 'Пошук', allCategories: 'Усі товари', navigation: 'Головна навігація',
        selectedFilters: 'Вибрані фільтри', removeFilter: 'Прибрати фільтр', closeFilters: 'Закрити фільтри',
        minimumPrice: 'Мінімальна ціна', maximumPrice: 'Максимальна ціна', showResults: 'Показати',
        updating: 'Оновлюю товари…', viewMode: 'Вигляд товарів', viewProduct: 'Деталі товару',
        photoUnavailable: 'Фото відсутнє', showMore: 'Показати ще', showEarlier: 'Показати попередні',
        skipToProducts: 'Перейти до товарів', invalidPriceRange: 'Мінімальна ціна не може перевищувати максимальну.',
        listNotUpdated: 'Не вдалося оновити список.', tryAgain: 'Спробувати ще раз',
        filterError: 'Не вдалося застосувати фільтри. Перевірте значення та повторіть спробу.',
        updatingFilters: 'Оновлюю кількість товарів у фільтрах…', afterFilterChange: 'Після вибору цієї опції',
        filterCountsHint: 'Числа в дужках показують кількість товарів після вибору опції.',
        priceRange: 'Діапазон ціни', priceOutsideRange: 'Введена межа поза доступними цінами. Її точне значення збережено.',
        clearPrice: 'Скинути ціну',
        condition: { new: 'Новий', used: 'Вживаний', refurbished: 'Відновлений', open_box: 'Відкрита упаковка', unknown: 'Стан не вказаний' },
        header: {
            search: 'Пошук моделі або коду', searchHint: 'Натисніть / для пошуку', clearSearch: 'Очистити пошук',
            searchAll: 'Показати всі результати', searchNone: 'Нічого не знайдено. Спробуйте коротшу назву моделі або код.', searching: 'Шукаю…', wholeCatalog: 'Увесь каталог',
        },
        notFound: { title: 'Сторінку не знайдено', lead: 'Ця адреса нікуди не веде: товар могли продати або зняти з продажу. Спробуйте пошук угорі або виберіть, що вам потрібно.' },
        pageTitle: 'Каталог техніки',
        catalog: 'Каталог техніки',
        filters: 'Фільтри',
        filtersActive: 'активні',
        selectedOptions: 'вибрано',
        reset: 'Скинути',
        resetFilters: 'Скинути фільтри',
        clearAll: 'Очистити все',
        category: 'Категорія',
        price: 'Ціна',
        from: 'від',
        to: 'до',
        apply: 'Застосувати',
        sorting: 'Сортування',
        sortNewest: 'Найновіші',
        sortPriceAsc: 'Найдешевші',
        sortPriceDesc: 'Найдорожчі',
        sortTitle: 'За назвою',
        grid: 'Сітка',
        list: 'Список',
        shownOf: 'Показано {shown} з {total}',
        toTop: 'Нагору',
        loadingMore: 'Завантажую ще…',
        breadcrumbs: 'Ви тут',
        subcategories: 'Підкатегорії',
        moreCount: 'Ще {n}',
        showLess: 'Згорнути',
        emptyTitle: 'Товарів не знайдено',
        emptyText: 'Змініть або скиньте фільтри.',
        emptySearch: 'Спробуйте коротшу назву моделі або код.',
        priceUnavailable: 'Ціну не вказано',
        tech: 'Техніка',
        catalogProgress: 'Де ви в каталозі',
        language: 'Мова інтерфейсу',
        stock: {
            in_stock: 'У наявності',
            out_of_stock: 'Немає в наявності',
            preorder: 'Передзамовлення',
            unknown: 'Уточнити наявність',
        },
        facets: {
            brands: 'Бренд', types: 'Тип', countries: 'Країна бренду', colors: 'Колір', stock: 'Наявність', condition: 'Стан',
        },
        types: {
            laptop: 'Ноутбук', desktop: 'Готовий ПК', component: 'Комплектуюча', other: 'Інша техніка',
        },
        photoNotice: {
            otherConfiguration: 'На фото інша комплектація в тому самому корпусі; комплектацію цього товару наведено в характеристиках.',
            keyboard: {
                differs: 'Розкладка клавіатури на фото відрізняється від розкладки цього товару.',
                unverified: 'Розкладку клавіатури на фото не вдалося звірити з розкладкою цього товару.',
            },
            markings: 'Наліпки процесора чи відеокарти на фото можуть відрізнятися від комплектації товару.',
        },
        account: {
            partnerLogin: 'Вхід для партнерів', partners: 'Партнерам', signInTitle: 'Вхід',
            signInLead: 'Після входу ви побачите ціни своєї групи.', email: 'Пошта', password: 'Пароль', signIn: 'Увійти',
            inviteOnly: 'Відкритої реєстрації немає: акаунт створюється за посиланням-запрошенням. Попросіть його в нас.',
            wrongCredentials: 'Неправильна пошта або пароль.', throttled: 'Забагато спроб. Спробуйте за хвилину.',
            checkField: 'Перевірте це поле.', joinTitle: 'Реєстрація', joinLead: 'Ваш акаунт бачитиме ціни цієї групи.',
            name: 'Ваше ім’я', company: 'Компанія (необов’язково)', companyLabel: 'Компанія', phone: 'Телефон (необов’язково)',
            passwordConfirm: 'Пароль ще раз', passwordHint: 'Щонайменше 8 символів.',
            passwordMismatch: 'Паролі не збігаються.', emailTaken: 'Ця пошта вже зареєстрована. Увійдіть.',
            join: 'Створити акаунт', haveAccount: 'Вже зареєстровані? Увійдіть', accountTitle: 'Ваш акаунт', group: 'Група',
            groupPrices: 'Ви бачите ціни своєї групи.', regularPrices: 'Ви бачите звичайні ціни.',
            toCatalog: 'До каталогу', signOut: 'Вийти', yourPrice: 'Ваша ціна',
        },
        home: {
            link: 'Головна', title: 'Ноутбуки й комплектуючі',
            titles: { laptop: 'Ноутбуки', component: 'Комплектуючі', other: 'Електронні пристрої', laptop_other: 'Ноутбуки та інша техніка', component_other: 'Комплектуючі та інша техніка' },
            sorts: { ram: 'пам’ять', ssd: 'SSD', cpu: 'процесори', gpu: 'відеокарти', laptop: 'ноутбуки' }, sortsAnd: 'й',
            conditions: { new: 'нові', open_box: 'з відкритої упаковки', used: 'вживані', refurbished: 'відновлені' }, and: 'та',
            everyOffer: 'Біля кожного товару – стан, ціна й наявність.',
            factInStock: 'у наявності', factPrices: 'ціни від', showAll: 'Показати всі', options: 'Товари з вибраної категорії',
            choice: { first: 'Нове', or: { used: 'чи вживане?', open_box: ['чи з відкритої', 'упаковки?'], refurbished: 'чи відновлене?' }, last: 'Обирайте.', compare: 'Порівняйте.', opened: ['З відкритої', 'упаковки'] }, facts: ['Стан,', 'ціна,', 'наявність.'],
            lead: 'Біля кожної пропозиції – стан, ціна й наявність. Рішення за вами.',
            emptyBench: 'Каталог наповнюється. Нові товари з’являться тут одразу після підтвердження.',
            openCatalog: 'Відкрити каталог', categories: 'Категорії', brands: 'Бренди', budgets: 'За бюджетом',
            catalogWord: 'Каталог',
            // What the page answers below its first screen: which part, new or used, what a condition is, who sells, for how much.
            doors: {
                words: ['Що у вашому', 'комп’ютері?'],
                lead: 'Пам’ять для ноутбука чи для настільного комп’ютера? DDR4 чи DDR5? Для SSD важливий розмір, для процесора – сокет.',
                server: 'Серверна пам’ять RDIMM – окремо. У звичайному комп’ютері вона не працює.', serverLink: 'Серверна пам’ять',
                laptop: 'Пам’ять для ноутбука, {value}', desktop: 'Пам’ять для настільного комп’ютера, {value}', other: 'Пам’ять {format}, {value}',
                size: '{kind} {value}', socket: '{kind}, сокет {value}',
            },
            pairs: { lead: 'Показуємо поруч товари з однаковими основними характеристиками, щоб різницю в ціні було видно одразу.' },
            states: {
                words: ['Вживане', 'називаємо вживаним.'],
                lead: 'Стан видно одразу біля товару. Не треба шукати його в описі.',
                big: { new: ['Нові'], open_box: ['З відкритої', 'упаковки'], used: ['Вживані'], refurbished: ['Відновлені'] },
                link: { new: 'Дивитися нові', open_box: 'Дивитися товари з відкритої упаковки', used: 'Дивитися вживані', refurbished: 'Дивитися відновлені' },
            },
            seller: { words: ['У кого', 'ви купуєте'], company: 'IČO {id}', send: 'Додайте вибране до кошика й надішліть нам посилання на нього – домовимося напряму.' },
            money: { words: ['Який у вас', 'бюджет?'], lead: 'Оберіть діапазон цін і подивіться, що в ньому зараз є.' },
        },
        product: {
            back: 'До каталогу', details: 'Дані товару', specifications: 'Характеристики', description: 'Про товар',
            model: 'Модель', category: 'Категорія', type: 'Тип', country: 'Країна бренду', color: 'Колір', condition: 'Стан',
            warranty: 'Гарантія', months: 'міс.', variant: 'Варіант', offer: 'Ціна й купівля', highlights: 'Коротко про головне', allSpecs: 'Усі характеристики',
            otherSpecs: 'Інше', onPage: 'На цій сторінці', skip: 'До інформації про товар', choose: 'Оберіть', inReach: 'Ціна та кошик', fullName: 'Повна назва',
            stockCount: 'У наявності {n} шт.', stockOther: '{state} · {n} шт.', stockLast: 'У наявності останній', soldOut: 'Цього товару немає в наявності.', similar: 'Схожі товари: {kind}',
            more: 'Ще в категорії «{kind}»', wholeKind: 'Уся категорія',
            vat: { with: 'з ПДВ', without: 'без ПДВ' },
        },
        contact: {
            title: 'Контакти', phone: 'Телефон', email: 'Пошта', telegram: 'Telegram', whatsapp: 'WhatsApp', address: 'Адреса', hours: 'Години роботи',
            ask: 'Зацікавило? Напишіть або зателефонуйте.', interest: 'Добрий день, цікавить',
            by: { telegram: 'Написати в Telegram', whatsapp: 'Написати у WhatsApp', phone: 'Зателефонувати', email: 'Написати на пошту' },
        },
        cart: {
            title: 'Кошик', add: 'До кошика', inCart: 'У кошику', choose: 'Обрати варіант', open: 'Відкрити кошик', newTab: 'Відкрити в новій вкладці',
            close: 'Закрити кошик', pieces: 'шт.', empty: 'Кошик порожній',
            emptyLead: 'Знайдіть товар за моделлю чи кодом або додайте його з каталогу.', missing: 'Цього кошика вже немає',
            missingLead: 'Посилання діє пів року від останнього відкриття. Нижче можна зібрати новий кошик.',
            search: 'Додати товар: модель або код', total: 'Разом', less: 'Залишилося лише {n} шт.',
            gone: 'Уже не продається', otherOffers: 'Інші пропозиції', quantity: 'Кількість', more: 'Додати штуку', fewer: 'Зменшити на одну',
            remove: 'Прибрати', removed: 'Прибрано', undo: 'Повернути', notReserved: 'Товари в кошику не зарезервовані.',
            link: 'Посилання на кошик', linkLead: 'Хто має посилання, бачить кошик і може його змінювати.', copy: 'Скопіювати посилання',
            copied: 'Скопійовано', share: 'Поділитися', send: 'Зацікавило? Надішліть кошик магазину.',
            message: 'Добрий день, мене цікавлять товари з кошика:', andMore: 'та інші позиції: {n}',
            other: 'Кошик відкрито за посиланням. Товари з магазину ви зараз додаєте до іншого кошика ({n} шт.).', use: 'Додавати сюди',
            takeAll: 'Додати все до мого кошика', others: 'Ваші інші кошики', current: 'Поточний', fresh: 'Новий кошик',
            full: 'У кошику може бути не більше {n} різних товарів.', failed: 'Не вдалося зберегти. Спробуйте ще раз.',
            loading: 'Завантажую кошик…', notLoaded: 'Не вдалося завантажити кошик.', again: 'Спробувати ще раз',
        },
        attributes: {
            cpu: 'Процесор', gpu: 'Відеокарта', ram: 'Оперативна пам’ять', storage: 'Накопичувач',
            display: 'Дисплей', screen_size: 'Діагональ', refresh_rate: 'Частота оновлення',
        },
    },
};

// The shop's languages and the languages product text is translated into come from
// the server (App\Services\Products\CatalogLocales, admin «Языки каталога»); these
// are only the values before the first page arrives.
const shop = ref({ storefront: ['cs', 'uk'], content: ['cs', 'uk'] });
const savedLocale = typeof window !== 'undefined' ? window.localStorage.getItem('catalog_locale') : null;
const locale = ref(messages[savedLocale] ? savedLocale : 'cs');
// The server orders the catalog by name in the language the visitor reads (decision of
// 2026-12-05), so the page tells it the language in a cookie as well.
const tellServer = (code) => {
    if (typeof document !== 'undefined') document.cookie = `catalog_locale=${code}; path=/; max-age=31536000; samesite=lax`;
};
tellServer(locale.value);
const storefrontLocales = computed(() => shop.value.storefront);

const configureCatalogLocales = (catalogLocales) => {
    if (! catalogLocales) return;
    const storefront = (catalogLocales.storefront || []).filter((code) => messages[code]);
    shop.value = { storefront: storefront.length ? storefront : ['cs'], content: catalogLocales.content || [] };
    if (! shop.value.storefront.includes(locale.value)) locale.value = shop.value.storefront[0];
    tellServer(locale.value);
    if (typeof document !== 'undefined') document.documentElement.lang = locale.value;
};

const read = (source, path) => path.split('.').reduce((value, key) => value?.[key], source);

const t = (key, fallback = key) => read(messages[locale.value], key) ?? fallback;

const setLocale = (nextLocale) => {
    if (! messages[nextLocale] || ! shop.value.storefront.includes(nextLocale)) return;
    locale.value = nextLocale;
    tellServer(nextLocale);

    if (typeof window !== 'undefined') {
        window.localStorage.setItem('catalog_locale', nextLocale);
        document.documentElement.lang = nextLocale;
    }
};

// One rule for every name the catalog shows beside a product - a category, a group of
// characteristics, a characteristic, a filter: the visitor's language, then the shop's main
// language, then English, then the name as stored. Each kind used to have its own order,
// so a missing translation showed a different language in each of them.
const nameChain = computed(() => [...new Set([locale.value, shop.value.storefront[0], 'en'])]);
const pickName = (translations, ...fallbacks) => {
    for (const code of nameChain.value) {
        if (translations?.[code]) return translations[code];
    }
    return fallbacks.find(Boolean) || '';
};
// A characteristic's name: the stored one, then the interface's own for the starter keys.
const attributeName = (key, translations, label) => {
    for (const code of nameChain.value) {
        const found = translations?.[code] || read(messages[code], `attributes.${key}`);
        if (found) return found;
    }
    return label || key || '';
};

const categoryName = (category, fallback = '') => pickName(category?.translations, category?.name, category?.label, fallback);

const productCount = (count) => {
    if (locale.value === 'en') {
        return `${count} ${count === 1 ? 'product' : 'products'}`;
    }

    if (locale.value === 'cs') {
        return `${count} ${count === 1 ? 'produkt' : count >= 2 && count <= 4 ? 'produkty' : 'produktů'}`;
    }

    const mod10 = count % 10;
    const mod100 = count % 100;
    const noun = mod10 === 1 && mod100 !== 11
        ? 'товар'
        : mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14) ? 'товари' : 'товарів';

    return `${count} ${noun}`;
};

// Words in a row, the last joined by the language's own «and»: «A», «A i B», «A, B i C». The Ukrainian «й» stands after a
// vowel only: «процесори й ноутбуки», but «SSD і ноутбуки». A word of one letter is not left at the end of a line.
export const listed = (words, and) => {
    if (words.length < 2) return words[0] ?? '';
    const word = and === 'й' && !/[аеєиіїоуюя]$/u.test(words.at(-2)) ? 'і' : and;

    return `${words.slice(0, -1).join(', ')} ${word}${word.length === 1 ? '\u00a0' : ' '}${words.at(-1)}`;
};
export const capital = (text) => text.charAt(0).toUpperCase() + text.slice(1);

const localeTag = computed(() => ({ cs: 'cs-CZ', uk: 'uk-UA', en: 'en-US' })[locale.value] || 'en-US');

// "5 more" under a folded list: the number set in the visitor's language.
const moreCount = (count) => t('moreCount').replace('{n}', new Intl.NumberFormat(localeTag.value).format(count));

// "Shown 48 of 134" under the catalog's list: how much of what was found is on the page.
const shownOf = (shown, total) => {
    const number = new Intl.NumberFormat(localeTag.value);

    return t('shownOf').replace('{shown}', number.format(shown)).replace('{total}', number.format(total));
};

// A product's own text is written in English and translated into the languages the
// admin chose (operator, 2026-11-01: Czech and Ukrainian). The shown language is the
// interface's own when the bot translates into it; a field without that translation
// falls back to the shop's main language, and only then to the English source. A number the
// server set for every reader («14,700 MB/s», «14 700 MB/s») holds English too, and an English
// visitor reads that one: English stands in the chain for such maps only.
const mainContentLocale = computed(() => shop.value.storefront.find((code) => shop.value.content.includes(code)) || 'en');
const contentLocale = computed(() => (shop.value.content.includes(locale.value) ? locale.value : mainContentLocale.value));
const contentChain = computed(() => [...new Set([locale.value === 'en' ? 'en' : contentLocale.value, mainContentLocale.value])]);

// A flat translation map ({cs: '…', uk: '…'}): labels and values.
const translatedValue = (translations) => {
    for (const code of contentChain.value) {
        if (translations?.[code]) return translations[code];
    }
    return null;
};

// A card's translation map ({cs: {title, description}, …}), or several in priority order
// (a variant's, then its product's): one field, language first - the visitor's language
// from any of them before the main shop language from any of them.
const translatedText = (translations, field) => {
    const maps = Array.isArray(translations) ? translations : [translations];
    for (const code of contentChain.value) {
        for (const map of maps) {
            if (map?.[code]?.[field]) return map[code][field];
        }
    }
    return null;
};

// A sentence the shop wrote for its buyers, by language: read as a name is.
const shopText = (texts) => pickName(texts);

// The stock mark beside a price says how many there are (decision of 2026-12-23). Goods to order or to ask about say
// their state and the number; without a number, or when there is nothing to buy, the state stands alone.
const stockLine = (status, quantity) => {
    const count = Number(quantity);
    const state = t(`stock.${status || 'unknown'}`);
    if (! (count > 0) || status === 'out_of_stock') return state;
    if (status === 'in_stock' && count === 1) return t('product.stockLast');

    return t(status === 'in_stock' ? 'product.stockCount' : 'product.stockOther')
        .replace('{state}', state).replace('{n}', new Intl.NumberFormat(localeTag.value).format(count));
};

const attributeLabel = (attribute) => attributeName(attribute?.key, attribute?.label_translations, attribute?.label);

const attributeValue = (attribute) => translatedValue(attribute?.translations) || attribute?.value;

// A filter is named like its attribute.
const facetLabel = (facet) => attributeName(facet?.key, facet?.label_translations, facet?.label);

const facetOptionLabel = (option) => translatedValue(option?.translations) || option?.label;
const attributeGroupName = (group) => pickName(group?.translations, group?.name);

// "15,6 inch" is spelled out in the value already; a unit is added only to a
// bare number, so a value is never followed by its own unit twice. A bare number
// with a translation was translated with its unit (a unit typed in Cyrillic, «16 ГБ»):
// the translation carries the unit in the visitor's language.
const attributeUnit = (attribute) => (attribute?.unit && /^[\d\s.,]+$/.test(String(attribute?.value ?? ''))
    && ! translatedValue(attribute?.translations)
    ? attribute.unit
    : null);

// A configuration's own words, its name and its colour, in the visitor's language.
const variantText = (variant, field) => translatedText(variant?.translations, field) || variant?.[field] || null;

// A brand's country is a name typed in the admin; it is named like a category.
const countryName = (brand) => pickName(brand?.country_translations, brand?.country);

// What the shop says under a photo. The server sends facts, not sentences: the reviewers'
// notes are written for the operator in Russian and once stood under the gallery as they were.
const photoNoticeLines = (notice) => {
    if (! notice) return [];

    return [
        notice.other_configuration ? t('photoNotice.otherConfiguration') : '',
        notice.keyboard ? t(`photoNotice.keyboard.${notice.keyboard}`, '') : '',
        notice.markings_may_differ ? t('photoNotice.markings') : '',
    ].filter(Boolean);
};

if (typeof document !== 'undefined') document.documentElement.lang = locale.value;

export { configureCatalogLocales };

export const useI18n = () => ({
    locale, localeTag, setLocale, t, productCount, moreCount, shownOf, categoryName, storefrontLocales,
    contentLocale, translatedText, attributeLabel, attributeValue, attributeUnit, attributeGroupName, facetLabel, facetOptionLabel,
    photoNoticeLines, variantText, countryName, shopText, stockLine,
});
