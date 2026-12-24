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
    private const array TYPED = ['kind', 'model', 'condition', 'description', 'price', 'handover', 'name', 'phone', 'email', 'city'];

    public function __construct(private readonly BuyoutPhotos $photos) {}

    /**
     * The typed fields as plain text, for the page that shows the form again.
     *
     * @return array<string, string>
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

        $values = array_map(fn (string $value): ?string => $value === '' ? null : $value, self::typed($request));
        $values['price'] = $values['price'] === null ? null : self::crowns($values['price']);
        $photos = $request->file('photos') ?? [];
        $photos = is_array($photos) ? array_values($photos) : [$photos];

        $validator = Validator::make([...$values, 'photos' => $photos], $this->rules($site['visits'] !== null, $lang), $this->messages($lang));
        $errors = [];
        foreach ($validator->errors()->messages() as $field => $messages) {
            $field = explode('.', $field)[0];
            $errors[$field] = array_values(array_unique([...($errors[$field] ?? []), ...$messages]));
        }
        if ($errors === [] && $values['price'] !== null) {
            $values['price'] = (int) $values['price'];
        }

        return ['values' => $values, 'photos' => $photos, 'errors' => $errors];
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

    /** @return array<string, mixed> */
    private function rules(bool $visits, string $lang): array
    {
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
            'kind' => ['required', Rule::in(BuyoutRequest::KINDS)],
            'model' => ['required', 'string', 'max:160'],
            'condition' => ['required', Rule::in(BuyoutRequest::CONDITIONS)],
            'description' => ['nullable', 'string', 'max:2000'],
            'price' => ['bail', 'nullable', 'regex:/^\d{1,12}$/', 'integer', 'min:0', 'max:'.self::MOST_CROWNS],
            'handover' => ['bail', 'required', Rule::in([BuyoutRequest::POST, BuyoutRequest::PERSON]),
                ...($visits ? [] : [Rule::notIn([BuyoutRequest::PERSON])])],
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['bail', 'nullable', 'required_without:email', 'max:40', $phone],
            'email' => ['bail', 'nullable', 'max:160', 'email'],
            'city' => ['nullable', 'string', 'max:120'],
            'photos' => ['array', 'max:'.self::MOST_PHOTOS],
            'photos.*' => ['bail', 'file', 'max:'.self::PHOTO_KILOBYTES, 'mimetypes:image/jpeg,image/png,image/webp', $opens],
        ];
    }

    /** @return array<string, string> */
    private function messages(string $lang): array
    {
        return array_map(fn (string $error): string => self::says($error, $lang), [
            'kind' => 'kind',
            'model.required' => 'model', 'model.max' => 'model_long',
            'condition' => 'condition',
            'description.max' => 'description_long',
            'price' => 'price',
            'handover' => 'handover', 'handover.not_in' => 'handover_person',
            'name.required' => 'name', 'name.max' => 'name_long',
            'phone.required_without' => 'contact', 'phone.max' => 'phone',
            'email' => 'email',
            'city.max' => 'city_long',
            'photos.array' => 'photo_unreadable', 'photos.max' => 'photos_many',
            'photos.*.uploaded' => 'photo_big', 'photos.*.max' => 'photo_big',
            'photos.*.file' => 'photo_unreadable', 'photos.*.mimetypes' => 'photo_type',
        ]);
    }
}
