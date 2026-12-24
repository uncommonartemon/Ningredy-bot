{{--
    The head of the start page and of the pages per kind: what a search engine and a link preview are told. Which of it is said
    is decided in BuyoutPage::show(); a page kept from search engines names no canonical address and no twins.
--}}
<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $head['title'] }}{{ $site['name'] === $t['brand'] ? '' : ' – '.$site['name'] }}</title>
    <meta name="description" content="{{ $head['description'] }}">
    <meta name="theme-color" content="#0e1330">
    <meta name="color-scheme" content="dark">
    @include('buyout.icons', ['icons' => $head['icons']])
    @if ($head['robots'] !== null)
    <meta name="robots" content="{{ $head['robots'] }}">
    @endif
    @if ($head['canonical'] !== null)
    <link rel="canonical" href="{{ $head['canonical'] }}">
    @foreach ($head['alternates'] as $language => $address)
    <link rel="alternate" hreflang="{{ $language }}" href="{{ $address }}">
    @endforeach
    <meta property="og:url" content="{{ $head['canonical'] }}">
    @endif
    @if ($head['picture'] !== null)
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="{{ $site['name'] }}">
    <meta property="og:title" content="{{ $head['title'] }}">
    <meta property="og:description" content="{{ $head['description'] }}">
    <meta property="og:locale" content="{{ ['cs' => 'cs_CZ', 'uk' => 'uk_UA', 'en' => 'en_GB'][$lang] }}">
    <meta property="og:image" content="{{ $head['picture'] }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="{{ $head['pictureSays'] }}">
    <meta name="twitter:card" content="summary_large_image">
    @endif
    @if ($head['facts'] !== null)
    <script type="application/ld+json">{!! json_encode($head['facts'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    @endif
    @vite('resources/buyout/app.js')
</head>
