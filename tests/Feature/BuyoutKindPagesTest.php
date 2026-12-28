<?php

namespace Tests\Feature;

use App\Models\BuyoutRequest;
use App\Services\Buyout\BuyoutKindPages;
use App\Services\Buyout\BuyoutSite;
use App\Services\Buyout\BuyoutStamp;
use DOMDocument;
use DOMXPath;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** The pages of one kind of goods each (decision of 2026-12-24): their addresses, heads, words and links, all from one list. */
class BuyoutKindPagesTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://buyout.test';

    protected function setUp(): void
    {
        parent::setUp();
        BuyoutSite::save(['legal_name' => 'Jan Test', 'email' => 'vykup@example.com']);
    }

    public function test_every_page_has_an_address_a_head_and_one_heading_of_its_own_in_each_language(): void
    {
        foreach (BuyoutSite::LANGUAGES as $lang) {
            $seen = [];
            foreach ([null, ...BuyoutKindPages::keys()] as $key) {
                $address = self::HOST.BuyoutKindPages::path($lang, $key);
                $page = $this->page($address);
                $said = fn (string $path): array => array_map(fn ($node): string => trim($node->nodeValue), iterator_to_array($page->query($path), false));
                $this->assertCount(1, $said('//h1'), $address);
                $this->assertSame([], $said('//meta[@name="robots"]/@content'), $address);
                $this->assertSame([$address], $said('//link[@rel="canonical"]/@href'));
                $this->assertSame([$address], $said('//meta[@property="og:url"]/@content'));
                // The twins are the same list on each of them, so every page names those that name it.
                $twins = array_combine($said('//link[@rel="alternate"]/@hreflang'), $said('//link[@rel="alternate"]/@href'));
                $this->assertSame(['cs', 'uk', 'en', 'x-default'], array_keys($twins));
                foreach (BuyoutSite::LANGUAGES as $other) {
                    $this->assertSame(self::HOST.BuyoutKindPages::path($other, $key), $twins[$other]);
                }
                $this->assertSame($twins['cs'], $twins['x-default']);
                foreach (['title' => '//title', 'h1' => '//h1', 'description' => '//meta[@name="description"]/@content'] as $what => $path) {
                    $seen[$what][] = $said($path)[0];
                }
                $this->assertSame($said('//title'), $said('//meta[@property="og:title"]/@content'));
                $this->assertSame($said('//meta[@name="description"]/@content'), $said('//meta[@property="og:description"]/@content'));
            }
            foreach ($seen as $what => $texts) {
                $this->assertSame($texts, array_values(array_unique($texts)), $lang.': '.$what);
            }
        }
    }

    /** A page whose text is a neighbour's with the noun changed would be a doorway: each has words enough of its own. */
    public function test_every_page_has_words_of_its_own(): void
    {
        foreach (BuyoutSite::LANGUAGES as $lang) {
            $pages = trans('buyout.pages', [], $lang);
            $this->assertEqualsCanonicalizing(BuyoutKindPages::keys(), array_keys($pages));
            $sentences = [];
            foreach ($pages as $key => $words) {
                $own = [];
                array_walk_recursive($words, function (string $text) use (&$own): void {
                    $own[] = $text;
                });
                $this->assertGreaterThan(300, count(preg_split('/\s+/u', implode(' ', $own))), $lang.': '.$key);
                foreach (array_filter($own, fn (string $text): bool => mb_strlen($text) > 60) as $text) {
                    $this->assertNotContains($text, $sentences, $lang.': '.$key);
                    $sentences[] = $text;
                }
            }
        }
    }

    public function test_a_page_opens_the_form_with_its_kind_and_the_lines_about_it(): void
    {
        $this->assertSame([], $this->chosen($this->page(self::HOST.'/')));
        foreach (BuyoutKindPages::keys() as $key) {
            $kind = BuyoutKindPages::kind($key);
            $page = $this->page(self::HOST.BuyoutKindPages::path('cs', $key));
            $this->assertSame([$kind], $this->chosen($page), $key);
            $this->assertSame(trans('buyout.form.specs_examples.'.$kind, [], 'cs'), $page->query('//input[@id="specs"]/@placeholder')->item(0)->nodeValue);
            $this->assertGreaterThan(0, $page->query('//ul[contains(@class, "todo")]/li[not(@hidden)]')->length);
            foreach ($page->query('//ul[contains(@class, "todo")]/li') as $line) {
                $this->assertSame(! in_array($kind, explode(' ', $line->getAttribute('data-for')), true), $line->hasAttribute('hidden'), $key);
            }
            $this->assertSame(in_array($kind, BuyoutRequest::KINDS_WITH_ACCOUNTS, true) ? 0 : 1, $page->query('//fieldset[@data-field="accounts"][@hidden]')->length, $key);
        }
        // A part may be a disk with somebody's data on it.
        $this->assertStringContainsString(trans('buyout.prepare.items.disk.title', [], 'cs'), $this->text('/vykup-pc-komponentu', '//li[@data-for="component other"][not(@hidden)]'));
    }

    public function test_a_refused_form_comes_back_on_the_page_it_was_sent_from(): void
    {
        $form = ['lang' => 'uk', 'page' => 'monitors', 'model' => 'Dell U2720Q', 'started' => BuyoutStamp::make()];
        $this->travel(10)->seconds();
        $page = $this->read($this->post(self::HOST.'/', [...$form, 'kind' => 'tablet'])->assertStatus(422)->getContent());
        $this->assertSame(trans('buyout.pages.monitors.h1', [], 'uk'), $page->query('//h1')->item(0)->textContent);
        $this->assertSame('Dell U2720Q', $page->query('//input[@id="model"]/@value')->item(0)->nodeValue);
        $this->assertSame('monitors', $page->query('//input[@name="page"]/@value')->item(0)->nodeValue);
        $this->assertSame('noindex, nofollow', $page->query('//meta[@name="robots"]/@content')->item(0)->nodeValue);
        $this->assertSame(['tablet'], $this->chosen($page));

        // What was left empty stays empty: the page does not choose for the visitor a second time.
        $this->assertSame([], $this->chosen($this->read($this->post(self::HOST.'/', $form)->assertStatus(422)->getContent())));

        foreach (['nothing', '', ['monitors'], null] as $unknown) {
            $page = $this->read($this->post(self::HOST.'/', [...$form, 'page' => $unknown])->assertStatus(422)->getContent());
            $this->assertSame(trans('buyout.hero.title', [], 'uk'), $page->query('//h1')->item(0)->textContent);
        }
        $this->assertSame(0, BuyoutRequest::query()->count());
    }

    /** PHP throws the whole form away then, the name of the page with it. */
    public function test_more_than_the_server_takes_comes_back_on_the_page_it_was_sent_from(): void
    {
        $much = ['CONTENT_LENGTH' => 1 << 40, 'HTTP_REFERER' => self::HOST.'/en/sell-pc-parts'];
        $page = $this->read($this->call('POST', self::HOST.'/', server: $much)->assertStatus(422)->assertSee(trans('buyout.errors.photos_heavy', [], 'en'))->getContent());

        $this->assertSame(trans('buyout.pages.components.h1', [], 'en'), $page->query('//h1')->item(0)->textContent);
        $this->assertSame(['component'], $this->chosen($page));
        $this->assertSame('1', $page->query('//input[@id="quantity"]/@value')->item(0)->nodeValue);
    }

    /**
     * After a refusal the browser stands at the address of the form, which is no page's own. A form sent from there that is
     * too large has neither a field nor a Referer to tell where it began: only the address it was sent to does.
     */
    public function test_a_form_too_large_after_a_refusal_still_comes_back_on_its_page_in_its_language(): void
    {
        foreach (BuyoutSite::LANGUAGES as $lang) {
            foreach ([null, ...BuyoutKindPages::keys()] as $key) {
                $sentTo = fn (DOMXPath $page): string => self::HOST.strtok($page->query('//form[@data-state="form"]/@action')->item(0)->nodeValue, '#');
                $first = $sentTo($this->page(self::HOST.BuyoutKindPages::path($lang, $key)));
                // One visitor may send only a few forms a minute.
                Cache::flush();
                $refused = $this->read($this->post($first, ['lang' => $lang, 'page' => $key, 'started' => BuyoutStamp::make()])->assertStatus(422)->getContent());
                $again = $sentTo($refused);
                $this->assertSame($first, $again);

                foreach ([$again, self::HOST.'/', null] as $from) {
                    $much = array_filter(['CONTENT_LENGTH' => 1 << 40, 'HTTP_REFERER' => $from]);
                    $page = $this->read($this->call('POST', $again, server: $much)->assertStatus(422)->assertSee(trans('buyout.errors.photos_heavy', [], $lang))->getContent());
                    $this->assertSame($lang, $page->query('/html/@lang')->item(0)->nodeValue);
                    $this->assertSame(trans($key === null ? 'buyout.hero.title' : "buyout.pages.{$key}.h1", [], $lang), $page->query('//h1')->item(0)->textContent);
                    $this->assertSame($key === null ? [] : [BuyoutKindPages::kind($key)], $this->chosen($page));
                    $this->assertSame($again, $sentTo($page));
                }
                $this->call('POST', $again, server: ['CONTENT_LENGTH' => 1 << 40, 'HTTP_ACCEPT' => 'application/json'])->assertStatus(422)
                    ->assertExactJson(['errors' => ['photos' => [trans('buyout.errors.photos_heavy', [], $lang)]]]);
            }
        }
    }

    public function test_the_address_of_the_form_says_nothing_against_the_form_itself(): void
    {
        $address = self::HOST.'/?lang=uk&page=monitors';
        $form = ['lang' => 'en', 'page' => 'phones', 'kind' => 'phone', 'model' => 'Nokia 3310', 'condition' => 'works', 'handover' => 'post', 'name' => 'Eva', 'email' => 'eva@example.com', 'started' => BuyoutStamp::make()];
        $this->travel(10)->seconds();

        $heading = fn (array $sent): string => $this->read($this->post($address, $sent)->assertStatus(422)->getContent())->query('//h1')->item(0)->textContent;
        $this->assertSame(trans('buyout.pages.phones.h1', [], 'en'), $heading([...$form, 'model' => '']));
        // A form of the start page names no page, and that is an answer too.
        $this->assertSame(trans('buyout.hero.title', [], 'en'), $heading([...array_diff_key($form, ['page' => 0]), 'model' => '']));
        $this->assertSame(trans('buyout.hero.title', [], 'cs'), $heading(['model' => 'Nokia 3310']));

        $this->post($address, $form)->assertStatus(303);
        $this->assertSame(['en', 'phone'], [BuyoutRequest::query()->sole()->lang, BuyoutRequest::query()->sole()->kind]);
    }

    /** Whoever opens the address a refused form left in the browser gets the page, at the page's own address. */
    public function test_the_address_of_the_form_is_no_second_address_of_a_page(): void
    {
        foreach (['/?lang=uk&page=monitors' => '/uk/vykup-monitoriv', '/?lang=cs&page=phones' => '/vykup-mobilu', '/?lang=en' => '/en', '/?lang=cs' => '/', '/?page=tablets' => '/vykup-tabletu',
            '/?lang=xx&page=nothing' => '/', '/?a=1&lang=uk&b=%20x' => '/uk?a=1&b=%20x', '/index.php?lang=uk&page=monitors' => '/uk/vykup-monitoriv'] as $asked => $plain) {
            foreach (['GET', 'HEAD'] as $method) {
                $answer = $this->visit(self::HOST.$asked, $method);
                $this->assertSame([301, self::HOST.$plain], [$answer->getStatusCode(), $answer->headers->get('Location')], $method.' '.$asked);
            }
            $this->assertSame(200, $this->visit(self::HOST.$plain)->getStatusCode(), $plain);
        }
        // A form sent there is taken as it is: led on, it would arrive empty.
        $this->assertSame(422, $this->visit(self::HOST.'/?lang=uk&page=monitors', 'POST')->getStatusCode());
        foreach ([null, ...BuyoutKindPages::keys()] as $key) {
            // Only the form names it, and no link does.
            $this->assertSame(0, $this->page(self::HOST.BuyoutKindPages::path('uk', $key))->query('//@href[contains(., "lang=")]')->length);
        }
        $this->assertStringNotContainsString('?lang=', $this->get(self::HOST.'/sitemap.xml')->getContent());

        // The form's address is made anew: nothing of the address asked for goes on into it.
        Cache::flush();
        $page = $this->read((string) $this->visit(self::HOST.'/?lang=uk&page=monitors&key=0123456789abcdef', 'POST')->getContent());
        $this->assertSame('/?lang=uk&page=monitors#formular', $page->query('//form/@action')->item(0)->nodeValue);
        $this->assertStringNotContainsString('0123456789abcdef', $page->document->saveHTML());
    }

    public function test_the_page_a_form_came_from_is_not_kept_with_the_request(): void
    {
        $form = ['lang' => 'cs', 'page' => 'phones', 'kind' => 'phone', 'model' => 'Nokia 3310', 'condition' => 'works', 'handover' => 'post', 'name' => 'Eva', 'email' => 'eva@example.com', 'started' => BuyoutStamp::make()];
        $this->travel(10)->seconds();
        $this->post(self::HOST.'/', $form)->assertStatus(303);

        $this->assertStringNotContainsString('phones', (string) json_encode(BuyoutRequest::query()->sole()->getAttributes()));
    }

    /** The address stays while a kind is off, so that the page comes back with it; until then nothing leads to it. */
    public function test_a_page_of_a_kind_that_is_off_says_so_and_nothing_leads_to_it(): void
    {
        $before = $this->text('/vykup-notebooku', '//section[@id="co"]');
        BuyoutSite::save(['kinds_off' => ['monitor']]);
        foreach (BuyoutSite::LANGUAGES as $lang) {
            $address = BuyoutKindPages::path($lang, 'monitors');
            $page = $this->page(self::HOST.$address);
            $this->assertSame('noindex, follow', $page->query('//meta[@name="robots"]/@content')->item(0)->nodeValue);
            $this->assertSame(0, $page->query('//link[@rel="canonical"] | //link[@rel="alternate"] | //meta[@property="og:url"] | //script[@type="application/ld+json"]')->length);
            $this->assertStringContainsString(trans('buyout.kind_page.off.text', [], $lang), $page->document->textContent);
            $this->assertStringNotContainsString(trans('buyout.pages.monitors.title', [], $lang), $page->document->saveHTML());
            $this->assertStringNotContainsString(trans('buyout.pages.monitors.lead', [], $lang), $page->document->textContent);
            $this->assertSame([], $this->chosen($page));
            $this->assertGreaterThan(4, $page->query('//section[@id="dalsi"]//a')->length);

            foreach ([null, ...array_diff(BuyoutKindPages::keys(), ['monitors'])] as $other) {
                $this->assertSame(0, $this->page(self::HOST.BuyoutKindPages::path($lang, $other))->query('//a[@href="'.$address.'"]')->length, (string) $other);
            }
        }
        $this->assertStringNotContainsString('monitor', $this->get(self::HOST.'/sitemap.xml')->getContent());
        $this->assertSame($before, $this->text('/vykup-notebooku', '//section[@id="co"]'));
    }

    public function test_the_pages_are_linked_from_the_start_page_and_from_each_other(): void
    {
        foreach (BuyoutSite::LANGUAGES as $lang) {
            foreach ([null, ...BuyoutKindPages::keys()] as $from) {
                $page = $this->page(self::HOST.BuyoutKindPages::path($lang, $from));
                foreach (BuyoutKindPages::keys() as $to) {
                    $link = $page->query('//footer//a[@href="'.BuyoutKindPages::path($lang, $to).'"]');
                    $this->assertSame(1, $link->length);
                    $this->assertSame(trans("buyout.pages.{$to}.h1", [], $lang), $link->item(0)->textContent);
                }
                // A link with data-kind is a tile to the script: it would choose a kind on its way out.
                foreach ($page->query('//a[@data-kind]/@href') as $tile) {
                    $this->assertSame('#formular', $tile->nodeValue);
                }
            }
            $this->assertSame(count(BuyoutKindPages::keys()), $this->page(self::HOST.BuyoutKindPages::path($lang, null))->query('//ul[@class="shelf"]//a[@class="more-of"]')->length);
            $near = fn (string $from, string $to): int => $this->page(self::HOST.BuyoutKindPages::path($lang, $from))->query('//p[@class="near"]/a[@href="'.BuyoutKindPages::path($lang, $to).'"]')->length;
            foreach ([['components', 'computers'], ['computers', 'components'], ['computers', 'monitors'], ['monitors', 'computers']] as [$from, $to]) {
                $this->assertSame(1, $near($from, $to), $lang.': '.$from);
            }
        }
        // The page of one request has the same foot.
        $offer = BuyoutRequest::query()->create(['kind' => 'phone', 'model' => 'Nokia 3310', 'condition' => 'works', 'handover' => 'post', 'name' => 'Eva', 'email' => 'eva@example.com']);
        $this->get(self::HOST.'/en/nabidka/'.$offer->link_key)->assertOk()->assertSee('href="/en/sell-phone"', false);
        $this->get(self::HOST.'/nothing')->assertNotFound()->assertDontSee('/vykup-notebooku', false);
    }

    public function test_the_languages_lead_to_the_same_page_and_the_name_to_the_start(): void
    {
        $page = $this->page(self::HOST.'/uk/vykup-monitoriv');
        $this->assertSame(['/vykup-monitoru', '/uk/vykup-monitoriv', '/en/sell-monitor'], array_map(fn ($node): string => $node->nodeValue, iterator_to_array($page->query('//nav[@class="langs"]/a/@href'), false)));
        $this->assertSame('/uk', $page->query('//a[@class="brand"]/@href')->item(0)->nodeValue);
        $this->assertSame('/uk/vykup-monitoriv#formular', $page->query('//a[@class="again"]/@href')->item(0)->nodeValue);
        // The whole privacy text stands on the start page alone.
        $this->assertSame('/uk#udaje', $page->query('//form//a[contains(@href, "#udaje")]/@href')->item(0)->nodeValue);
        $this->assertSame('#udaje', $this->page(self::HOST.'/uk')->query('//form//a[contains(@href, "#udaje")]/@href')->item(0)->nodeValue);
    }

    public function test_no_step_on_a_page_stands_as_a_bare_title(): void
    {
        // The first step is the visitor's own and no setting speaks of it; with no terms set others are silent too.
        // Such a step says its own sentence, the one the start page has under the same title.
        foreach (BuyoutSite::LANGUAGES as $lang) {
            $page = $this->page(self::HOST.BuyoutKindPages::path($lang, 'computers'));
            $steps = $page->query('//ol[contains(@class, "after-steps")]/li');
            $this->assertSame(4, $steps->length);
            foreach ($steps as $step) {
                $this->assertGreaterThan(0, $page->query('./ul[contains(@class, "facts")]/li[normalize-space()]', $step)->length, $lang.': '.$step->textContent);
            }
            $this->assertSame(trans('buyout.how.steps.describe.text', [], $lang),
                trim($page->query('//ol[contains(@class, "after-steps")]/li[1]/ul/li')->item(0)->textContent));
        }
    }

    /** On the start page the form stands under the steps, on the page of a kind above them: a direction is true on one of them. */
    public function test_no_step_says_where_on_the_page_the_form_stands(): void
    {
        foreach (['cs' => '/\b(dole|níže|nahoře|výše)\b/u', 'uk' => '/\b(внизу|нижче|вгорі|вище)\b/u', 'en' => '/\b(below|above|further (down|up))\b/u'] as $lang => $direction) {
            $this->assertSame([], preg_grep($direction, Arr::flatten(trans('buyout.how.steps', [], $lang))), $lang);
        }
    }

    public function test_the_crumbs_search_engines_read_are_those_a_visitor_sees(): void
    {
        foreach (BuyoutSite::LANGUAGES as $lang) {
            $page = $this->page(self::HOST.BuyoutKindPages::path($lang, 'computers'));
            $seen = array_map(fn ($link): array => [$link->textContent, self::HOST.$link->getAttribute('href')], iterator_to_array($page->query('//nav[contains(@class, "crumbs")]//a'), false));
            $graph = json_decode($page->query('//script[@type="application/ld+json"]')->item(0)->textContent, true)['@graph'];
            $this->assertSame(['Organization', 'BreadcrumbList'], array_column($graph, '@type'));
            $this->assertSame($seen, array_map(fn (array $crumb): array => [$crumb['name'], $crumb['item']], $graph[1]['itemListElement']));
            $this->assertSame([1, 2], array_column($graph[1]['itemListElement'], 'position'));
        }
    }

    public function test_the_sitemap_is_the_list_of_the_pages_that_are_on(): void
    {
        $listed = function (): array {
            $map = simplexml_load_string((string) $this->get(self::HOST.'/sitemap.xml')->assertOk()->getContent());
            $this->assertNotFalse($map);
            $addresses = [];
            foreach ($map->url as $url) {
                $this->assertCount(4, $url->children('xhtml', true)->link);
                $addresses[] = (string) $url->loc;
            }

            return $addresses;
        };
        $expected = fn (array $keys): array => array_merge(...array_map(fn (?string $key): array => array_map(fn (string $lang): string => self::HOST.BuyoutKindPages::path($lang, $key), BuyoutSite::LANGUAGES), [null, ...$keys]));

        $this->assertSame($expected(BuyoutKindPages::keys()), $listed());
        BuyoutSite::save(['kinds_off' => ['tablet', 'other']]);
        $this->assertSame($expected(array_values(array_diff(BuyoutKindPages::keys(), ['tablets']))), $listed());
        // Nobody to sell to yet: the start pages alone, for a sitemap needs at least one address.
        BuyoutSite::save(['email' => null]);
        $this->assertSame($expected([]), $listed());
    }

    /** Behind a proxy a visit may look like http on some port of this machine: the site never says so of itself. */
    public function test_the_site_names_itself_by_https_whatever_the_visit_came_by(): void
    {
        $form = ['lang' => 'cs', 'kind' => 'phone', 'model' => 'Nokia 3310', 'condition' => 'works', 'handover' => 'post', 'name' => 'Eva', 'email' => 'eva@example.com', 'started' => BuyoutStamp::make()];
        $this->travel(10)->seconds();
        $this->app['env'] = 'production';
        $visit = 'http://buyout.test:8080';

        $page = $this->get($visit.'/vykup-notebooku')->assertOk()->getContent();
        foreach (['rel="canonical" href="', 'hreflang="uk" href="', 'property="og:url" content="', 'property="og:image" content="', '"url":"'] as $said) {
            $this->assertStringContainsString($said.'https://buyout.test/', $page);
        }
        $map = $this->get($visit.'/sitemap.xml')->getContent();
        $this->assertStringContainsString('<loc>https://buyout.test/vykup-notebooku</loc>', $map);
        $this->assertStringNotContainsString('http://buyout', $map);
        $this->assertStringContainsString('Sitemap: https://buyout.test/sitemap.xml', $this->get($visit.'/robots.txt')->getContent());
        $this->assertStringStartsWith('https://buyout.test/nabidka/', $this->postJson($visit.'/', $form)->assertStatus(201)->json('link'));
        $this->assertStringStartsWith('https://buyout.test/hotovo/', $this->post($visit.'/', $form)->assertStatus(303)->headers->get('Location'));
        $this->assertSame('https://buyout.test/uk', $this->visit($visit.'/uk/')->headers->get('Location'));
    }

    public function test_a_second_spelling_of_an_address_leads_to_the_plain_one(): void
    {
        foreach (['/uk/' => '/uk', '/vykup-notebooku/' => '/vykup-notebooku', '/en/sell-phone//' => '/en/sell-phone', '/index.php' => '/', '/index.php/' => '/', '/index.php/uk' => '/uk',
            '/index.php/vykup-notebooku/?a=1&b=%20x' => '/vykup-notebooku?a=1&b=%20x', '//uk' => '/uk', '/robots.txt/' => '/robots.txt'] as $asked => $plain) {
            foreach (['GET', 'HEAD'] as $method) {
                $answer = $this->visit(self::HOST.$asked, $method);
                $this->assertSame([301, self::HOST.$plain], [$answer->getStatusCode(), $answer->headers->get('Location')], $method.' '.$asked);
            }
            $this->assertNotSame(301, $this->visit(self::HOST.$asked, 'POST')->getStatusCode(), $asked);
        }
        foreach (['/', '/uk', '/vykup-notebooku', '/?a=1/'] as $plain) {
            $this->assertSame(200, $this->visit(self::HOST.$plain)->getStatusCode(), $plain);
        }
        // What leads nowhere is not there at once, and an address with a key is never said again in a header.
        $offer = BuyoutRequest::query()->create(['kind' => 'phone', 'model' => 'Nokia 3310', 'condition' => 'works', 'handover' => 'post', 'name' => 'Eva', 'email' => 'eva@example.com']);
        foreach (['/nothing/', '/index.php/admin', '/index.phpx', '//example.com/', '/nabidka/'.$offer->link_key.'/', '/index.php/nabidka/'.$offer->link_key, '/en/nabidka/'.$offer->link_key.'/', '/hotovo/'.$offer->link_key.'/'] as $asked) {
            $answer = $this->visit(self::HOST.$asked);
            $this->assertContains($answer->getStatusCode(), [200, 404], $asked);
            $this->assertNull($answer->headers->get('Location'), $asked);
        }
    }

    /** The test client cuts a slash off the end of an address, so these are handed to the application as they are. */
    private function visit(string $address, string $method = 'GET'): Response
    {
        return $this->app->make(Kernel::class)->handle(Request::create($address, $method));
    }

    private function page(string $address): DOMXPath
    {
        return $this->read((string) $this->get($address)->assertOk()->getContent());
    }

    private function read(string $html): DOMXPath
    {
        $page = new DOMDocument;
        $page->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);

        return new DOMXPath($page);
    }

    private function text(string $address, string $path): string
    {
        return $this->page(self::HOST.$address)->query($path)->item(0)->textContent;
    }

    /** @return list<string> */
    private function chosen(DOMXPath $page): array
    {
        return array_map(fn ($node): string => $node->nodeValue, iterator_to_array($page->query('//input[@name="kind"][@checked]/@value'), false));
    }
}
