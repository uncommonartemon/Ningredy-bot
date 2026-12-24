{{-- The ways to ask: those the settings hold, and nothing when they hold none. `mail` adds the mail address, `title` says another thing above them. --}}
@php($mailed = ($mail ?? false) && $site['email'] !== null)
@if ($mailed || $site['phone'] !== null || $site['whatsapp'] !== null || $site['telegram'] !== null)
<div class="talk">
    <p>{{ $title ?? $t['talk']['title'] }}</p>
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
        @if ($mailed)
        <li><a href="{{ \App\Services\Support\MailLink::to($site['email']) }}">{{ $site['email'] }}</a></li>
        @endif
    </ul>
</div>
@endif
