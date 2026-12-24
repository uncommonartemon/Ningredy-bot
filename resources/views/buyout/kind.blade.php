{{--
    The page of one kind of goods (decision of 2026-12-24): its own words around the head, the form, the thank-you and the foot
    of the start page. The pages are listed in App\Services\Buyout\BuyoutKindPages, their words are `pages.*` of lang/*/buyout.php.
    There is no line here: it is laid by the scenes of the start page, so the pictures are still and no canvas is made.
    While the kind is not bought the page says so, promises nothing and shows the way to the others.
--}}
@include('buyout.head')
<body class="of-kind">
<a class="skip" href="#formular">{{ $t['nav']['skip'] }}</a>

@include('buyout.preview')

@include('buyout.top')

<main id="obsah">
    <nav class="crumbs wrap" aria-label="{{ $t['kind_page']['crumbs'] }}">
        <ol>
            <li><a href="{{ $home }}">{{ $t['kind_page']['home'] }}</a></li>
            <li><a href="{{ $self }}" aria-current="page">{{ $words['h1'] }}</a></li>
        </ol>
    </nav>

    <section class="hero" id="uvod">
        <div class="wrap hero-grid">
            <div class="hero-words">
                <h1>{{ $words['h1'] }}</h1>
                <p class="lead">{{ $words['lead'] }}</p>
                <a class="button" href="#formular">{{ $t['hero']['button'] }}</a>
            </div>
            <div class="art art-of-kind"><img src="/vykup/art/{{ \App\Services\Buyout\BuyoutKindPages::kind($page) }}.svg" alt=""></div>
        </div>
    </section>

    @unless ($off)
    <section class="offer" id="co">
        <div class="wrap offer-grid">
            <h2>{{ $t['kind_page']['offer'] }}</h2>
            <ul>
                @foreach ($words['offer'] as $line)
                <li>{{ $line }}</li>
                @endforeach
            </ul>
        </div>
    </section>

    <section class="tell" id="popis">
        <div class="wrap">
            <h2>{{ $t['kind_page']['tell'] }}</h2>
            <ul class="tell-lines">
                @foreach ($words['tell'] as $line)
                <li><h3>{{ $line['title'] }}</h3><p>{{ $line['text'] }}</p></li>
                @endforeach
            </ul>
            {{-- The neighbours a seller of this often has as well; one that is not bought now is not named. --}}
            @foreach (array_intersect_key($words['near'] ?? [], $kindPages) as $other => $line)
            @php([$before, $after] = explode(':page', $line, 2))
            <p class="near">{{ $before }}<a href="{{ $kindPages[$other]['href'] }}">{{ $kindPages[$other]['name'] }}</a>{{ $after }}</p>
            @endforeach
        </div>
    </section>
    @endunless

    @include('buyout.label')

    <section class="after" id="jak">
        <div class="wrap">
            <div class="after-price">
                <h2>{{ $t['ask']['items']['price']['q'] }}</h2>
                <p class="lead">{{ $t['ask']['items']['price']['a'] }}</p>
            </div>
            <h2>{{ $t['kind_page']['how'] }}</h2>
            <ol class="after-steps">
                @foreach ($stepSays as $step => $said)
                <li>
                    <h3>{{ $t['how']['steps'][$step]['title'] }}</h3>
                    {{-- A step the settings say nothing of says its own sentence: a bare title over an empty column reads as something left out. --}}
                    <ul class="facts">
                        @foreach ($said !== [] ? $said : [$t['how']['steps'][$step]['text']] as $fact)
                        <li>{{ $fact }}</li>
                        @endforeach
                    </ul>
                </li>
                @endforeach
            </ol>
        </div>
    </section>

    @unless ($off)
    <section class="prepare" id="pred-odeslanim">
        <div class="wrap">
            <h2>{{ $t['prepare']['title'] }}</h2>
            @include('buyout.prepare')
        </div>
    </section>

    <section class="ask" id="otazky">
        <div class="wrap ask-grid">
            <h2>{{ $t['kind_page']['ask'] }}</h2>
            <div class="answers">
                @foreach ($words['ask'] as $about)
                <details>
                    <summary>{{ $about['q'] }}</summary>
                    <p>{{ $about['a'] }}</p>
                </details>
                @endforeach
            </div>
        </div>
    </section>
    @endunless

    @if (($others = array_diff_key($kindPages, [$page => true])) !== [])
    <section class="others" id="dalsi">
        <div class="wrap">
            <h2>{{ $t['kind_page']['others'] }}</h2>
            <ul>
                @foreach ($others as $link)
                <li><a href="{{ $link['href'] }}"><img src="/vykup/art/{{ $link['kind'] }}.svg" alt="" loading="lazy"><span>{{ $link['name'] }}</span></a></li>
                @endforeach
            </ul>
        </div>
    </section>
    @endif
</main>

@include('buyout.foot')

@if (! $closed)
{{-- On a phone the way to the form stays under the thumb; resources/buyout/bar.js shows it past the first screen. --}}
<div class="bar" id="bar"><a class="button" href="#formular">{{ $t['hero']['button'] }}</a></div>
@endif
</body>
</html>
