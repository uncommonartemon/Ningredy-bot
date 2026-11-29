<?php

namespace App\Services\Ai;

use App\Services\Products\SafeProductHttp;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Turns the links grounding returns into the addresses of the pages. Gemini's
 * grounding chunks carry a redirect link, not the page (Gemini API reference,
 * GroundingChunk.web.uri: "URI reference of the chunk"); the server follows
 * each hop itself through SafeProductHttp, which refuses private addresses and
 * pins DNS, so no host is trusted by name. A link is kept only when its address
 * is known: a hop sent us to it, or it answered itself. What does not resolve
 * is dropped with the reason.
 */
class GroundingLinkResolver
{
    private const int MAX_REDIRECTS = 5;

    /** Enough to see a page answer; the page itself is read later, by the tool that needs it. */
    private const int MAX_BYTES = 262_144;

    private const array HEADERS = [
        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/138.0.0.0 Safari/537.36',
        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language' => 'en-US,en;q=0.9',
    ];

    public function __construct(private readonly SafeProductHttp $http) {}

    /**
     * @param  array<array-key, string>  $links
     * @return array<array-key, array{url: ?string, reachable: bool, status: ?int, reason: ?string}>
     */
    public function resolve(array $links, int $timeout = 6): array
    {
        $resolved = [];
        $pending = $links;
        $redirected = [];

        for ($hop = 0; $hop <= self::MAX_REDIRECTS && $pending !== []; $hop++) {
            $answers = $this->http->getMany(
                array_map(fn (string $url): array => ['url' => $url, 'headers' => self::HEADERS], $pending),
                self::MAX_BYTES,
                $timeout,
            );
            $next = [];
            foreach ($pending as $key => $url) {
                $answer = $answers[$key] ?? null;
                if ($answer instanceof Response && $answer->redirect()) {
                    $location = trim((string) $answer->header('Location'));
                    $target = $location === '' ? null : $this->absolute($location, $url);
                    if ($target === null) {
                        $resolved[$key] = $this->dropped('the link redirected without a usable address');
                    } else {
                        $next[$key] = $target;
                        $redirected[$key] = true;
                    }

                    continue;
                }
                if ($answer instanceof Response) {
                    $resolved[$key] = ['url' => $url, 'reachable' => true, 'status' => $answer->status(), 'reason' => null];

                    continue;
                }
                $resolved[$key] = $this->failedHop($url, $answer, $redirected[$key] ?? false);
            }
            $pending = $next;
        }

        foreach ($pending as $key => $url) {
            $resolved[$key] = $this->dropped('more than '.self::MAX_REDIRECTS.' redirects');
        }

        return $resolved;
    }

    /** @return array{url: ?string, reachable: bool, status: ?int, reason: ?string} */
    private function failedHop(string $url, mixed $error, bool $reachedByRedirect): array
    {
        if ($error instanceof Throwable && str_contains($error->getMessage(), 'exceeds_max_bytes')) {
            // The page answered with more than this check reads: it is there.
            return ['url' => $url, 'reachable' => true, 'status' => null, 'reason' => null];
        }
        $status = $error instanceof RequestException ? $error->response->status() : null;
        if ($status !== null && ! in_array($status, [404, 410], true) && $reachedByRedirect) {
            // A redirect named this address and the site refused this server (403, 429, 5xx):
            // the page exists, only not for a plain request. The browser may still open it.
            return ['url' => $url, 'reachable' => false, 'status' => $status, 'reason' => 'the site answered HTTP '.$status.' to the server'];
        }

        return $this->dropped(match (true) {
            $status !== null => 'HTTP '.$status,
            $error instanceof Throwable => mb_substr($error->getMessage(), 0, 200),
            default => 'no answer',
        });
    }

    /** @return array{url: null, reachable: false, status: null, reason: string} */
    private function dropped(string $reason): array
    {
        return ['url' => null, 'reachable' => false, 'status' => null, 'reason' => $reason];
    }

    private function absolute(string $location, string $base): ?string
    {
        try {
            $url = (string) UriResolver::resolve(new Uri($base), new Uri($location));
        } catch (Throwable) {
            return null;
        }

        return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true) ? $url : null;
    }
}
