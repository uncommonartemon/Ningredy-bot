{{-- The name of the page and its languages; `languages` says where each of them leads, `home` where the name does. --}}
<header class="top wrap">
    <a class="brand" href="{{ $home }}">{{ $site['name'] }}</a>
    <nav class="langs" aria-label="{{ $t['nav']['languages'] }}">
        @foreach (['cs' => 'CZ', 'uk' => 'UA', 'en' => 'EN'] as $language => $short)
        <a href="{{ $languages[$language] }}" hreflang="{{ $language }}" lang="{{ $language }}" aria-label="{{ trans('buyout.language', [], $language) }}" @if ($language === $lang) aria-current="page" @endif>{{ $short }}</a>
        @endforeach
    </nav>
</header>
