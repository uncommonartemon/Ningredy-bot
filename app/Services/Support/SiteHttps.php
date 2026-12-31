<?php

namespace App\Services\Support;

use Illuminate\Http\Request;

/**
 * What the application knows of its own https (decision of 2026-12-30). Its own address is APP_URL: where that is https, the
 * session cookie is Secure (config/session.php), the addresses written for the world are https whatever the visit was, and a
 * visit over plain http is led on (App\Http\Middleware\HttpsOnly). Where it is http - a developer's machine, the tests -
 * nothing changes.
 */
final class SiteHttps
{
    /** Whether an address is an https one; config/session.php asks it before there is a configuration to read. */
    public static function names(?string $address): bool
    {
        return strtolower((string) parse_url(trim((string) $address), PHP_URL_SCHEME)) === 'https';
    }

    /** Whether the application's own address is https. */
    public static function isOwn(): bool
    {
        return self::names((string) config('app.url'));
    }

    /** Whether plain http is refused: the switch of config/https.php, and where nobody set it, the application's own address. */
    public static function isOnly(): bool
    {
        $switch = config('https.only');

        return $switch === null || $switch === '' ? self::isOwn() : filter_var($switch, FILTER_VALIDATE_BOOL);
    }

    /**
     * Whether the trusted proxy says the visitor came over plain http. A request without its word is not secure either - a
     * check made on this very machine - so the framework is asked what it would say had the connection itself been https:
     * only the proxy's word can still make that insecure.
     */
    public static function isMarkedPlain(Request $request): bool
    {
        $secured = clone $request;
        $secured->server->set('HTTPS', 'on');

        return ! $secured->isSecure();
    }

    /**
     * An address the application writes for the world - the head of a page, the sitemap, a link to send - on the host of the
     * visit. Links within a page stay as url() and route() write them: the admin opened on the machine itself has no https.
     */
    public static function address(string $path): string
    {
        return url($path, [], self::isOwn() ? true : null);
    }
}
