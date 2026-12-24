{{-- The form of the buyout page, drawn as a shipping label; the variables are those of buyout.page. --}}
{{-- The address keeps the visitor at the form when the page comes back with errors, and names the page and its language. A preview has nowhere to send. --}}
@php($bad = fn (string $field): string => empty($errors[$field]) ? '' : 'bad')
@php($wrong = fn (string $field): string => empty($errors[$field]) ? 'false' : 'true')
<form class="label" data-state="form" data-opens-with="{{ $kind }}" @unless ($preview) action="{{ \App\Services\Buyout\BuyoutKindPages::sendTo($lang, $page) }}" method="post" enctype="multipart/form-data" @endunless>
    <div class="cell cell-head">
        <div>
            <h2>{{ $t['form']['title'] }}</h2>
            <p class="note">{{ $t['form']['lead'] }}</p>
            @include('buyout.talk')
        </div>
        <div class="code" aria-hidden="true">
            @include('buyout.bars')
            <span class="mono">V-······</span>
            <span class="note">{{ $t['form']['number_later'] }}</span>
        </div>
    </div>

    <div class="cell cell-what">
        {{-- What belongs to no field is said here itself; otherwise that some fields are marked. --}}
        <p class="alert" id="alert" role="alert" tabindex="-1" @if ($errors === []) hidden @endif>{{ $errors === [] ? '' : ($errors['form'][0] ?? $t['form']['errors_title']) }}</p>
        <fieldset class="{{ $bad('kind') }}" data-field="kind" aria-describedby="e-kind">
            <legend>{{ $t['form']['kind'] }} <i class="req">*</i></legend>
            <div class="choices choices-kind">
                @foreach ($t['form']['kinds'] as $value => $name)
                @if (in_array($value, $site['kinds_on'], true))
                <label><input type="radio" name="kind" value="{{ $value }}" required @checked($chosen === $value)><span>{{ $name }}</span></label>
                @else
                <label class="off"><input type="radio" name="kind" value="{{ $value }}" disabled><span>{{ $name }}<small>{{ $t['what']['off'] }}</small></span></label>
                @endif
                @endforeach
            </div>
            @include('buyout.problem', ['field' => 'kind'])
        </fieldset>
        <div class="pair pair-model">
            <div class="field {{ $bad('model') }}" data-field="model">
                <label for="model">{{ $t['form']['model'] }} <i class="req">*</i></label>
                <input id="model" name="model" type="text" maxlength="160" required autocomplete="off" value="{{ $old['model'] ?? '' }}" aria-invalid="{{ $wrong('model') }}" aria-describedby="h-model e-model">
                <p class="hint" id="h-model">{{ $t['form']['model_hint'] }}</p>
                @include('buyout.problem', ['field' => 'model'])
                <details class="help">
                    <summary>{{ $t['form']['model_help']['title'] }}</summary>
                    <ul data-follows>
                        @foreach ($modelHelp as $line => $kinds)
                        <li data-for="{{ implode(' ', $kinds) }}" @if (in_array($line, $notHelped ?? [], true)) hidden @endif>{{ $t['form']['model_help']['lines'][$line] }}</li>
                        @endforeach
                    </ul>
                    <p>{{ $t['form']['model_help']['photo'] }}</p>
                </details>
            </div>
            <div class="field {{ $bad('price') }}" data-field="price">
                <label for="price">{{ $t['form']['price'] }}</label>
                <span class="unit"><input id="price" name="price" type="text" inputmode="numeric" maxlength="16" autocomplete="off" value="{{ $old['price'] ?? '' }}" aria-invalid="{{ $wrong('price') }}" aria-describedby="h-price e-price"><b>{{ $t['form']['currency'] }}</b></span>
                <p class="hint" id="h-price">{{ $t['form']['price_hint'] }}</p>
                @include('buyout.problem', ['field' => 'price'])
            </div>
        </div>
        <div class="pair pair-model">
            <div class="field {{ $bad('specs') }}" data-field="specs">
                <label for="specs">{{ $t['form']['specs'] }}</label>
                <input id="specs" name="specs" type="text" maxlength="200" autocomplete="off" value="{{ $old['specs'] ?? '' }}" placeholder="{{ $t['form']['specs_examples'][$chosen] ?? $t['form']['specs_examples']['notebook'] }}" aria-invalid="{{ $wrong('specs') }}" aria-describedby="h-specs e-specs">
                <p class="hint" id="h-specs">{{ $t['form']['specs_hint'] }}</p>
                @include('buyout.problem', ['field' => 'specs'])
            </div>
            <div class="field {{ $bad('quantity') }}" data-field="quantity">
                <label for="quantity">{{ $t['form']['quantity'] }}</label>
                <input id="quantity" name="quantity" type="text" inputmode="numeric" maxlength="3" autocomplete="off" value="{{ $old['quantity'] ?? '1' }}" aria-invalid="{{ $wrong('quantity') }}" aria-describedby="h-quantity e-quantity">
                <p class="hint" id="h-quantity">{{ $t['form']['quantity_hint'] }}</p>
                @include('buyout.problem', ['field' => 'quantity'])
            </div>
        </div>
        <div class="field {{ $bad('description') }}" data-field="description">
            <label for="description">{{ $t['form']['description'] }}</label>
            <textarea id="description" name="description" rows="3" maxlength="2000" aria-invalid="{{ $wrong('description') }}" aria-describedby="h-description e-description">{{ $old['description'] ?? '' }}</textarea>
            <p class="hint" id="h-description">{{ $t['form']['description_hint'] }}</p>
            @include('buyout.problem', ['field' => 'description'])
        </div>
    </div>

    <div class="cell cell-two">
        <fieldset class="{{ $bad('condition') }}" data-field="condition" aria-describedby="e-condition">
            <legend>{{ $t['form']['condition'] }} <i class="req">*</i></legend>
            <div class="choices choices-rows">
                @foreach ($t['form']['conditions'] as $value => $name)
                <label><input type="radio" name="condition" value="{{ $value }}" required @checked(($old['condition'] ?? '') === $value)><span><span>{{ $name }}</span><small>{{ $t['form']['condition_hints'][$value] }}</small></span></label>
                @endforeach
            </div>
            @include('buyout.problem', ['field' => 'condition'])
        </fieldset>
        <div class="field photos {{ $bad('photos') }}" data-field="photos">
            <label class="photos-title" for="photos">{{ $t['form']['photos'] }}</label>
            <p class="tips">{{ $t['form']['photos_tips'] }}</p>
            <div class="drop" id="drop">
                <input id="photos" name="photos[]" type="file" accept="image/jpeg,image/png,image/webp" multiple data-most="{{ \App\Services\Buyout\BuyoutForm::MOST_PHOTOS }}" aria-describedby="h-photos e-photos">
                <label class="drop-call" for="photos"><b>{{ $t['form']['photos_add'] }}</b> <span class="drop-or">{{ $t['form']['photos_drop'] }}</span></label>
                <ul class="shots" id="shots"></ul>
            </div>
            <p class="hint" id="h-photos">{{ $t['form']['photos_hint'] }}</p>
            @if ($photosAgain)
            <p class="hint again-photos" data-photos-again>{{ $t['form']['photos_again'] }}</p>
            @endif
            @include('buyout.problem', ['field' => 'photos'])
        </div>
    </div>

    <div class="cell cell-more">
        <h3>{{ $t['form']['more'] }}</h3>
        <p class="hint">{{ $t['form']['more_hint'] }}</p>
        <div class="more" data-follows>
            <fieldset class="{{ $bad('age') }}" data-field="age" aria-describedby="e-age">
                <legend>{{ $t['form']['age'] }}</legend>
                <div class="choices">
                    @foreach ($t['form']['ages'] as $value => $name)
                    <label><input type="radio" name="age" value="{{ $value }}" @checked(($old['age'] ?? '') === (string) $value)><span>{{ $name }}</span></label>
                    @endforeach
                </div>
                @include('buyout.problem', ['field' => 'age'])
            </fieldset>
            <fieldset class="{{ $bad('extras') }}" data-field="extras" aria-describedby="e-extras">
                <legend>{{ $t['form']['extras'] }}</legend>
                <div class="choices">
                    @foreach ($t['form']['extras_names'] as $value => $name)
                    <label><input type="checkbox" name="extras[]" value="{{ $value }}" @checked(in_array($value, $old['extras'] ?? [], true))><span>{{ $name }}</span></label>
                    @endforeach
                </div>
                @include('buyout.problem', ['field' => 'extras'])
            </fieldset>
            <fieldset class="{{ $bad('accounts') }}" data-field="accounts" data-for="{{ implode(' ', \App\Models\BuyoutRequest::KINDS_WITH_ACCOUNTS) }}" @if ($chosen !== '' && ! in_array($chosen, \App\Models\BuyoutRequest::KINDS_WITH_ACCOUNTS, true)) hidden @endif aria-describedby="h-accounts e-accounts">
                <legend>{{ $t['form']['accounts'] }}</legend>
                <div class="choices">
                    @foreach ($t['form']['accounts_names'] as $value => $name)
                    <label><input type="radio" name="accounts" value="{{ $value }}" @checked(($old['accounts'] ?? '') === $value)><span>{{ $name }}</span></label>
                    @endforeach
                </div>
                <p class="hint" id="h-accounts">{{ $t['form']['accounts_hint'] }}</p>
                @include('buyout.problem', ['field' => 'accounts'])
            </fieldset>
        </div>
    </div>

    <div class="cell cell-hand">
        <fieldset class="{{ $bad('handover') }}" data-field="handover" aria-describedby="e-handover">
            <legend>{{ $t['form']['handover'] }} <i class="req">*</i></legend>
            <div class="choices choices-two">
                <label><input type="radio" name="handover" value="post" required @checked($site['visits'] === null || ($old['handover'] ?? '') === 'post')><span><span>{{ $t['form']['handovers']['post'] }}</span><small>{{ $t['form']['post_hint'] }}</small></span></label>
                @if ($site['visits'] !== null)
                <label><input type="radio" name="handover" value="person" @checked(($old['handover'] ?? '') === 'person')><span><span>{{ $t['form']['handovers']['person'] }}</span><small>{{ $site['visits'] }}</small></span></label>
                @endif
            </div>
            @include('buyout.problem', ['field' => 'handover'])
        </fieldset>
    </div>

    <div class="cell cell-who">
        <h3>{{ $t['form']['contact'] }}</h3>
        <div class="pair">
            <div class="field {{ $bad('name') }}" data-field="name">
                <label for="name">{{ $t['form']['name'] }} <i class="req">*</i></label>
                <input id="name" name="name" type="text" maxlength="120" required autocomplete="name" value="{{ $old['name'] ?? '' }}" aria-invalid="{{ $wrong('name') }}" aria-describedby="e-name">
                @include('buyout.problem', ['field' => 'name'])
            </div>
            <div class="field {{ $bad('city') }}" data-field="city">
                <label for="city">{{ $t['form']['city'] }}</label>
                <input id="city" name="city" type="text" maxlength="120" autocomplete="address-level2" value="{{ $old['city'] ?? '' }}" aria-invalid="{{ $wrong('city') }}" aria-describedby="e-city">
                @include('buyout.problem', ['field' => 'city'])
            </div>
        </div>
        <div class="pair">
            <div class="field {{ $bad('phone') }}" data-field="phone">
                <label for="phone">{{ $t['form']['phone'] }}</label>
                <input id="phone" name="phone" type="tel" maxlength="40" autocomplete="tel" value="{{ $old['phone'] ?? '' }}" aria-invalid="{{ $wrong('phone') }}" aria-describedby="h-contact e-phone">
                @include('buyout.problem', ['field' => 'phone'])
            </div>
            <div class="field {{ $bad('email') }}" data-field="email">
                <label for="email">{{ $t['form']['email'] }}</label>
                <input id="email" name="email" type="email" maxlength="160" autocomplete="email" value="{{ $old['email'] ?? '' }}" aria-invalid="{{ $wrong('email') }}" aria-describedby="h-contact e-email">
                @include('buyout.problem', ['field' => 'email'])
            </div>
        </div>
        <p class="hint" id="h-contact"><i class="req">*</i> {{ $t['form']['contact_hint'] }}</p>
        <fieldset class="reply {{ $bad('reply') }}" data-field="reply" aria-describedby="e-reply">
            <legend>{{ $t['form']['reply'] }}</legend>
            <div class="choices">
                @foreach ($t['form']['replies'] as $value => $name)
                <label><input type="radio" name="reply" value="{{ $value }}" @checked(($old['reply'] ?? '') === $value)><span>{{ $name }}</span></label>
                @endforeach
            </div>
            @include('buyout.problem', ['field' => 'reply'])
        </fieldset>
    </div>

    <div class="cell cell-send">
        <div class="trap" data-trap aria-hidden="true"><label for="website">{{ $t['form']['website'] }}</label><input id="website" name="website" type="text" tabindex="-1" autocomplete="off"></div>
        <input type="hidden" name="lang" value="{{ $lang }}">
        @if ($page !== null)
        {{-- A refused form comes back on the page it was sent from. --}}
        <input type="hidden" name="page" value="{{ $page }}">
        @endif
        {{-- autocomplete: a browser that keeps a form over a reload must not keep a stamp that is out of date. --}}
        <input type="hidden" name="started" value="{{ $started }}" autocomplete="off">
        <button type="submit" @disabled($preview) class="button" id="send"><span>{{ $t['form']['submit'] }}</span></button>
        <p class="note">{{ $t['form']['privacy'] }} {{-- The whole text stands on the start page; from another page it opens beside the form, or the filled-in form would be lost. --}}
            <a href="{{ $page === null ? '' : $home }}#udaje" @if ($page !== null) target="_blank" @endif>{{ $t['form']['privacy_link'] }}</a></p>
    </div>
</form>
{{-- What the script says itself. Data, not a script. --}}
<script type="application/json" id="page-data">{!! json_encode(['errors' => $t['errors'], 'form' => \Illuminate\Support\Arr::only($t['form'], ['errors_title', 'photos_remove', 'submit', 'sending', 'failed', 'specs_examples'])], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
