{{-- The ways to ask before filling the form in: those the settings hold, and nothing when they hold none. --}}
@if ($site['phone'] !== null || $site['whatsapp'] !== null || $site['telegram'] !== null)
<div class="talk">
    <p>{{ $t['talk']['title'] }}</p>
    <ul>
        @if ($site['phone'] !== null)
        <li><a href="tel:{{ preg_replace('/[^\d+]/', '', $site['phone']) }}">{{ $site['phone'] }}</a></li>
        @endif
        @if ($site['whatsapp'] !== null)
        <li><a href="https://wa.me/{{ preg_replace('/\D/', '', $site['whatsapp']) }}" rel="noopener nofollow">WhatsApp</a></li>
        @endif
        @if ($site['telegram'] !== null)
        <li><a href="https://t.me/{{ $site['telegram'] }}" rel="noopener nofollow">Telegram</a></li>
        @endif
    </ul>
</div>
@endif
