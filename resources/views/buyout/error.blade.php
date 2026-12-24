{{-- An error of the buyout page's host: an address that leads nowhere, too many requests, a failure (BuyoutPage::error()). --}}
<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $t['error'][$error]['title'] }}</title>
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#0e1330">
    <meta name="color-scheme" content="dark">
    <link rel="icon" href="{{ $icon }}" type="image/svg+xml">
    @vite('resources/buyout/app.js')
</head>
<body class="lost" data-page="error">
    <header class="top wrap"><a class="brand" href="{{ $home }}">{{ $site['name'] }}</a></header>
    <main class="wrap">
        <h1>{{ $t['error'][$error]['title'] }}</h1>
        <p class="lead">{{ $t['error'][$error]['text'] }}</p>
        <a class="button" href="{{ $home }}">{{ $t['error']['back'] }}</a>
    </main>
    <img class="lost-art" src="/vykup/art/lost.svg" alt="">
</body>
</html>
