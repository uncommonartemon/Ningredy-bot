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
        <section class="label label-sent" data-state="sent" data-sent tabindex="-1" aria-labelledby="sent-title" @if ($sent === null) hidden @endif>
            <div class="cell">
                {{-- No heading: it stands hidden in every page, and would tell a search engine that an offer has been received. --}}
                <p class="sent-title" id="sent-title">{{ $t['sent']['title'] }}</p>
                <p class="number"><span>{{ $t['sent']['number'] }}</span> <b class="mono" data-number>{{ $sent['number'] ?? '' }}</b></p>
                <p class="lead">{{ $t['sent']['text'] }}</p>
                {{-- The address itself first: it can be copied and opened with scripts off. The buttons are shown by link.js where the browser can do it. --}}
                <div class="keep">
                    <p class="keep-link"><span>{{ $t['sent']['link'] }}</span> <a class="mono" data-link @if ($sent !== null) href="{{ $sent['link'] }}" @endif>{{ $sent['link'] ?? '' }}</a></p>
                    <div class="keep-ways">
                        <button type="button" class="button plain" data-copy data-done="{{ $t['sent']['copied'] }}" hidden>{{ $t['sent']['copy'] }}</button>
                        <button type="button" class="button plain" data-share data-title="{{ $t['sent']['share_title'] }}" hidden>{{ $t['sent']['share'] }}</button>
                        <a class="button plain" data-letter @if ($sent !== null) href="{{ $sent['letter'] }}" @endif>{{ $t['sent']['mail'] }}</a>
                    </div>
                    <p class="note">{{ $t['sent']['secret'] }}</p>
                </div>
                <p><a class="again" href="{{ $self }}#formular">{{ $t['sent']['again'] }}</a></p>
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
