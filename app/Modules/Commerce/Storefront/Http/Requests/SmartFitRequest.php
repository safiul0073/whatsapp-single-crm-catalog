<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use App\Modules\Commerce\Storefront\Services\SmartFitService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Body details for Smart Fit, always in centimetres and kilograms. Everything is optional:
 * the answer says which measurements are still needed.
 */
class SmartFitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->has('store_workspace');
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'group' => ['nullable', Rule::in(['men', 'women'])],
            'height' => 'nullable|numeric|between:60,250',
            'weight' => 'nullable|numeric|between:4,350',
            'body_type' => ['nullable', Rule::in(SmartFitService::BODY_TYPES)],
            'preference' => ['nullable', Rule::in(SmartFitService::PREFERENCES)],
            'usual_size' => 'nullable|string|max:20',
            'chest' => 'nullable|numeric|between:35,220',
            'waist' => 'nullable|numeric|between:30,220',
            'hip' => 'nullable|numeric|between:35,230',
            'inseam' => 'nullable|numeric|between:15,115',
            ...($this->route()->getActionMethod() === 'update' ? ['units' => ['nullable', Rule::in(['imperial', 'metric'])], 'consent' => 'accepted'] : []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function body(): array
    {
        return collect($this->validated())->except('consent')
            ->map(fn (mixed $value, string $key): mixed => $value !== null && in_array($key, ['height', 'weight', ...SmartFitService::MEASUREMENTS], true) ? round((float) $value, 2) : $value)
            ->reject(fn (mixed $value): bool => blank($value))->all();
    }
}
