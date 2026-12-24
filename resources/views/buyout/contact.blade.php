{{-- The ways to write or call, those the settings hold. --}}
@if ($site['email'] !== null)<a href="{{ \App\Services\Support\MailLink::to($site['email']) }}">{{ $site['email'] }}</a>@endif{{ $site['email'] !== null && $site['phone'] !== null ? ', ' : '' }}@if ($site['phone'] !== null)<a href="tel:{{ preg_replace('/[^\d+]/', '', $site['phone']) }}">{{ $site['phone'] }}</a>@endif
