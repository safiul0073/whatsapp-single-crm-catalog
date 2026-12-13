<?php

namespace App\Modules\Shipping\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RateSheetImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'shipping_method_id' => ['required', 'integer', 'min:1'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'is_sample' => ['nullable', 'boolean'],
            'file' => ['required', 'file', 'max:10240', 'mimes:xlsx,xls,csv,txt', 'extensions:xlsx,xls,csv'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['file.mimes' => __('Upload an Excel or CSV rate sheet.'), 'file.extensions' => __('Upload an Excel or CSV rate sheet.')];
    }
}
