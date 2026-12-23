<?php

namespace Tests\Feature;

use App\Services\Buyout\BuyoutSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Tests\TestCase;

/** The buyout page itself (decision of 2026-12-23): three languages, what it says of the buyer and what it never promises. */
class BuyoutPageTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://buyout.test';

    public function test_the_page_says_everything_in_each_of_its_languages(): void
    {
        $this->openTheForm(['visits' => 'Testovací 1, Praha', 'company_id' => '12345678', 'legal_address' => 'Zkušební 2, Brno', 'phone' => '+420 777 000 111']);
        foreach (['cs' => '/', 'uk' => '/uk', 'en' => '/en'] as $lang => $address) {
            $page = html_entity_decode($this->get(self::HOST.$address)->assertOk()->getContent(), ENT_QUOTES | ENT_HTML5);
            $this->assertStringContainsString('<html lang="'.$lang.'">', $page);
            foreach (Arr::except($this->dictionary($lang), ['error', 'errors', 'language']) as $group => $texts) {
                foreach (Arr::dot([$group => $texts]) as $key => $text) {
                    // Said in another state of the page, or in place of a twin.
                    if (! str_ends_with($key, '_post') && ! in_array($key, ['form.closed', 'form.closed_title', 'form.photos_again', 'privacy.who_unknown'], true)) {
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
        foreach (['errors_title', 'photos_remove', 'submit', 'sending', 'failed'] as $key) {
            $this->assertSame($this->dictionary('uk')['form'][$key], $texts['form'][$key]);
        }
        $this->assertStringContainsString('{number}', $texts['form']['photos_remove']);
    }

    public function test_bringing_a_thing_is_offered_only_where_there_is_an_address_for_it(): void
    {
        $this->openTheForm();
        $this->get(self::HOST.'/')->assertDontSee('value="person"', false)->assertSee(trans('buyout.hero.lead_post', [], 'cs'))
            ->assertSee(trans('buyout.how.steps.handover.text_post', [], 'cs'))->assertDontSee(trans('buyout.how.steps.handover.text', [], 'cs'));

        BuyoutSite::save(['visits' => 'Testovací 1, Praha']);
        $this->get(self::HOST.'/')->assertSee('value="person"', false)->assertSee('Testovací 1, Praha')->assertSee(trans('buyout.hero.lead', [], 'cs'));
    }

    public function test_the_head_names_the_page_its_twins_and_only_what_is_known_of_the_buyer(): void
    {
        $page = $this->get(self::HOST.'/uk')->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="http://buyout.test/uk">', $page);
        foreach (['cs' => '/', 'uk' => '/uk', 'en' => '/en', 'x-default' => '/'] as $lang => $path) {
            $this->assertStringContainsString('hreflang="'.$lang.'" href="http://buyout.test'.$path.'"', $page);
        }
        $this->assertStringContainsString('<meta property="og:image" content="http://buyout.test/vykup/og-uk.png">', $page);
        $this->assertStringContainsString('href="/vykup/icon.svg"', $page);
        $this->assertStringNotContainsString('noindex', $page);
        $this->assertStringNotContainsString('ld+json', $page);

        BuyoutSite::save(['legal_name' => 'Jan </script> Test', 'email' => 'vykup@example.com', 'name' => 'Výkup Test']);
        $page = $this->get(self::HOST.'/')->getContent();
        $this->assertSame(1, preg_match('/<script type="application\/ld\+json">(.+?)<\/script>/s', $page, $facts));
        $this->assertSame(['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => 'Výkup Test', 'legalName' => 'Jan </script> Test',
            'email' => 'vykup@example.com', 'url' => 'http://buyout.test/'], json_decode($facts[1], true));
        $this->assertStringNotContainsString('</script> Test', $page);
    }

    public function test_the_privacy_text_and_the_foot_name_the_buyer_of_the_settings(): void
    {
        $this->openTheForm(['company_id' => '12345678', 'legal_address' => 'Zkušební 2, Brno']);
        $page = $this->get(self::HOST.'/')->getContent();

        $this->assertStringContainsString('Vaše údaje zpracovává: Jan Test, IČO 12345678, Zkušební 2, Brno.', $page);
        $this->assertStringContainsString('dvanáct měsíců od poslední změny', $page);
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
