<?php

namespace App\Modules\Commerce\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateShipmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.orders.update') ?? false;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'carrier' => ['nullable', 'string', 'max:150'],
            'tracking_number' => ['required', 'string', 'max:150'],
            'tracking_url' => ['nullable', 'url:https', 'max:2048'],
            'proof_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'remove_proof_image' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'proof_image.mimes' => __('The courier file must be a JPG, PNG or WebP image, or a PDF.'),
            'proof_image.max' => __('The courier file may not be larger than 5 MB.'),
        ];
    }
}
