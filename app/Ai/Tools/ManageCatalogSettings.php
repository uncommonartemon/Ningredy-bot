<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\RecordsOperations;
use App\Exceptions\RefusedInTheChat;
use App\Models\TelegramUpdate;
use App\Services\Catalog\CatalogPortion;
use App\Services\Products\CatalogLocales;
use App\Services\Products\MissingTranslations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/**
 * How the site shows its catalog, from the chat, through the same settings as the admin's pages: how many products at once
 * («Настройки → Витрина», decision of 2026-12-05), and the shop's languages («Настройки → Языки каталога», decision of
 * 2026-12-22) - what a card is translated into, what the site is offered in, what a card is read in here - with how much of
 * the catalog lacks one of them and asking for it.
 */
class ManageCatalogSettings implements Tool
{
    use RecordsOperations;

    /** What to do about languages that cannot be chosen together (`CatalogLocales::contradictions()`). */
    private const array HINTS = [
        'no_storefront_language' => 'The site needs at least one language. Ask which of these it keeps.',
        'storefront_language_not_translated' => 'The site is offered in these languages, so the cards are always translated into them. '
            .'Ask which is meant: take them out of storefront too, or keep them in translations.',
        'card_language_not_made' => 'The cards are not translated into this language, so there would be nothing to show here in it. '
            .'Ask which is meant: translate into it too, or another telegram_card - en or one of translations.',
    ];

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'Settings of the site\'s catalog; action=show reads them, action=set changes only the ones given. '
            .'portion: how many products the catalog shows at once («сколько товаров на странице каталога», «порция каталога», «показать ещё»), '
            .'from '.CatalogPortion::MIN.' to '.CatalogPortion::MAX.'. The catalog shows that many, adds two more portions by itself while the visitor '
            .'scrolls, then offers the next one by the «Показать ещё» button; there are no numbered pages and the visitor does not choose the size. '
            .'Languages («на какие языки переводится», «добавь на сайт английский», «показывай карточки по-русски»): translations - what every card is '
            .'translated into from its English text; storefront - what the site is offered in, always among translations, English aside; the first of '
            .'them in the order cs, uk, en is the main one; telegram_card - what a card is shown in here. A list is the whole new list, so read show '
            .'first. `without_translation` counts the products and the names of categories, groups and characteristics that lack a language: the bot '
            .'starts on them by itself within minutes, and it is paid work of the AI model. action=translate_missing asks for all of them at once '
            .'(«переведи недостающее»), what an earlier request left unfilled included: only when the person asked to translate, never on your own. '
            .'With `problems` nothing was changed.';
    }

    public function handle(Request $request): Stringable|string
    {
        try {
            return $this->json(match ((string) $request->string('action')) {
                'show' => ['ok' => true, ...$this->shown(), 'languages' => self::languages(), ...self::lacking(app(MissingTranslations::class)->count())],
                'set' => $this->set($request),
                'translate_missing' => $this->translateMissing(),
                default => ['ok' => false, 'error' => 'Unknown action.'],
            });
        } catch (RefusedInTheChat $refused) {
            return $this->json(['ok' => false, 'written' => false, 'problems' => $refused->problems]);
        } catch (Throwable $exception) {
            return $this->json(['ok' => false, 'error' => mb_substr($exception->getMessage(), 0, 800)]);
        }
    }

    /** @return array<string, mixed> */
    private function set(Request $request): array
    {
        $given = array_filter($request->all(['portion', 'translations', 'storefront', 'telegram_card']), fn (mixed $value): bool => $value !== null);
        if ($given === []) {
            return ['ok' => false, 'error' => 'Nothing to set was given: portion, translations, storefront or telegram_card.'];
        }

        return $this->recordOperation($this->update, class_basename(self::class), 'set_catalog_settings', $given, function () use ($given): array {
            $languages = array_diff_key($given, ['portion' => true]);
            $chosen = $languages === [] ? null : self::chosen($languages);
            $result = [];
            if (isset($given['portion'])) {
                $before = CatalogPortion::size();
                CatalogPortion::save($given['portion']);
                $result = ['before' => $before, ...$this->shown()];
            }
            if ($chosen !== null) {
                $before = self::languages();
                CatalogLocales::save(...$chosen);
                $result += ['languages_before' => $before, 'languages' => self::languages(), ...self::lacking(app(MissingTranslations::class)->count())];
            }

            return $result;
        });
    }

    /**
     * What the admin's button starts, once for a message however often it is handled.
     *
     * @return array<string, mixed>
     */
    private function translateMissing(): array
    {
        return $this->recordOperation($this->update, class_basename(self::class), 'translate_missing', [], function (): array {
            $asked = app(MissingTranslations::class)->ask();
            $started = array_sum($asked) > 0;

            return ['started' => $started, 'without_translation' => $asked, 'next' => $started
                ? 'Started, not finished: the translations appear on the site as they are made. Say how many products and names lacked one and that this is '
                    .'paid work of the AI model, less than a cent a product.'
                : 'Everything has its translations: nothing was started and nothing is paid for. Say so.'];
        });
    }

    /**
     * The languages as they will stand: what was named, the rest as it is. A language the site is newly offered in is
     * translated into without being named twice, as the admin's page saves it.
     *
     * @param  array{translations?: mixed, storefront?: mixed, telegram_card?: mixed}  $given
     * @return array{translations: list<string>, storefront: list<string>, telegramCard: string}
     */
    private static function chosen(array $given): array
    {
        $storefront = isset($given['storefront']) ? self::codes($given['storefront'], CatalogLocales::STOREFRONT_OPTIONS) : CatalogLocales::storefrontLocales();
        $translations = isset($given['translations']) ? self::codes($given['translations'], CatalogLocales::TRANSLATION_OPTIONS)
            : array_values(array_unique([...array_keys(CatalogLocales::contentTranslations()), ...array_diff($storefront, [CatalogLocales::CONTENT_SOURCE])]));
        [$telegramCard] = isset($given['telegram_card'])
            ? self::codes([$given['telegram_card']], CatalogLocales::telegramCardOptions(array_keys(CatalogLocales::TRANSLATION_OPTIONS)))
            : [CatalogLocales::telegramCardLocale()];
        $problems = [];
        foreach (CatalogLocales::contradictions($translations, $storefront, $telegramCard) as $reason => $languages) {
            $problems[] = ['reason' => $reason, 'languages' => $languages, 'hint' => self::HINTS[$reason]];
        }

        return $problems === [] ? ['translations' => $translations, 'storefront' => $storefront, 'telegramCard' => $telegramCard]
            : throw new RefusedInTheChat($problems);
    }

    /**
     * Languages as given; one that is not among the possible is told, not passed over.
     *
     * @param  array<string, string>  $options
     * @return list<string>
     */
    private static function codes(mixed $given, array $options): array
    {
        $codes = array_values(array_unique(array_map('strval', (array) $given)));
        $unknown = array_values(array_diff($codes, array_keys($options)));

        return $unknown === [] ? $codes : throw RefusedInTheChat::because('unknown_language', 'Not possible here. Name what is, and ask.',
            ['languages' => $unknown, 'possible' => array_keys($options)]);
    }

    /** @return array{translations: list<string>, storefront: list<string>, main: string, telegram_card: string} */
    private static function languages(): array
    {
        $storefront = CatalogLocales::storefrontLocales();

        return ['translations' => array_keys(CatalogLocales::contentTranslations()), 'storefront' => $storefront,
            'main' => $storefront[0], 'telegram_card' => CatalogLocales::telegramCardLocale()];
    }

    /**
     * @param  array{products: int, names: int}  $count
     * @return array<string, mixed>
     */
    private static function lacking(array $count): array
    {
        return ['without_translation' => $count, ...(array_sum($count) === 0 ? [] : [
            'note' => 'The bot starts on the missing translations by itself within minutes: paid work of the AI model, less than a cent a product. Say so when a '
                .'language was added or translations were asked about. translate_missing asks for all of them now, on the person\'s word.'])];
    }

    /** @return array{portion: int, min: int, max: int} */
    private function shown(): array
    {
        return ['portion' => CatalogPortion::size(), 'min' => CatalogPortion::MIN, 'max' => CatalogPortion::MAX];
    }

    public function schema(JsonSchema $schema): array
    {
        $translations = array_keys(CatalogLocales::TRANSLATION_OPTIONS);
        $storefront = array_keys(CatalogLocales::STOREFRONT_OPTIONS);

        return [
            'action' => $schema->string()->enum(['show', 'set', 'translate_missing'])->required(),
            'portion' => $schema->integer()->min(CatalogPortion::MIN)->max(CatalogPortion::MAX)->description('For set: products in one portion of the catalog.'),
            'translations' => $schema->array()->max(count($translations))->items($schema->string()->enum($translations))
                ->description('For set: every language the cards are translated into from now on, the site\'s own among them. Omit to keep.'),
            'storefront' => $schema->array()->max(count($storefront))->items($schema->string()->enum($storefront))
                ->description('For set: every language the site is offered in from now on. Omit to keep.'),
            'telegram_card' => $schema->string()->enum([CatalogLocales::CONTENT_SOURCE, ...$translations])
                ->description('For set: the language a card is shown in here, in the chat. Omit to keep.'),
        ];
    }
}
