{{--
    The page of one request, opened by its secret link (decision of 2026-12-24): BuyoutPage::follow() lists what it is given,
    and the person is not in it. It works with scripts off: every answer is a plain form, and the two that end the matter are
    opened first and sent second. No picture and no text for link previews: a messenger shows its title and nothing of the offer.
--}}
@php($f = $t['follow'])
@php($now = $f['states'][$stage])
<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $f['title'] }} – {{ $site['name'] }}</title>
    <meta name="robots" content="noindex, nofollow, noarchive">
    <meta name="referrer" content="no-referrer">
    <meta name="theme-color" content="#0e1330">
    <meta name="color-scheme" content="dark">
    <link rel="icon" href="{{ $icon }}" type="image/svg+xml">
    @vite('resources/buyout/app.js')
</head>
<body class="follow" data-page="request">
<a class="skip" href="#stav">{{ $f['skip'] }}</a>
@include('buyout.top')

<main class="kraft">
    <div class="parcel">
        <article class="label">
            <div class="cell cell-head">
                <div>
                    <h1>{{ $f['heading'] }} <span class="mono">{{ $number }}</span></h1>
                    <p class="thing">{{ $model }}</p>
                    <p class="note">{{ implode(' · ', $what) }}</p>
                    <p class="note">{{ str_replace(':date', $sentOn, $f['sent_on']) }}</p>
                </div>
                <div class="code" aria-hidden="true">@include('buyout.bars')</div>
            </div>

            <div class="cell cell-track">
                <section class="now" id="stav" tabindex="-1" data-stage="{{ $stage }}">
                    @if ($error !== null)
                    <p class="alert" role="alert">{{ $f['errors'][$error] ?? $t['errors'][$error] }}</p>
                    @endif
                    <h2>{{ $now['title'] }}</h2>
                    @if ($price !== null)
                    <p class="price @if ($stage === 'expired') past @endif"><span>{{ $f['price'] }}</span> <b>{{ $price }}</b></p>
                    @endif
                    @if ($until !== null && in_array($stage, ['offered', 'again', 'expired'], true))
                    <p class="until">{{ str_replace(':date', $until, $f[$stage === 'expired' ? 'was_until' : 'until']) }}</p>
                    @endif
                    <p class="lead">{{ $now['text'] }}</p>
                    @if ($message !== null)
                    <blockquote class="said"><h3>{{ $f['message'] }}</h3><p>{!! nl2br(e($message)) !!}</p></blockquote>
                    @endif

                    @if ($stage === 'agreed')
                    <div class="where">
                        @if ($byPost)
                        <h3>{{ $f['where']['post'] }}</h3>
                        @if ($site['parcels'] !== null)
                        <p class="address">{{ $site['parcels'] }}</p>
                        <p>{{ str_replace(':number', $number, $f['where']['number']) }}</p>
                        @else
                        <p>{{ $f['where']['post_later'] }} {{ str_replace(':number', $number, $f['where']['number']) }}</p>
                        @endif
                        <p><a href="{{ $home }}#pred-odeslanim">{{ $f['where']['prepare'] }}</a></p>
                        @elseif ($site['visits'] !== null)
                        <h3>{{ $f['where']['person'] }}</h3>
                        <p class="address">{{ $site['visits'] }}</p>
                        <p>{{ $f['where']['person_when'] }}</p>
                        @else
                        <h3>{{ $f['where']['person'] }}</h3>
                        <p>{{ $f['where']['person_later'] }}</p>
                        @endif
                    </div>
                    @endif

                    @if ($facts !== [])
                    <ul class="facts">
                        @foreach ($facts as $fact)
                        <li>{{ $fact }}</li>
                        @endforeach
                    </ul>
                    @endif

                    @if (in_array($stage, ['offered', 'again'], true))
                    {{-- The form names the price it agrees to: should the shop change it meanwhile, the server says so instead. --}}
                    <form class="answer" method="post">
                        <div class="choices"><label><input type="checkbox" name="agreed" value="1" required autocomplete="off"><span>{{ str_replace(':price', $price, $f['agree_tick']) }}</span></label></div>
                        <input type="hidden" name="price" value="{{ $named }}" autocomplete="off">
                        <input type="hidden" name="started" value="{{ $started }}" autocomplete="off">
                        <button class="button" name="do" value="agree">{{ $f['agree'] }}</button>
                    </form>
                    <details class="help no" @if ($did === 'decline') open @endif>
                        <summary>{{ $f['decline'] }}</summary>
                        <form method="post">
                            <div class="field @if ($error === 'reason_long') bad @endif">
                                <label for="reason">{{ $f['reason'] }}</label>
                                <textarea id="reason" name="reason" rows="3" maxlength="{{ \App\Services\Buyout\SellerAnswer::REASON }}" aria-describedby="h-reason">{{ $reason }}</textarea>
                                <p class="hint" id="h-reason">{{ $f['reason_hint'] }}</p>
                            </div>
                            <input type="hidden" name="price" value="{{ $named }}" autocomplete="off">
                            <input type="hidden" name="started" value="{{ $started }}" autocomplete="off">
                            <button class="button plain" name="do" value="decline">{{ $f['decline_send'] }}</button>
                        </form>
                    </details>
                    @endif
                </section>

                <section class="way">
                    <h2>{{ $f['way'] }}</h2>
                    <ol class="track">
                        @foreach ($steps as $step => $mark)
                        <li class="{{ $mark }}" @if (in_array($mark, ['now', 'end'], true)) aria-current="step" @endif>{{ $f['steps'][$step] }}@if ($mark === 'done') <span class="unseen">({{ $f['done'] }})</span>@endif</li>
                        @endforeach
                    </ol>
                </section>
            </div>

            <div class="cell cell-end">
                @include('buyout.talk', ['title' => $f['talk'], 'mail' => true])
                @if ($canWithdraw)
                <details class="help no" @if ($did === 'withdraw') open @endif>
                    <summary>{{ $f['withdraw'] }}</summary>
                    <form method="post">
                        <p>{{ $f['withdraw_text'] }}</p>
                        <input type="hidden" name="started" value="{{ $started }}" autocomplete="off">
                        <button class="button plain" name="do" value="withdraw">{{ $f['withdraw_send'] }}</button>
                    </form>
                </details>
                @endif
                <p class="note">{{ $f['secret'] }} <a href="{{ $home }}#udaje">{{ $t['privacy']['title'] }}</a></p>
            </div>
        </article>
    </div>
</main>

@include('buyout.foot')
</body>
</html>
