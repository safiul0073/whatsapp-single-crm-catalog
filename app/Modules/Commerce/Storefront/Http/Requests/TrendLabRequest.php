<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use App\Modules\Commerce\Storefront\Models\TrendIdea;
use App\Modules\Commerce\Storefront\Services\TrendLabService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class TrendLabRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->has('store_workspace');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $amounts = [
            'sets' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'target_price' => ['nullable', 'decimal:0,2', 'gt:0', 'max:1000000'],
        ];

        return match ($this->route()->getActionMethod()) {
            'index' => [
                'kind' => ['nullable', Rule::in([...TrendIdea::KINDS, TrendIdea::DESIGN])],
                'stage' => ['nullable', Rule::in(TrendIdea::STAGES)],
                'sort' => ['nullable', Rule::in(['popular', 'new'])],
                'mine' => ['nullable', 'boolean'],
                'page' => ['nullable', 'integer', 'min:1'],
            ],
            'store' => ['kind' => ['required', Rule::in(TrendIdea::KINDS)], ...self::detailRules(), ...$amounts],
            'vote' => ['voted' => ['required', 'boolean']],
            'interest' => $amounts,
            default => [],
        };
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function detailRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'color' => ['nullable', 'required_if:kind,color', 'string', 'max:60'],
            'season' => ['nullable', 'required_if:kind,season', Rule::in(TrendIdea::SEASONS)],
            'season_year' => ['nullable', 'integer', 'min:'.now()->year, 'max:'.(now()->year + 3)],
            'photos' => ['nullable', 'array', 'max:'.TrendLabService::MAX_PHOTOS],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120', self::pixelRule()],
        ];
    }

    private static function pixelRule(): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail): void {
            [$width, $height] = @getimagesize($value->getRealPath()) ?: [0, 0];
            if ($width * $height > TrendLabService::MAX_PIXELS) {
                $fail(__('This photo is too large. Use one of 16 megapixels or less.'));
            }
        };
    }

    /**
     * @return array<int, \Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            // A price alone says nothing about demand.
            if ($this->filled('target_price') && ! $this->filled('sets')) {
                $validator->errors()->add('sets', __('Say how many sets you would buy at that price.'));
            }
        }];
    }
}
