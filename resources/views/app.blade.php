<!DOCTYPE html>
@php($head ??= ['lang' => \App\Services\Products\CatalogLocales::visitorLocale(request()), 'title' => \App\Services\Catalog\StorefrontHead::SHOP, 'robots' => 'noindex'])
<html lang="{{ $head['lang'] }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0b0c12">
    {{-- The shop's mark (decision of 2026-12-02): one drawing, public/favicon.svg; the other two files are made from it. --}}
    <link rel="icon" href="/favicon.ico" sizes="32x32">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    {{-- The page's head for a reader that does not run the page: a search engine, a link preview (decision of 2026-12-05, StorefrontHead). --}}
    <title inertia>{{ $head['title'] }}</title>
    @if (filled($head['description'] ?? null))
    <meta name="description" content="{{ $head['description'] }}">
    @endif
    @if (filled($head['canonical'] ?? null))
    <link rel="canonical" href="{{ $head['canonical'] }}">
    @endif
    @if (filled($head['robots'] ?? null))
    <meta name="robots" content="{{ $head['robots'] }}">
    @endif
    @isset($head['heading'])
    <meta property="og:site_name" content="{{ \App\Services\Catalog\StorefrontHead::SHOP }}">
    <meta property="og:type" content="{{ $head['type'] }}">
    <meta property="og:title" content="{{ $head['heading'] }}">
    @if (filled($head['description'] ?? null))
    <meta property="og:description" content="{{ $head['description'] }}">
    @endif
    @if (filled($head['canonical'] ?? null))
    <meta property="og:url" content="{{ $head['canonical'] }}">
    @endif
    @if (filled($head['og_locale'] ?? null))
    <meta property="og:locale" content="{{ $head['og_locale'] }}">
    @endif
    <meta property="og:image" content="{{ $head['image'] }}">
    <meta name="twitter:card" content="{{ $head['card'] }}">
    @if (($head['price'] ?? null) !== null)
    <meta property="product:price:amount" content="{{ $head['price'] + 0 }}">
    <meta property="product:price:currency" content="{{ $head['currency'] }}">
    @endif
    @endisset
    {{-- The page's facts for a search engine (decision of 2026-12-11, schema.org): what the page is, never more than it shows. --}}
    @foreach (($head['schema'] ?? []) as $schema)
    <script type="application/ld+json">{!! json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    @endforeach
    @vite('resources/js/app.js')
    @inertiaHead
</head>
<body>
    @inertia
</body>
</html>
