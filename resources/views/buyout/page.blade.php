{{--
    The buyout page (decision of 2026-12-23), one view for three languages, the thank-you, a refused form and the admin's
    preview. What it is given is listed in App\Services\Buyout\BuyoutPage::show(); every text is in lang/*/buyout.php.
    Its Content-Security-Policy takes no inline script or style: both live in resources/buyout. The line that runs through
    the page is laid by the places marked data-scene, .stages, .shelf and .label .cell (resources/buyout/line.js).
--}}
@php($bad = fn (string $field): string => empty($errors[$field]) ? '' : 'bad')
@php($wrong = fn (string $field): string => empty($errors[$field]) ? 'false' : 'true')
@php($closed = ! $site['open'] && ! $preview)
<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $t['meta']['title'] }}{{ $site['name'] === $t['brand'] ? '' : ' – '.$site['name'] }}</title>
    <meta name="description" content="{{ $t['meta']['description'] }}">
    <meta name="theme-color" content="#0e1330">
    <meta name="color-scheme" content="dark">
    <link rel="icon" href="{{ $head['icon'] }}" type="image/svg+xml">
    @unless ($head['index'])
    <meta name="robots" content="noindex, nofollow">
    @endunless
    @if ($head['canonical'] !== null)
    <link rel="canonical" href="{{ $head['canonical'] }}">
    @foreach ($head['alternates'] as $language => $address)
    <link rel="alternate" hreflang="{{ $language }}" href="{{ $address }}">
    @endforeach
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="{{ $site['name'] }}">
    <meta property="og:title" content="{{ $t['meta']['title'] }}">
    <meta property="og:description" content="{{ $t['meta']['description'] }}">
    <meta property="og:url" content="{{ $head['canonical'] }}">
    <meta property="og:locale" content="{{ ['cs' => 'cs_CZ', 'uk' => 'uk_UA', 'en' => 'en_GB'][$lang] }}">
    <meta property="og:image" content="{{ $head['picture'] }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta name="twitter:card" content="summary_large_image">
    @endif
    @if ($head['organization'] !== null)
    <script type="application/ld+json">{!! json_encode($head['organization'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    @endif
    @vite('resources/buyout/app.js')
</head>
<body>
<a class="skip" href="#formular">{{ $t['nav']['skip'] }}</a>

{{-- The line: its canvas is put here, above the coloured fields and under the words. --}}
<div class="paper" id="paper" aria-hidden="true"></div>

@if ($preview)
<p class="preview" data-preview role="note">{{ __('Предпросмотр страницы выкупа: форма видна, но ничего не отправляет.') }} @unless ($site['open']) {{ __('Сейчас на самом сайте вместо формы стоит строка о том, что она закрыта.') }} @endunless</p>
@endif

<header class="top wrap">
    <a class="brand" href="{{ $languages[$lang] }}">{{ $site['name'] }}</a>
    <nav class="langs" aria-label="{{ $t['nav']['languages'] }}">
        @foreach (['cs' => 'CZ', 'uk' => 'UA', 'en' => 'EN'] as $language => $short)
        <a href="{{ $languages[$language] }}" hreflang="{{ $language }}" lang="{{ $language }}" aria-label="{{ trans('buyout.language', [], $language) }}" @if ($language === $lang) aria-current="page" @endif>{{ $short }}</a>
        @endforeach
    </nav>
</header>

<main id="obsah">
    <section class="hero" id="uvod">
        <div class="wrap hero-grid">
            <div class="hero-words">
                <h1>{{ $t['hero']['title'] }}</h1>
                <p class="lead">{{ $t['hero']['lead'] }}</p>
                <a class="button" href="#formular">{{ $t['hero']['button'] }}</a>
            </div>
            <div class="art art-laptop" data-scene="laptop" data-kinds="{{ implode(' ', $site['kinds_on']) }}">@include('buyout.art', ['scene' => 'laptop'])</div>
        </div>
    </section>

    <section class="kinds" id="co">
        <div class="wrap">
            <div class="kinds-head">
                <div>
                    <h2>{{ $t['what']['title'] }}</h2>
                    <p class="lead">{{ $t['what']['text'] }}</p>
                    <p class="faulty">{{ $t['what']['faulty'] }}</p>
                </div>
                <div class="art art-phone" data-scene="cracked">@include('buyout.art', ['scene' => 'cracked'])</div>
            </div>
            <ul class="shelf">
                @foreach ($t['what']['items'] as $kind => $name)
                @if (in_array($kind, $site['kinds_on'], true))
                <li><a href="#formular" data-kind="{{ $kind }}"><span class="art" data-scene="{{ $kind }}">@include('buyout.art', ['scene' => $kind])</span><span class="name">{{ $name }}</span></a></li>
                @else
                <li class="off"><span class="art" data-scene="{{ $kind }}">@include('buyout.art', ['scene' => $kind])</span><span class="name">{{ $name }}<small>{{ $t['what']['off'] }}</small></span></li>
                @endif
                @endforeach
            </ul>
        </div>
    </section>

    <section class="steps" id="jak">
        <div class="wrap">
            <h2>{{ $t['how']['title'] }}</h2>
            {{-- Under each step what the settings say of it; a term nobody set leaves no line (BuyoutTerms). --}}
            @php($facts = ['offer' => [$terms['reply'], $t['how']['steps']['offer']['before'], $terms['offer']], 'handover' => [$terms['postage']],
                'payment' => [$t['how']['steps']['payment']['differs'], $terms['return'], $terms['payout'], $terms['payout_days'], $terms['left']]])
            <ol class="stages">
                @foreach (['describe' => 'sheet', 'offer' => 'open', 'handover' => 'closed', 'payment' => 'van'] as $step => $scene)
                <li>
                    <div class="art" data-scene="{{ $scene }}">@include('buyout.art', ['scene' => $scene])</div>
                    <div class="words"><h3>{{ $t['how']['steps'][$step]['title'] }}</h3><p>{{ $t['how']['steps'][$step]['text'] }}</p>
                        @if (($said = array_filter($facts[$step] ?? [])) !== [])
                        <ul class="facts">
                            @foreach ($said as $fact)
                            <li>{{ $fact }}</li>
                            @endforeach
                        </ul>
                        @endif
                    </div>
                </li>
                @endforeach
            </ol>
            <div class="country">
                <div class="art art-map" data-scene="map">@include('buyout.art', ['scene' => 'map'])</div>
                <div class="words"><h2>{{ $t['map']['title'] }}</h2><p class="lead">{{ $t['map']['text'] }}</p></div>
            </div>
        </div>
    </section>

    @if ($site['examples'] !== [])
    {{-- Price tags on the line: real purchases, from the settings. --}}
    <section class="paid" id="ceny">
        <div class="wrap">
            <div class="paid-words">
                <h2>{{ $t['paid']['title'] }}</h2>
                <p class="lead">{{ $t['paid']['text'] }}</p>
            </div>
            <ul class="tags">
                @foreach ($site['examples'] as $example)
                <li><span>{{ $example['model'] }}</span><b>{{ number_format($example['price'], 0, ',', "\u{00A0}") }}{{ "\u{00A0}" }}{{ $t['form']['currency'] }}</b></li>
                @endforeach
            </ul>
        </div>
    </section>
    @endif

    {{-- One label of three: the form, the thank-you in its place, or a line that nothing is taken now. --}}
    <section class="kraft" id="formular" tabindex="-1">
        <div class="parcel">
            @if ($closed && $sent === null)
            <section class="label label-closed" data-state="closed" data-closed>
                <div class="cell">
                    <h2>{{ $t['form']['closed_title'] }}</h2>
                    <p class="lead">{{ $t['form']['closed'] }}</p>
                </div>
            </section>
            @else
            @if ($sent === null)
            @include('buyout.form')
            @endif
            {{-- Shown by the server after a plain form, by the script after its own. --}}
            <section class="label label-sent" data-state="sent" data-sent tabindex="-1" @if ($sent === null) hidden @endif>
                <div class="cell">
                    <h2>{{ $t['sent']['title'] }}</h2>
                    <p class="number"><span>{{ $t['sent']['number'] }}</span> <b class="mono" data-number>{{ $sent }}</b></p>
                    <p class="lead">{{ $t['sent']['text'] }}</p>
                    <p><a class="again" href="{{ $languages[$lang] }}#formular">{{ $t['sent']['again'] }}</a></p>
                    <div class="sign" aria-hidden="true"></div>
                    <svg class="postmark" viewBox="0 0 320 200" aria-hidden="true">
                        <defs><path id="ring" d="M100 100m-66 0a66 66 0 1 1 132 0a66 66 0 1 1 -132 0"/></defs>
                        <g fill="none" stroke="#d92d21" stroke-width="4"><circle cx="100" cy="100" r="92"/><circle cx="100" cy="100" r="58" stroke-width="2.5"/><path stroke-width="3.5" d="M194 62c20-12 34 12 54 0s34 12 54 0M197 87c20-12 34 12 54 0s34 12 54 0M197 112c20-12 34 12 54 0s34 12 54 0M194 137c20-12 34 12 54 0s34 12 54 0"/></g>
                        <text class="ring-text"><textPath href="#ring" textLength="411">{{ $t['sent']['ring'] }} </textPath></text>
                        <text class="stamp-text" x="100" y="107" text-anchor="middle">{{ $t['sent']['stamp'] }}</text>
                    </svg>
                </div>
            </section>
            @endif
        </div>
    </section>

    <section class="prepare" id="pred-odeslanim">
        <div class="wrap prepare-grid">
            <div class="art art-sim" data-scene="sim">@include('buyout.art', ['scene' => 'sim'])</div>
            <div class="prepare-words">
                <h2>{{ $t['prepare']['title'] }}</h2>
                <p class="lead">{{ $t['prepare']['text'] }}</p>
                {{-- The script leaves the lines of the chosen kind; until then, and without it, each line says whom it is for. --}}
                <ul class="todo" data-follows>
                    @foreach ($prepare as $item => $kinds)
                    <li data-for="{{ implode(' ', $kinds) }}">
                        <h3>{{ $t['prepare']['items'][$item]['title'] }}</h3>
                        <p>{{ $t['prepare']['items'][$item]['text'] }}</p>
                        @if (count($kinds) < count(\App\Models\BuyoutRequest::KINDS))
                        <p class="only">{{ implode(', ', array_intersect_key($t['form']['kinds'], array_flip(array_diff($kinds, ['other'])))) }}</p>
                        @endif
                    </li>
                    @endforeach
                </ul>
            </div>
        </div>
    </section>

    <section class="ask" id="otazky">
        <div class="wrap ask-grid">
            <div class="ask-head">
                <h2>{{ $t['ask']['title'] }}</h2>
                <div class="art art-ask" data-scene="ask">@include('buyout.art', ['scene' => 'ask'])</div>
            </div>
            <div class="answers">
                @foreach ($t['ask']['items'] as $item => $about)
                {{-- What the shop has set is added to the answer; with nothing to say of the payment, it is not asked. --}}
                @php($more = match ($item) { 'payment' => [$terms['payout'], $terms['payout'] === null ? null : $terms['payout_days']], 'disagree' => [$terms['return']], default => [] })
                @continue ($item === 'payment' && $terms['payout'] === null)
                <details>
                    <summary>{{ $about['q'] }}</summary>
                    <p>{{ implode(' ', array_filter([$about['a'] ?? null, ...$more])) }}</p>
                </details>
                @endforeach
            </div>
        </div>
    </section>

    <section class="privacy" id="udaje">
        <div class="wrap privacy-grid">
            <h2>{{ $t['privacy']['title'] }}</h2>
            <div>
                @if ($site['legal'] !== null)
                <p>{{ $t['privacy']['who'] }} {{ implode(', ', array_filter([$site['legal'], $site['ico'] === null ? null : 'IČO '.$site['ico'], $site['address']])) }}.</p>
                @else
                <p>{{ $t['privacy']['who_unknown'] }}</p>
                @endif
                <p>{{ $t['privacy']['what'] }}</p>
                <p>{{ $t['privacy']['photos'] }}</p>
                <p>{{ $t['privacy']['kept'] }}</p>
                <p>{{ $t['privacy']['services'] }}</p>
                @if ($site['whatsapp'] !== null || $site['telegram'] !== null)
                <p>{{ $t['talk']['services'] }}</p>
                @endif
                <p>{{ $t['privacy']['machines'] }}</p>
                <p>{{ $t['privacy']['cookies'] }}</p>
                @if ($site['email'] !== null || $site['phone'] !== null)
                <p>{{ $t['privacy']['rights'] }} @include('buyout.contact')</p>
                @endif
                <p>{{ $t['privacy']['complaint'] }}</p>
            </div>
        </div>
    </section>
</main>

<footer class="foot">
    <div class="wrap foot-grid">
        <p class="foot-brand">{{ $site['name'] }}</p>
        @if (array_filter([$site['legal'], $site['ico'], $site['address'], $site['visits'], $site['phone'], $site['whatsapp'], $site['telegram'], $site['email']]) !== [])
        <div class="who">
            <h2>{{ $t['foot']['buyer'] }}</h2>
            @if ($site['legal'] !== null)
            <p class="who-name">{{ $site['legal'] }}</p>
            @endif
            <dl>
                @foreach (['ico' => 'mono', 'address' => '', 'visits' => ''] as $fact => $face)
                @if ($site[$fact] !== null)
                <div><dt>{{ $t['foot'][$fact] }}</dt><dd class="{{ $face }}">{{ $site[$fact] }}</dd></div>
                @endif
                @endforeach
                @if ($site['phone'] !== null)
                <div><dt>{{ $t['foot']['phone'] }}</dt><dd><a href="tel:{{ preg_replace('/[^\d+]/', '', $site['phone']) }}">{{ $site['phone'] }}</a></dd></div>
                @endif
                @if ($site['whatsapp'] !== null)
                <div><dt>WhatsApp</dt><dd><a href="https://wa.me/{{ preg_replace('/\D/', '', $site['whatsapp']) }}" rel="noopener nofollow">{{ $site['whatsapp'] }}</a></dd></div>
                @endif
                @if ($site['telegram'] !== null)
                <div><dt>Telegram</dt><dd><a href="https://t.me/{{ $site['telegram'] }}" rel="noopener nofollow">{{ '@'.$site['telegram'] }}</a></dd></div>
                @endif
                @if ($site['email'] !== null)
                <div><dt>{{ $t['foot']['email'] }}</dt><dd><a href="{{ \App\Services\Support\MailLink::to($site['email']) }}">{{ $site['email'] }}</a></dd></div>
                @endif
            </dl>
        </div>
        @endif
    </div>
</footer>

@if (! $closed && $sent === null)
{{-- On a phone the way to the form stays under the thumb; resources/buyout/bar.js shows it past the first screen. --}}
<div class="bar" id="bar"><a class="button" href="#formular">{{ $t['hero']['button'] }}</a></div>
@endif
</body>
</html>
