<?php

namespace App\Services\Buyout;

use App\Models\BuyoutRequest;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** What the buyout form may hold, and what is said to a person, in their language, when it holds something else. */
final class BuyoutForm
{
    public const int MOST_PHOTOS = 6;

    public const int PHOTO_KILOBYTES = 8192;

    /** Above any price of used technology, below what the column holds. */
    private const int MOST_CROWNS = 99_999_999;

    /** What the visitor typed or chose; the pictures, the trap and the stamp are not among them. */
    private const array TYPED = ['kind', 'model', 'condition', 'description', 'price', 'quantity', 'specs', 'age', 'accounts',
        'handover', 'name', 'phone', 'email', 'reply', 'city'];

    /** What goes into the request's `details`, together with the ticked `extras`. */
    private const array DETAILS = ['age', 'extras', 'accounts', 'specs'];

    private const int SPECS = 200;

    public function __construct(private readonly BuyoutPhotos $photos) {}

    /**
     * The typed fields as plain text and the ticked extras as a list, for the page that shows the form again.
     *
     * @return array<string, string|list<string>>
     */
    public static function typed(Request $request): array
    {
        $typed = [];
        foreach (self::TYPED as $field) {
            $value = $request->input($field);
            $value = is_scalar($value) ? (string) $value : '';
            // Only the description has lines. A line break in another field is no browser's: it would write a line of its
            // own into the message the operators get.
            $value = $field === 'description' ? $value : (string) preg_replace('/[\s\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $value);
            $typed[$field] = mb_substr(trim($value), 0, 4000);
        }

        $typed['extras'] = array_values(array_filter((array) $request->input('extras'), is_string(...)));

        return $typed;
    }

    /**
     * The request's values, or the errors by field: `form` holds what belongs to none of them.
     *
     * @return array{values: array<string, mixed>, photos: list<UploadedFile>, errors: array<string, list<string>>}
     */
    public function read(Request $request, string $lang): array
    {
        $refused = fn (string $why): array => ['values' => [], 'photos' => [], 'errors' => ['form' => [self::says($why, $lang)]]];
        $site = BuyoutSite::forPage();
        if (! $site['open']) {
            return $refused('closed');
        }
        if (filled($request->input('website'))) {
            return $refused('trap');
        }
        $stamp = BuyoutStamp::check($request->input('started'));
        if ($stamp !== BuyoutStamp::GOOD) {
            // A script keeps the page it has, so it is asked to load it anew; a plain form gets a new stamp with the answer.
            return $refused($stamp === BuyoutStamp::STALE && $request->expectsJson() ? 'stale_script' : $stamp);
        }

        $values = array_map(fn (string|array $value): string|array|null => $value === '' ? null : $value, self::typed($request));
        // An emptied field of a number that stands at one says one.
        $values['quantity'] ??= '1';
        $values['price'] = $values['price'] === null ? null : self::crowns($values['price']);
        $photos = $request->file('photos') ?? [];
        $photos = is_array($photos) ? array_values($photos) : [$photos];

        $validator = Validator::make([...$values, 'photos' => $photos], $this->rules($site, $values['reply'], $lang), $this->messages($lang));
        $errors = [];
        foreach ($validator->errors()->messages() as $field => $messages) {
            $field = explode('.', $field)[0];
            $errors[$field] = array_values(array_unique([...($errors[$field] ?? []), ...$messages]));
        }
        if ($errors === [] && $values['price'] !== null) {
            $values['price'] = (int) $values['price'];
        }

        return ['values' => $errors === [] ? self::kept($values) : $values, 'photos' => $photos, 'errors' => $errors];
    }

    /**
     * The values as the table holds them. A mark about accounts beside a monitor was left from another kind, chosen first.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function kept(array $values): array
    {
        if (! in_array($values['kind'], BuyoutRequest::KINDS_WITH_ACCOUNTS, true)) {
            $values['accounts'] = null;
        }
        $values['extras'] = array_values(array_intersect(BuyoutRequest::EXTRAS, $values['extras']));
        $details = array_filter(array_intersect_key($values, array_flip(self::DETAILS)));

        return [...array_diff_key($values, array_flip(self::DETAILS)), 'quantity' => (int) $values['quantity'], 'details' => $details === [] ? null : $details];
    }

    /** A price as people write it - «12 000», «12.000», «12 000,-», «12 000 Kč» - as bare digits; anything else is left as it is. */
    private static function crowns(string $typed): string
    {
        $price = (string) preg_replace('/\s+/u', '', $typed);

        // The same rule is in resources/buyout/price.js.
        return preg_match('/^(\d+|[1-9]\d{0,2}(?:\.\d{3})+)(?:,(?:--?|[–—]))?(?:Kč|Kc|CZK)?$/iu', $price, $said) === 1 ? str_replace('.', '', $said[1]) : $price;
    }

    public static function says(string $error, string $lang): string
    {
        return (string) trans('buyout.errors.'.$error, [], $lang);
    }

    /**
     * @param  array<string, mixed>  $site
     * @return array<string, mixed>
     */
    private function rules(array $site, ?string $reply, string $lang): array
    {
        // Which contact is needed: the one the answer is wanted by, else either.
        $needs = match ($reply) {
            'call', 'message' => ['phone' => 'required', 'email' => 'nullable'],
            'email' => ['phone' => 'nullable', 'email' => 'required'],
            default => ['phone' => 'required_without:email', 'email' => 'nullable'],
        };
        $phone = function (string $attribute, mixed $value, Closure $fail) use ($lang): void {
            if (! BuyoutSite::isPhone((string) $value)) {
                $fail(self::says('phone', $lang));
            }
        };
        $opens = function (string $attribute, mixed $value, Closure $fail) use ($lang): void {
            if ($value instanceof UploadedFile && ! $this->photos->isSafe($value)) {
                $fail(self::says('photo_unreadable', $lang));
            }
        };

        return [
            'kind' => ['bail', 'required', Rule::in(BuyoutRequest::KINDS), Rule::notIn($site['kinds_off'])],
            'model' => ['required', 'string', 'max:160'],
            'condition' => ['required', Rule::in(BuyoutRequest::CONDITIONS)],
            'description' => ['nullable', 'string', 'max:2000'],
            'price' => ['bail', 'nullable', 'regex:/^\d{1,12}$/', 'integer', 'min:0', 'max:'.self::MOST_CROWNS],
            'quantity' => ['bail', 'regex:/^\d{1,3}$/', 'integer', 'min:1', 'max:'.BuyoutRequest::MOST_PIECES],
            'specs' => ['nullable', 'string', 'max:'.self::SPECS],
            'age' => ['nullable', Rule::in(BuyoutRequest::AGES)],
            'extras.*' => [Rule::in(BuyoutRequest::EXTRAS)],
            'accounts' => ['nullable', Rule::in(BuyoutRequest::ACCOUNTS)],
            'reply' => ['nullable', Rule::in(BuyoutRequest::REPLIES)],
            'handover' => ['bail', 'required', Rule::in([BuyoutRequest::POST, BuyoutRequest::PERSON]),
                ...($site['visits'] !== null ? [] : [Rule::notIn([BuyoutRequest::PERSON])])],
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['bail', $needs['phone'], 'nullable', 'max:40', $phone],
            'email' => ['bail', $needs['email'], 'nullable', 'max:160', 'email'],
            'city' => ['nullable', 'string', 'max:120'],
            'photos' => ['array', 'max:'.self::MOST_PHOTOS],
            'photos.*' => ['bail', 'file', 'max:'.self::PHOTO_KILOBYTES, 'mimetypes:image/jpeg,image/png,image/webp', $opens],
        ];
    }

    /** @return array<string, string> */
    private function messages(string $lang): array
    {
        return array_map(fn (string $error): string => self::says($error, $lang), [
            'kind' => 'kind', 'kind.not_in' => 'kind_off',
            'model.required' => 'model', 'model.max' => 'model_long',
            'condition' => 'condition',
            'description.max' => 'description_long',
            'price' => 'price',
            'quantity' => 'quantity', 'specs.max' => 'specs_long',
            'age' => 'choice', 'extras.*' => 'choice', 'accounts' => 'choice', 'reply' => 'choice',
            'handover' => 'handover', 'handover.not_in' => 'handover_person',
            'name.required' => 'name', 'name.max' => 'name_long',
            'phone.required_without' => 'contact', 'phone.required' => 'reply_phone', 'phone.max' => 'phone',
            'email' => 'email', 'email.required' => 'reply_email',
            'city.max' => 'city_long',
            'photos.array' => 'photo_unreadable', 'photos.max' => 'photos_many',
            'photos.*.uploaded' => 'photo_big', 'photos.*.max' => 'photo_big',
            'photos.*.file' => 'photo_unreadable', 'photos.*.mimetypes' => 'photo_type',
        ]);
    }
}
