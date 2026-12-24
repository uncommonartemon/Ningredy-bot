{{-- Who buys and how to reach them: what the settings hold. --}}
<footer class="foot">
    <div class="wrap foot-grid">
        <p class="foot-brand">{{ $site['name'] }}</p>
        @if ($kindPages !== [])
        <nav class="foot-kinds" aria-label="{{ $t['what']['title'] }}">
            <ul>
                @foreach ($kindPages as $link)
                <li><a href="{{ $link['href'] }}">{{ $link['name'] }}</a></li>
                @endforeach
            </ul>
        </nav>
        @endif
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
