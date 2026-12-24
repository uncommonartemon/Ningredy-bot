{{-- What an admin is told above the page they look at before it is public. --}}
@if ($preview)
<p class="preview" data-preview role="note">{{ __('Предпросмотр страницы выкупа: форма видна, но ничего не отправляет.') }} @unless ($site['open']) {{ __('Сейчас на самом сайте вместо формы стоит строка о том, что она закрыта.') }} @endunless</p>
@endif
