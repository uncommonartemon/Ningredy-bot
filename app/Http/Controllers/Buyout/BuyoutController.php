<?php

namespace App\Http\Controllers\Buyout;

use App\Jobs\TellOfBuyoutRequest;
use App\Models\BuyoutRequest;
use App\Services\Buyout\BuyoutForm;
use App\Services\Buyout\BuyoutKindPages;
use App\Services\Buyout\BuyoutLink;
use App\Services\Buyout\BuyoutPage;
use App\Services\Buyout\BuyoutPhotos;
use App\Services\Buyout\BuyoutSite;
use App\Services\Buyout\BuyoutStamp;
use App\Services\Buyout\UnreadablePhoto;
use App\Services\Support\MailLink;
use Illuminate\Cache\Limiters\LimiterTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function Illuminate\Support\defer;

/** The buyout page and the requests it takes (routes/buyout.php). */
class BuyoutController
{
    /** The start page, or the page of one kind (BuyoutKindPages). */
    public function page(Request $request, string $lang, ?string $page = null): Response
    {
        return BuyoutPage::show($request, $lang, page: $page);
    }

    public function store(Request $request, BuyoutForm $form, BuyoutPhotos $photos): Response
    {
        $lang = BuyoutPage::languageOf($request);
        $read = $form->read($request, $lang);
        if ($read['errors'] !== []) {
            return self::refused($request, $read['errors']);
        }
        try {
            $names = $photos->keep($read['photos']);
        } catch (UnreadablePhoto) {
            return self::refused($request, ['photos' => [BuyoutForm::says('photo_unreadable', $lang)]]);
        } catch (LimiterTimeoutException) {
            return self::busy($request, $lang);
        }
        try {
            $offered = BuyoutRequest::query()->create([...$read['values'], 'lang' => $lang, 'photos' => $names]);
        } catch (Throwable $exception) {
            $photos->delete($names);

            // A failed query is told with every value it carried: the log would keep the person's name and contact, and
            // the daily deletion does not reach it. The database's own reason is enough.
            throw $exception instanceof QueryException
                ? new RuntimeException('A buyout request was not saved: '.($exception->getPrevious()?->getMessage() ?? 'the query failed'))
                : $exception;
        }
        // After the visitor has the answer; the queue then tries the message again when Telegram does not take it.
        $id = (int) $offered->id;
        defer(fn () => TellOfBuyoutRequest::dispatch($id));

        return $request->expectsJson()
            // The link is in the answer: no copy of it is kept on the way.
            ? response()->json(['ok' => true, ...self::given($request, $offered, $lang)], 201, ['Cache-Control' => 'no-store'])
            // To the place of the form: the thank-you stands there, far below the top of the page.
            : redirect()->to(BuyoutSite::base($request).route('buyout.sent', ['key' => $offered->link_key, 'lang' => $lang], false).'#formular', 303);
    }

    /** What the seller gets for the offer: its number, the link to follow it by, and a letter with the link to send to oneself. */
    private static function given(Request $request, BuyoutRequest $offered, string $lang): array
    {
        $link = BuyoutSite::base($request).BuyoutLink::path($lang, $offered->link_key);
        $says = fn (string $key): string => (string) trans('buyout.follow.letter.'.$key, ['number' => $offered->number, 'link' => $link], $lang);

        return ['number' => $offered->number, 'link' => $link, 'letter' => MailLink::letter($says('subject'), $says('body'))];
    }

    /** The thank-you of a browser without scripts: the number, the link and nothing of the request. */
    public function sent(Request $request, string $key): Response
    {
        $offered = BuyoutLink::find($key);
        $lang = BuyoutPage::languageOf($request);

        return $offered === null ? BuyoutPage::error($request, 404) : BuyoutPage::show($request, $lang, ['sent' => self::given($request, $offered, $lang)]);
    }

    public function robots(Request $request): Response
    {
        // The secret addresses are not named here: a search engine kept from opening one could still list it, and one that
        // opens it is told not to (BuyoutPage::secret).
        return response("User-agent: *\nDisallow:\n\nSitemap: ".BuyoutSite::base($request)."/sitemap.xml\n",
            200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /** The start pages and the pages of the kinds bought now, each with its twins as the head names them (BuyoutPage::twins). */
    public function sitemap(Request $request): Response
    {
        $site = BuyoutSite::get();
        $urls = [];
        // While the site cannot take an offer its pages are kept from search engines; a sitemap with no address is not valid.
        foreach ([null, ...(BuyoutSite::isReady($site) ? BuyoutKindPages::on(BuyoutSite::forPage()['kinds_on']) : [])] as $page) {
            $twins = BuyoutPage::twins(BuyoutSite::base($request), $page);
            $links = implode('', array_map(fn (string $lang, string $address): string => '<xhtml:link rel="alternate" hreflang="'.$lang.'" href="'.e($address).'"/>', array_keys($twins), $twins));
            foreach (BuyoutSite::LANGUAGES as $lang) {
                $urls[] = '<url><loc>'.e($twins[$lang]).'</loc>'.$links.'</url>';
            }
        }

        return response('<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">'."\n".implode("\n", $urls)."\n</urlset>\n",
            200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    /** The rate limiter's answer (AppServiceProvider): too many requests from one address. */
    public static function limited(Request $request, array $headers = []): Response
    {
        $message = BuyoutForm::says('limited', BuyoutPage::languageOf($request));
        $response = $request->expectsJson() ? response()->json(['message' => $message], 429) : self::again($request, ['form' => [$message]], 429);
        $response->headers->add($headers);

        return $response;
    }

    /** Too many pictures are being opened already: nothing is kept, and what was typed stays. */
    private static function busy(Request $request, string $lang): Response
    {
        $message = (string) trans('buyout.form.failed', [], $lang);
        $response = $request->expectsJson() ? response()->json(['message' => $message], 503) : self::again($request, ['form' => [$message]], 503);
        $response->headers->set('Retry-After', '10');

        return $response;
    }

    /** More was sent than the server takes: PHP threw the whole form away, so there is nothing typed to show again. */
    public static function tooLarge(Request $request): Response
    {
        return self::refused($request, ['photos' => [BuyoutForm::says('photos_heavy', BuyoutPage::languageOf($request))]]);
    }

    /** @param  array<string, list<string>>  $errors */
    private static function refused(Request $request, array $errors): Response
    {
        return $request->expectsJson() ? response()->json(['errors' => $errors], 422) : self::again($request, $errors, 422);
    }

    /** The page the form was sent from again, with what was typed. A stamp that is still good is kept: a corrected form is sent within seconds. */
    private static function again(Request $request, array $errors, int $status): Response
    {
        $stamp = $request->input('started');
        $photos = array_filter((array) ($request->file('photos') ?? []), fn (mixed $file): bool => $file instanceof UploadedFile);

        return BuyoutPage::show($request, BuyoutPage::languageOf($request), [
            // With every field gone there is nothing typed, and the form begins anew.
            'old' => $request->request->count() === 0 ? [] : BuyoutForm::typed($request), 'errors' => $errors, 'photos_again' => $photos !== [],
            'started' => BuyoutStamp::check($stamp) === BuyoutStamp::STALE ? null : $stamp,
        ], $status, page: BuyoutKindPages::of($request));
    }
}
