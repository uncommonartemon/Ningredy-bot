{{--
    The buyout page (decision of 2026-12-23), one view for three languages, the thank-you, a refused form and the admin's
    preview. What it is given is listed in App\Services\Buyout\BuyoutPage::show(); every text is in lang/*/buyout.php.
    Its Content-Security-Policy takes no inline script or style: both live in resources/buyout. The line that runs through
    the page is laid by the places marked data-scene, .stages, .shelf and .label .cell (resources/buyout/line.js).
--}}
@include('buyout.head')
<body>
<a class="skip" href="#formular">{{ $t['nav']['skip'] }}</a>

{{-- The line: its canvas is put here, above the coloured fields and under the words. --}}
<div class="paper" id="paper" aria-hidden="true"></div>

@include('buyout.preview')

@include('buyout.top')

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
                <li><a href="#formular" data-kind="{{ $kind }}"><span class="art" data-scene="{{ $kind }}">@include('buyout.art', ['scene' => $kind])</span><span class="name">{{ $name }}</span></a>
                    {{-- The tile chooses the kind in the form; the page about it is a link of its own, without data-kind. --}}
                    @foreach (array_filter($kindPages, fn (array $link): bool => $link['kind'] === $kind) as $link)
                    <a class="more-of" href="{{ $link['href'] }}">{{ $link['more'] }}</a>
                    @endforeach
                </li>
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
            <ol class="stages">
                @foreach (['describe' => 'sheet', 'offer' => 'open', 'handover' => 'closed', 'payment' => 'van'] as $step => $scene)
                <li>
                    <div class="art" data-scene="{{ $scene }}">@include('buyout.art', ['scene' => $scene])</div>
                    <div class="words"><h3>{{ $t['how']['steps'][$step]['title'] }}</h3><p>{{ $t['how']['steps'][$step]['text'] }}</p>
                        @if ($stepSays[$step] !== [])
                        <ul class="facts">
                            @foreach ($stepSays[$step] as $fact)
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

    @include('buyout.label')

    <section class="prepare" id="pred-odeslanim">
        <div class="wrap prepare-grid">
            <div class="art art-sim" data-scene="sim">@include('buyout.art', ['scene' => 'sim'])</div>
            <div class="prepare-words">
                <h2>{{ $t['prepare']['title'] }}</h2>
                <p class="lead">{{ $t['prepare']['text'] }}</p>
                @include('buyout.prepare')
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
                {{-- One full stop, also after «s.r.o.» --}}
                <p>{{ $t['privacy']['who'] }} {{ rtrim(implode(', ', array_filter([$site['legal'], $site['ico'] === null ? null : "IČO\u{00A0}".$site['ico'], $site['address']])), '.') }}.</p>
                @else
                <p>{{ $t['privacy']['who_unknown'] }}</p>
                @endif
                <p>{{ $t['privacy']['what'] }}</p>
                <p>{{ $t['privacy']['photos'] }}</p>
                <p>{{ $t['privacy']['kept'] }}</p>
                <p>{{ $t['privacy']['link'] }}</p>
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

@include('buyout.foot')

@if (! $closed && $sent === null)
{{-- On a phone the way to the form stays under the thumb; resources/buyout/bar.js shows it past the first screen. --}}
<div class="bar" id="bar"><a class="button" href="#formular">{{ $t['hero']['button'] }}</a></div>
@endif
</body>
</html>
