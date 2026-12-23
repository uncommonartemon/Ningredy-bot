{{-- What is wrong with one field. The line is always there: a script writes into it what the server answered. --}}
<p class="err" id="e-{{ $field }}" @if (empty($errors[$field])) hidden @endif>{{ implode(' ', $errors[$field] ?? []) }}</p>
