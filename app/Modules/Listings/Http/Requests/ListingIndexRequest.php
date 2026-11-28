<?php

namespace App\Modules\Listings\Http\Requests;

use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;
use App\Modules\Listings\Enums\ListingSort;
use App\Modules\Listings\Enums\Transmission;
use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListingIndexRequest extends FormRequest
{
    private const array RANGES = [['year_min', 'year_max'], ['price_min', 'price_max']];

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'make' => ['nullable', 'string', 'max:64'],
            'model' => ['nullable', 'string', 'max:64'],
            'year_min' => ['nullable', 'integer', 'between:1900,2100'],
            'year_max' => ['nullable', 'integer', 'between:1900,2100'],
            'price_min' => ['nullable', 'integer', 'min:0'],
            'price_max' => ['nullable', 'integer', 'min:0'],
            'mileage_max' => ['nullable', 'integer', 'between:0,2147483647'],
            'body_type' => ['nullable', Rule::enum(BodyType::class)],
            'transmission' => ['nullable', Rule::enum(Transmission::class)],
            'fuel_type' => ['nullable', Rule::enum(FuelType::class)],
            'dealer_id' => ['nullable', 'integer', 'between:1,2147483647'],
            'sort' => ['nullable', Rule::enum(ListingSort::class)],
            'cursor' => ['nullable', 'string', 'max:2048', fn (string $attribute, mixed $value, Closure $fail) => $this->cursorMatchesSort($value) ?: $fail('The cursor is not valid for this sort.')],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    /**
     * A cursor is client-supplied data that ends up in SQL, so it must carry exactly the values the
     * requested sort compares: an integer id plus a date (newest) or an integer price (price sorts).
     */
    private function cursorMatchesSort(mixed $value): bool
    {
        // Cursor::fromEncoded() itself fails on a missing direction flag, so decode by hand first.
        $decoded = is_string($value) ? base64_decode(strtr($value, '-_', '+/'), true) : false;
        $parameters = $decoded === false ? null : json_decode($decoded, true);

        if (! is_array($parameters)) {
            return false;
        }

        $sortKey = ($this->enum('sort', ListingSort::class) ?? ListingSort::Newest) === ListingSort::Newest
            ? 'created_at'
            : 'price_cents';

        if (! is_bool($parameters['_pointsToNextItems'] ?? null)) {
            return false;
        }

        $id = $parameters['id'] ?? null;
        $key = $parameters[$sortKey] ?? null;

        if (! is_int($id) || $id < 1) {
            return false;
        }

        return $sortKey === 'price_cents'
            ? is_int($key) && $key >= 0
            : is_string($key) && DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $key) !== false
                && DateTimeImmutable::getLastErrors() === false;
    }

    /**
     * PostgreSQL rejects a NUL byte and invalid UTF-8 in text. The raw query string is checked because
     * TrimStrings strips a NUL at the ends of a value before validation sees it.
     */
    private function rejectUnsafeText(Validator $validator): void
    {
        parse_str($this->getQueryString() ?? '', $raw);

        foreach (['make', 'model'] as $field) {
            $value = $raw[$field] ?? null;

            if (is_string($value) && (str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8'))) {
                $validator->errors()->add($field, "The $field field must be valid text.");
            }
        }
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $this->rejectUnsafeText($validator);

            foreach (self::RANGES as [$min, $max]) {
                if ($validator->errors()->hasAny([$min, $max]) || ! $this->filled($min) || ! $this->filled($max)) {
                    continue;
                }

                if ($this->integer($min) > $this->integer($max)) {
                    $validator->errors()->add($max, "The $max field must be greater than or equal to $min.");
                }
            }
        }];
    }
}
