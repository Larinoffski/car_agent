<?php

namespace App\Modules\Listings\Http\Requests;

use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;
use App\Modules\Listings\Enums\ListingSort;
use App\Modules\Listings\Enums\Transmission;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Pagination\Cursor;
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
            'cursor' => ['nullable', 'string', fn (string $attribute, mixed $value, callable $fail) => Cursor::fromEncoded(is_string($value) ? $value : null) === null
                ? $fail('The cursor is not valid.')
                : null],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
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
