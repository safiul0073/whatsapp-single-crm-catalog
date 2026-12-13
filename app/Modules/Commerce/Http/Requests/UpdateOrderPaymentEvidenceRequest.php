<?php

namespace App\Modules\Commerce\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateOrderPaymentEvidenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.orders.payments.manage') ?? false;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'payment_method_id' => ['nullable', 'string', 'max:60'],
            'transaction_id' => ['nullable', 'string', 'max:150'],
            'amount' => ['nullable', 'string', 'regex:/^\d{1,10}(\.\d{1,3})?$/'],
            'note' => ['nullable', 'string', 'max:2000'],
            'replace_receipts' => ['nullable', 'boolean'],
            'receipts' => ['nullable', 'array', 'max:5'],
            'receipts.*' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png', 'max:4096'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'receipts.max' => __('Upload up to 5 payment screenshots.'),
            'receipts.*.max' => __('Each payment screenshot must be 4 MB or smaller.'),
            'receipts.*.mimes' => __('Payment screenshots must be JPG or PNG images.'),
        ];
    }
}
