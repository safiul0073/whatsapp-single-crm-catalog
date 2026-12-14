<?php

namespace App\Modules\Commerce\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TransitionOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.orders.update') ?? false;
    }

    public function rules(): array
    {
        return ['status' => ['required', 'in:requested,needs_details,quoted,awaiting_payment,payment_declined,paid,processing,packed,shipped,completed,cancelled'], 'carrier' => ['nullable', 'string', 'max:150'], 'tracking_number' => ['nullable', 'string', 'max:150'], 'tracking_url' => ['nullable', 'url:https', 'max:2048'], 'proof_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'], 'cancel_kind' => ['nullable', 'in:payment_not_received'], 'cancel_reason' => ['required_if:cancel_kind,payment_not_received', 'nullable', 'string', 'max:1000'], 'cancel_proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'proof_image.mimes' => __('The courier file must be a JPG, PNG or WebP image, or a PDF.'),
            'proof_image.max' => __('The courier file may not be larger than 5 MB.'),
            'cancel_reason.required_if' => __('Tell the customer why the order is cancelled.'),
            'cancel_proof.mimes' => __('The proof must be a JPG, PNG or WebP image, or a PDF.'),
            'cancel_proof.max' => __('The proof may not be larger than 5 MB.'),
        ];
    }
}
