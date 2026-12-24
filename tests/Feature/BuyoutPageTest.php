<?php

namespace Tests\Feature;

use App\Models\BuyoutRequest;
use App\Services\Buyout\BuyoutSite;
use App\Services\Buyout\BuyoutTerms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Tests\TestCase;

/** The buyout page itself (decision of 2026-12-23): three languages, what it says of the buyer and what it never promises. */
class BuyoutPageTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://buyout.test';

    private const PAGES = ['cs' => '/', 'uk' => '/uk', 'en' => '/en'];

    /** Every term set, each to a value of its own. */
    private const TERMS = ['reply_hours' => 24, 'offer_days' => 14, 'postage' => 'refund', 'return_cost' => 'shop', 'payout' => ['cash', 'transfer'],
        'payout_days' => 3, 'kinds_off' => ['monitor'], 'whatsapp' => '+420 777 000 222', 'telegram' => 'vykup_test',
        'examples' => [['model' => 'Lenovo ThinkPad T14', 'price' => 7200], ['model' => 'iPhone 13', 'price' => 6500], ['model' => 'Dell 5420', 'price' => 12500]]];

    public function test_the_page_says_everything_in_each_of_its_languages(): void
    {
        $this->openTheForm(['visits' => 'Testovací 1, Praha', 'company_id' => '12345678', 'legal_address' => 'Zkušební 2, Brno', 'phone' => '+420 777 000 111', ...self::TERMS]);
        foreach (self::PAGES as $lang => $address) {
            $page = html_entity_decode($this->get(self::HOST.$address)->assertOk()->getContent(), ENT_QUOTES | ENT_HTML5);
            $this->assertStringContainsString('<html lang="'.$lang.'">', $page);
            foreach (Arr::except($this->dictionary($lang), ['error', 'errors', 'language', 'terms', 'follow', 'kind_page', 'pages']) as $group => $texts) {
                foreach (Arr::dot([$group => $texts]) as $key => $text) {
                    // Said in another state of the page, or in place of a twin.
                    $text = str_replace(':kinds', $this->kindsSaid($lang), $text);
                    if (! str_ends_with($key, '_post') && ! in_array($key, ['hero.lead_any', 'what.and', 'form.closed', 'form.closed_title', 'form.photos_again', 'privacy.who_unknown'], true)) {
                        $this->assertStringContainsString($text, $page, "{$lang}: {$key}");
                    }
                }
            }
        }
    }

    public function test_the_three_dictionaries_have_the_same_keys_and_each_its_own_letters(): void
    {
        $czech = Arr::dot($this->dictionary('cs'));
        foreach (['uk', 'en'] as $lang) {
            $this->assertSame(array_keys($czech), array_keys(Arr::dot($this->dictionary($lang))), $lang);
        }
        foreach (['cs', 'en'] as $lang) {
            $this->assertSame([], preg_grep('/\p{Cyrillic}/u', Arr::dot($this->dictionary($lang))), $lang);
        }
        $this->assertSame([], preg_grep('/[ыэъё]/iu', Arr::dot($this->dictionary('uk'))));
        foreach (BuyoutSite::LANGUAGES as $lang) {
            $this->assertSame([], preg_grep('/^\s*$|ningre/iu', Arr::dot($this->dictionary($lang))), $lang);
        }
    }

    /** How fast, who pays the postage and any guarantee come with the offer: the page has nobody's word on them. */
    public function test_the_page_promises_nothing_the_shop_has_not_said(): void
    {
        $promises = '/zdarma|do \d+ (hodin|dn)|ihned|okamžit|záruk|garanc|nejvyšší|nejlepší|безкоштовн|негайно|гаранті|найкращ|найвищ|\bfree\b|instant|guarantee|\bbest\b|highest|within \d/iu';
        foreach (BuyoutSite::LANGUAGES as $lang) {
            $this->assertSame([], preg_grep($promises, Arr::dot($this->dictionary($lang))), $lang);
        }
    }

    /** A term nobody set is a promise nobody made: neither its sentence nor a trace of it is on the page. */
    public function test_a_term_is_silent_until_it_is_set_and_then_said_in_each_language(): void
    {
        $this->openTheForm(['visits' => 'Testovací 1, Praha']);
        foreach (self::PAGES as $lang => $address) {
            $page = $this->said($address);
            foreach (Arr::except($this->dictionary($lang)['terms'], ['left']) as $sentences) {
                foreach (Arr::flatten((array) $sentences) as $sentence) {
                    foreach (explode('|', $sentence) as $form) {
                        $this->assertDoesNotMatchRegularExpression('/'.str_replace('§', '\d+', preg_quote(str_replace(':count', '§', $form), '/')).'/u', $page, $lang);
                    }
                }
            }
            // What is left open is said to come with the price, which is always true.
            $this->assertStringContainsString($this->dictionary($lang)['terms']['left']['both'], $page);
            foreach (['paid.title', 'ask.items.payment.q', 'talk.services'] as $key) {
                $this->assertStringNotContainsString(Arr::get($this->dictionary($lang), $key), $page, $lang.': '.$key);
            }
            $this->assertStringNotContainsString($this->dictionary($lang)['what']['off'].'</small>', $page);
            $this->assertStringNotContainsString('wa.me', $page);
            $this->assertStringNotContainsString('t.me', $page);
        }

        BuyoutSite::save(self::TERMS);
        foreach (self::PAGES as $lang => $address) {
            $page = $this->said($address);
            $terms = $this->dictionary($lang)['terms'];
            foreach ([$terms['postage']['refund'], $terms['return']['shop'], $terms['payout']['both'], $this->dictionary($lang)['ask']['items']['payment']['q'],
                'https://wa.me/420777000222', 'https://t.me/vykup_test', "12\u{00A0}500\u{00A0}Kč"] as $sentence) {
                $this->assertStringContainsString($sentence, $page, $lang);
            }
            foreach (Arr::except(BuyoutTerms::said(BuyoutSite::forPage($lang), $lang), ['left']) as $name => $sentence) {
                $this->assertNotNull($sentence, $name);
                $this->assertStringContainsString($sentence, $page, $lang.': '.$name);
            }
            foreach ($terms['left'] as $sentence) {
                $this->assertStringNotContainsString($sentence, $page, $lang);
            }
        }
    }

    public function test_each_value_of_a_term_has_a_sentence_of_its_own(): void
    {
        $this->openTheForm(['visits' => 'Testovací 1, Praha']);
        foreach (BuyoutSite::LANGUAGES as $lang) {
            $terms = $this->dictionary($lang)['terms'];
            foreach (['postage' => 'postage', 'return_cost' => 'return'] as $field => $name) {
                $this->assertEqualsCanonicalizing(BuyoutSite::CHOICES[$field], array_keys($terms[$name]));
                foreach (BuyoutSite::CHOICES[$field] as $value) {
                    BuyoutSite::save([$field => $value]);
                    $this->assertSame($terms[$name][$value], BuyoutTerms::said(BuyoutSite::forPage($lang), $lang)[$name]);
                }
            }
            foreach (['cash' => ['cash'], 'transfer' => ['transfer'], 'both' => ['transfer', 'cash']] as $key => $payout) {
                BuyoutSite::save(['payout' => $payout]);
                $this->assertSame($terms['payout'][$key], BuyoutTerms::said(BuyoutSite::forPage($lang), $lang)['payout']);
            }
        }
        // With one of the two set, only the other is still to come with the price.
        BuyoutSite::save(['postage' => null]);
        $this->assertSame($this->dictionary('cs')['terms']['left']['postage'], BuyoutTerms::said(BuyoutSite::forPage(), 'cs')['left']);
        BuyoutSite::save(['postage' => 'shop', 'payout' => []]);
        $this->assertSame($this->dictionary('cs')['terms']['left']['payout'], BuyoutTerms::said(BuyoutSite::forPage(), 'cs')['left']);
    }

    public function test_cash_is_not_promised_where_nobody_can_come(): void
    {
        $this->openTheForm(['payout' => ['cash']]);
        $this->assertNull(BuyoutTerms::said(BuyoutSite::forPage(), 'cs')['payout']);
        $this->assertStringNotContainsString($this->dictionary('cs')['ask']['items']['payment']['q'], $this->said('/'));

        BuyoutSite::save(['payout' => ['cash', 'transfer']]);
        $this->assertSame($this->dictionary('cs')['terms']['payout']['transfer'], BuyoutTerms::said(BuyoutSite::forPage(), 'cs')['payout']);
    }

    public function test_a_number_brings_the_form_of_the_word_its_language_asks_for(): void
    {
        foreach ([
            ['cs', 'reply_hours', 'reply', [1 => '1 hodiny', 2 => '2 hodin', 24 => '24 hodin']],
            ['cs', 'offer_days', 'offer', [1 => '1 den', 3 => '3 dny', 14 => '14 dní', 22 => '22 dní']],
            ['cs', 'payout_days', 'payout_days', [1 => '1 pracovního dne', 2 => '2 pracovních dnů', 10 => '10 pracovních dnů']],
            ['uk', 'reply_hours', 'reply', [1 => '1 години', 21 => '21 години', 24 => '24 годин', 48 => '48 годин']],
            ['uk', 'offer_days', 'offer', [1 => '1 день', 2 => '2 дні', 14 => '14 днів', 21 => '21 день', 33 => '33 дні']],
            ['uk', 'payout_days', 'payout_days', [1 => '1 робочого дня', 3 => '3 робочих днів']],
            ['en', 'reply_hours', 'reply', [1 => '1 hour (', 2 => '2 hours (']], ['en', 'offer_days', 'offer', [1 => '1 day.', 14 => '14 days']],
            ['en', 'payout_days', 'payout_days', [1 => '1 working day of', 3 => '3 working days']],
        ] as [$lang, $field, $name, $forms]) {
            foreach ($forms as $number => $words) {
                BuyoutSite::save([$field => $number]);
                $said = str_replace("\u{00A0}", ' ', (string) BuyoutTerms::said(BuyoutSite::forPage($lang), $lang)[$name]);
                $this->assertStringContainsString($words, $said, $lang);
            }
        }
    }

    public function test_a_kind_that_is_not_bought_now_is_shown_and_cannot_be_chosen(): void
    {
        $this->openTheForm(['kinds_off' => ['monitor', 'other']]);
        $page = $this->said('/');

        $this->assertMatchesRegularExpression('/value="monitor" disabled/', $page);
        $this->assertMatchesRegularExpression('/value="notebook" required/', $page);
        $this->assertStringNotContainsString('data-kind="monitor"', $page);
        $this->assertStringContainsString('data-scene="monitor"', $page);
        $this->assertSame(3, substr_count($page, $this->dictionary('cs')['what']['off'].'</small>'));
        $this->assertSame(['notebook', 'phone', 'tablet', 'computer', 'component'], BuyoutSite::forPage()['kinds_on']);
        // the outlines the first screen draws on its laptop are those of the kinds that are bought
        $this->assertStringContainsString('data-kinds="notebook phone tablet computer component"', $page);
    }

    public function test_past_purchases_show_from_three_on(): void
    {
        $this->openTheForm(['examples' => array_slice(self::TERMS['examples'], 0, 2)]);
        $this->assertStringNotContainsString('iPhone 13', $this->said('/'));
        BuyoutSite::save(['examples' => self::TERMS['examples']]);
        $this->assertStringContainsString('iPhone 13', $this->said('/'));
    }

    /** Nothing here waits for a script: every part stands in the page as it is sent, with the lists of every kind. */
    public function test_without_scripts_the_page_carries_every_part(): void
    {
        $this->openTheForm(self::TERMS);
        $page = $this->said('/');

        foreach (['name="specs"', 'name="quantity"', 'name="age"', 'name="extras[]"', 'name="accounts"', 'name="reply"', 'id="ceny"', 'id="pred-odeslanim"',
            'id="otazky"', '<summary>', '/vykup/art/sim.svg', '/vykup/art/ask.svg'] as $part) {
            $this->assertStringContainsString($part, $page);
        }
        preg_match_all('/<(\w+)[^>]*data-for="([^"]+)"([^>]*)>/', $page, $lines, PREG_SET_ORDER);
        $this->assertCount(15, $lines);
        foreach ($lines as $line) {
            $this->assertStringNotContainsString('hidden', $line[0]);
            $this->assertSame([], array_diff(explode(' ', $line[2]), BuyoutRequest::KINDS));
        }
    }

    public function test_the_form_waits_until_the_settings_say_who_buys_and_how_to_reach_them(): void
    {
        $this->get(self::HOST.'/')->assertOk()->assertSee('data-closed', false)->assertDontSee('<form', false)
            ->assertSee(trans('buyout.privacy.who_unknown', [], 'cs'));

        BuyoutSite::save(['legal_name' => 'Jan Test']);
        $this->get(self::HOST.'/')->assertDontSee('<form', false);

        BuyoutSite::save(['phone' => '+420 777 000 111']);
        $this->get(self::HOST.'/')->assertSee('<form', false)->assertDontSee('data-closed', false);

        BuyoutSite::save(['closed' => true]);
        $this->get(self::HOST.'/')->assertDontSee('<form', false)->assertSee(trans('buyout.form.closed', [], 'cs'));
    }

    public function test_the_page_calls_itself_what_it_does_until_it_has_a_name(): void
    {
        foreach (['cs' => '/', 'uk' => '/uk', 'en' => '/en'] as $lang => $address) {
            $this->get(self::HOST.$address)->assertSee('<title>'.trans('buyout.meta.title', [], $lang).'</title>', false)
                ->assertSee(trans('buyout.brand', [], $lang));
        }
        BuyoutSite::save(['name' => 'Výkup Test']);
        $this->get(self::HOST.'/en')->assertSee('<title>'.trans('buyout.meta.title', [], 'en').' – Výkup Test</title>', false)
            ->assertDontSee(trans('buyout.brand', [], 'en').'</a>', false);
    }

    /** The pictures stand at fixed addresses, outside the build: a missing one would be noticed only with scripts off. */
    public function test_every_picture_the_page_names_is_there(): void
    {
        $this->openTheForm();
        $pages = implode('', array_map(fn (string $address): string => (string) $this->get(self::HOST.$address)->getContent(), ['/', '/uk', '/en', '/nothing']));
        preg_match_all('~(?<!/build)/vykup/[\w./-]+~', $pages, $named);

        $this->assertGreaterThan(14, count(array_unique($named[0])));
        foreach (array_unique($named[0]) as $file) {
            $this->assertFileExists(public_path($file));
        }
    }

    /** What the script says is given to it as data, in the language of the page, and cannot break out of its block. */
    public function test_the_script_is_given_the_texts_it_says(): void
    {
        $this->openTheForm();
        $this->assertSame(1, preg_match('/<script type="application\/json" id="page-data">(.+?)<\/script>/s', $this->get(self::HOST.'/uk')->getContent(), $data));
        $texts = json_decode($data[1], true);

        $this->assertSame($this->dictionary('uk')['errors'], $texts['errors']);
        foreach (['errors_title', 'photos_remove', 'submit', 'sending', 'failed', 'specs_examples'] as $key) {
            $this->assertSame($this->dictionary('uk')['form'][$key], $texts['form'][$key]);
        }
        $this->assertStringContainsString('{number}', $texts['form']['photos_remove']);
    }

    public function test_bringing_a_thing_is_offered_only_where_there_is_an_address_for_it(): void
    {
        $this->openTheForm();
        $this->get(self::HOST.'/')->assertDontSee('value="person"', false)->assertSee(str_replace(':kinds', $this->kindsSaid('cs'), trans('buyout.hero.lead_post', [], 'cs')))
            ->assertSee(trans('buyout.how.steps.handover.text_post', [], 'cs'))->assertDontSee(trans('buyout.how.steps.handover.text', [], 'cs'));

        BuyoutSite::save(['visits' => 'Testovací 1, Praha']);
        $this->get(self::HOST.'/')->assertSee('value="person"', false)->assertSee('Testovací 1, Praha')->assertSee(str_replace(':kinds', $this->kindsSaid('cs'), trans('buyout.hero.lead', [], 'cs')));
    }

    public function test_the_head_names_the_page_its_twins_and_its_pictures(): void
    {
        $this->openTheForm();
        $page = $this->get(self::HOST.'/uk')->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="http://buyout.test/uk">', $page);
        $this->assertStringContainsString('<meta property="og:url" content="http://buyout.test/uk">', $page);
        foreach (['cs' => '/', 'uk' => '/uk', 'en' => '/en', 'x-default' => '/'] as $lang => $path) {
            $this->assertStringContainsString('hreflang="'.$lang.'" href="http://buyout.test'.$path.'"', $page);
        }
        $this->assertStringContainsString('<meta property="og:image" content="http://buyout.test/vykup/og-uk.png">', $page);
        $this->assertStringContainsString('<meta property="og:image:alt" content="', $page);
        // The PNG stands first: search engines take no SVG for the icon of a site.
        $this->assertMatchesRegularExpression('~href="/vykup/icon-192\.png".+href="/vykup/icon\.svg"~s', $page);
        $this->assertStringNotContainsString('noindex', $page);
        $this->assertSame([192, 192], array_slice((array) getimagesize(public_path('vykup/icon-192.png')), 0, 2));
    }

    /** What search engines are told as data is what the settings hold, field by field, and nothing for an empty one. */
    public function test_the_structured_data_says_only_what_the_settings_hold(): void
    {
        $this->openTheForm();
        $buyer = ['@type' => 'Organization', '@id' => 'http://buyout.test/#organization', 'name' => 'Jan Test', 'legalName' => 'Jan Test', 'email' => 'vykup@example.com',
            'url' => 'http://buyout.test/', 'logo' => 'http://buyout.test/vykup/icon-192.png'];
        // Without a name of its own the site has none to tell: the one it falls back to changes with the language.
        $this->assertSame(['@context' => 'https://schema.org', '@graph' => [$buyer]], $this->facts('/'));

        BuyoutSite::save(['legal_name' => 'Jan </script> Test', 'name' => 'Výkup Test', 'company_id' => '12345678', 'legal_address' => 'Zkušební 2, Brno', 'phone' => '+420 777 000 111']);
        $buyer = ['@type' => 'Organization', '@id' => 'http://buyout.test/#organization', 'name' => 'Výkup Test', 'legalName' => 'Jan </script> Test', 'identifier' => '12345678',
            'address' => 'Zkušební 2, Brno', 'telephone' => '+420 777 000 111', 'email' => 'vykup@example.com', 'url' => 'http://buyout.test/', 'logo' => 'http://buyout.test/vykup/icon-192.png'];
        $this->assertSame([$buyer, ['@type' => 'WebSite', '@id' => 'http://buyout.test/#website', 'name' => 'Výkup Test', 'url' => 'http://buyout.test/', 'inLanguage' => 'cs',
            'publisher' => ['@id' => 'http://buyout.test/#organization']]], $this->facts('/')['@graph']);
        // The name of a site is read at the root of its domain only.
        $this->assertSame([$buyer], $this->facts('/en')['@graph']);
        $this->assertStringNotContainsString('</script> Test', $this->get(self::HOST.'/')->getContent());
    }

    public function test_only_a_page_that_can_take_an_offer_is_for_search_engines(): void
    {
        $kept = function (string $page): void {
            $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $page);
            foreach (['rel="canonical"', '<link rel="alternate"', 'og:url', 'ld+json'] as $sign) {
                $this->assertStringNotContainsString($sign, $page);
            }
        };
        $kept($this->get(self::HOST.'/')->getContent());
        BuyoutSite::save(['legal_name' => 'Jan Test']);
        $kept($this->get(self::HOST.'/')->getContent());

        // Closed for a while is still a site that buys.
        $this->openTheForm(['closed' => true]);
        $this->assertStringNotContainsString('noindex', $this->get(self::HOST.'/')->getContent());

        BuyoutSite::save(['closed' => false]);
        $kept($this->post(self::HOST.'/', ['kind' => 'notebook'])->assertStatus(422)->getContent());
        $offer = BuyoutRequest::query()->create(['kind' => 'phone', 'model' => 'Nokia 3310', 'condition' => 'works', 'handover' => 'post', 'name' => 'Eva', 'email' => 'eva@example.com']);
        $kept($this->get(self::HOST.'/hotovo/'.$offer->link_key)->assertOk()->getContent());
    }

    /** A kind that is switched off is not promised above the tile that says so, nor to those who read only the head. */
    public function test_neither_the_head_nor_the_lead_names_a_kind_that_is_off(): void
    {
        $this->openTheForm(['kinds_off' => ['notebook', 'phone']]);
        foreach (self::PAGES as $lang => $address) {
            $page = $this->said($address);
            preg_match('~<head>.+?</head>~s', $page, $head);
            preg_match('~<h1>.+?</h1>\s*<p class="lead">(.+?)</p>~s', $page, $lead);
            $this->assertStringContainsString($this->kindsSaid($lang), $lead[1]);
            foreach (['notebook', 'phone'] as $kind) {
                $this->assertStringNotContainsStringIgnoringCase($this->dictionary($lang)['what']['items'][$kind], $head[0].$lead[1], $lang);
            }
        }

        BuyoutSite::save(['kinds_off' => array_values(array_diff(BuyoutRequest::KINDS, ['monitor']))]);
        $this->assertStringContainsString("Vykupujeme použité monitory z\u{00A0}celého Česka.", $this->said('/'));

        // «Other» alone has no name: the sentence does without one.
        BuyoutSite::save(['kinds_off' => array_values(array_diff(BuyoutRequest::KINDS, ['other']))]);
        foreach (self::PAGES as $lang => $address) {
            $page = $this->said($address);
            $this->assertStringContainsString($this->dictionary($lang)['hero']['lead_any_post'], $page);
            $this->assertStringNotContainsString(':kinds', $page);
        }
    }

    public function test_short_words_and_numbers_stay_with_what_follows_them(): void
    {
        foreach (BuyoutSite::LANGUAGES as $lang) {
            $texts = Arr::dot($this->dictionary($lang));
            // The views escape what they print: an entity would be read by the visitor.
            $this->assertSame([], preg_grep('/&\w+;/', $texts), $lang);
            $seen = array_filter($texts, fn (string $key): bool => preg_match('/^(meta\..+|pages\.\w+\.(title|description))$/', $key) !== 1, ARRAY_FILTER_USE_KEY);
            $this->assertSame([], preg_grep('/:count \p{L}/u', $seen), $lang);
            if ($lang !== 'en') {
                $this->assertSame([], preg_grep('/(?<![\p{L}\p{N}’])\p{L} \S/u', $seen), $lang);
            }
        }
    }

    public function test_the_privacy_text_and_the_foot_name_the_buyer_of_the_settings(): void
    {
        $this->openTheForm(['company_id' => '12345678', 'legal_address' => 'Zkušební 2, Brno']);
        $page = $this->get(self::HOST.'/')->getContent();

        $this->assertStringContainsString("Vaše údaje zpracovává Jan Test, IČO\u{00A0}12345678, Zkušební 2, Brno.", $page);
        $this->assertStringContainsString('dvanáct měsíců po poslední změně', $page);
        $this->assertStringContainsString('mailto:vykup@example.com', $page);
    }

    public function test_a_wrong_setting_saves_nothing_and_an_empty_one_clears_its_field(): void
    {
        $this->openTheForm(['name' => 'Výkup Test']);
        try {
            BuyoutSite::save(['name' => 'Jiný', 'email' => 'not a mail']);
            $this->fail('A wrong mail was taken.');
        } catch (InvalidArgumentException) {
            $this->assertSame('Výkup Test', BuyoutSite::get()['name']);
        }
        BuyoutSite::save(['name' => ' ']);
        $this->assertSame(trans('buyout.brand', [], 'cs'), BuyoutSite::forPage()['name']);
    }

    public function test_a_wrong_term_is_refused_and_nothing_is_saved(): void
    {
        $this->openTheForm();
        $before = BuyoutSite::get();
        foreach ([['reply_hours' => 0], ['reply_hours' => 241], ['reply_hours' => '1.5'], ['offer_days' => 61], ['payout_days' => -1], ['payout_days' => 31], ['postage' => 'nobody'],
            ['return_cost' => 'refund'], ['payout' => ['card']], ['kinds_off' => ['car']], ['kinds_off' => BuyoutRequest::KINDS],
            ['whatsapp' => '777 000 111'], ['whatsapp' => 'call'], ['telegram' => 'a b'], ['telegram' => 'https://example.com/vykup'],
            ['examples' => [['model' => 'Dell', 'price' => 0]]], ['examples' => [['model' => '', 'price' => 100]]], ['examples' => [['model' => 'Dell', 'price' => 'sto']]],
            ['examples' => [['model' => str_repeat('x', 81), 'price' => 100]]], ['examples' => array_fill(0, 9, ['model' => 'Dell', 'price' => 100])]] as $wrong) {
            try {
                BuyoutSite::save(['name' => 'Jiný', ...$wrong]);
                $this->fail('Taken: '.json_encode($wrong));
            } catch (InvalidArgumentException) {
                $this->assertSame($before, BuyoutSite::get());
            }
        }

        foreach (['@vykup_test', 'https://t.me/vykup_test', 'vykup_test'] as $name) {
            $this->assertSame('vykup_test', BuyoutSite::save(['telegram' => $name])['telegram']);
        }
        $this->assertSame('+420 777 000 222', BuyoutSite::save(['whatsapp' => '00420 777 000 222'])['whatsapp']);
        // As the admin's form sends them: numbers as text, a row left empty, everything emptied again.
        $this->assertSame([['model' => 'Dell 5420', 'price' => 5400]], BuyoutSite::save(['examples' => ['a' => ['model' => ' Dell  5420 ', 'price' => '5400'], 'b' => ['model' => null, 'price' => null]]])['examples']);
        BuyoutSite::save([...self::TERMS, 'reply_hours' => '48']);
        $this->assertSame(48, BuyoutSite::get()['reply_hours']);
        BuyoutSite::save(array_map(fn (): string => '', self::TERMS));
        $this->assertSame($before, BuyoutSite::get());
    }

    /** @return array<string, mixed> the structured data of a page */
    private function facts(string $address): array
    {
        $this->assertSame(1, preg_match('/<script type="application\/ld\+json">(.+?)<\/script>/s', (string) $this->get(self::HOST.$address)->getContent(), $facts));

        return json_decode($facts[1], true);
    }

    /** The kinds that are bought now, as the lead names them. */
    private function kindsSaid(string $lang): string
    {
        $names = array_map(mb_lcfirst(...), array_values(array_intersect_key($this->dictionary($lang)['what']['items'], array_flip(BuyoutSite::forPage()['kinds_on']))));

        return implode(', ', array_slice($names, 0, -1)).$this->dictionary($lang)['what']['and'].end($names);
    }

    private function said(string $address): string
    {
        return html_entity_decode((string) $this->get(self::HOST.$address)->assertOk()->getContent(), ENT_QUOTES | ENT_HTML5);
    }

    /** @param  array<string, mixed>  $more */
    private function openTheForm(array $more = []): void
    {
        BuyoutSite::save(['legal_name' => 'Jan Test', 'email' => 'vykup@example.com', ...$more]);
    }

    /** @return array<string, mixed> */
    private function dictionary(string $lang): array
    {
        return require lang_path($lang.'/buyout.php');
    }
}
