{{-- Only the lines of the chosen kind, as kind.js leaves them; until one is chosen, each line says whom it is for. --}}
<ul class="todo {{ $notPrepared === null ? '' : 'chosen' }}" data-follows>
    @foreach ($prepare as $item => $kinds)
    <li data-for="{{ implode(' ', $kinds) }}" @if (in_array($item, $notPrepared ?? [], true)) hidden @endif>
        <h3>{{ $t['prepare']['items'][$item]['title'] }}</h3>
        <p>{{ $t['prepare']['items'][$item]['text'] }}</p>
        @if (count($kinds) < count(\App\Models\BuyoutRequest::KINDS))
        <p class="only">{{ mb_ucfirst(implode(', ', array_map(mb_lcfirst(...), array_intersect_key($t['form']['kinds'], array_flip(array_diff($kinds, ['other'])))))) }}</p>
        @endif
    </li>
    @endforeach
</ul>
