<?php

namespace App\Modules\Manufacturing\Http\Requests;

use App\Modules\Manufacturing\Models\InquiryFile;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\Manufacturing\Models\Payment;
use App\Modules\Manufacturing\Services\InquiryFileService;
use App\Modules\Manufacturing\Services\MediaService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorefrontInquiryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->has('store_customer');
    }

    /**
     * Multipart forms send nested data as JSON strings; decode them before validating.
     */
    protected function prepareForValidation(): void
    {
        foreach (['size_breakdown', 'customization'] as $key) {
            if (is_string($this->input($key))) {
                $this->merge([$key => json_decode((string) $this->input($key), true) ?: []]);
            }
        }
    }

    public function rules(): array
    {
        $file = ['file', 'max:'.InquiryFileService::MAX_KILOBYTES, 'extensions:'.implode(',', InquiryFileService::EXTENSIONS)];
        $fileRules = [];
        foreach (InquiryFile::KINDS as $kind) {
            $fileRules["files.{$kind}"] = ['sometimes', 'array', 'max:'.InquiryFileService::MAX_FILES];
            $fileRules["files.{$kind}.*"] = $file;
        }

        return match ($this->route()->getActionMethod()) {
            'store' => [
                'product_type_id' => ['nullable', 'integer'],
                'product_name' => ['required_without:product_type_id', 'nullable', 'string', 'max:160'],
                'fabric' => ['nullable', 'string', 'max:120'],
                'gsm' => ['nullable', 'integer', 'between:60,800'],
                'size_breakdown' => ['required', 'array', 'min:1', 'max:200'],
                'size_breakdown.*.color' => ['nullable', 'string', 'max:60'],
                'size_breakdown.*.size' => ['required', 'string', 'max:20'],
                'size_breakdown.*.qty' => ['required', 'integer', 'min:0', 'max:1000000'],
                'customization' => ['nullable', 'array', 'max:20'],
                'customization.*.type' => ['required', Rule::in(ManufacturingSetting::DEFAULT_OPTIONS['customizations'])],
                'customization.*.placement' => ['nullable', 'string', 'max:120'],
                'customization.*.notes' => ['nullable', 'string', 'max:1000'],
                'target_price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
                'required_by' => ['nullable', 'date', 'after:today'],
                'delivery_destination' => ['nullable', 'string', 'max:500'],
                'notes' => ['nullable', 'string', 'max:5000'],
                'files' => ['sometimes', 'array'],
                ...$fileRules,
            ],
            'upload' => ['files' => ['required', 'array'], ...$fileRules],
            'respond' => [
                'response' => ['required', Rule::in(['accept', 'reject', 'revision'])],
                'note' => ['nullable', 'required_if:response,revision', 'string', 'max:2000'],
            ],
            'requestSample' => ['notes' => ['nullable', 'string', 'max:2000']],
            'respondSample' => [
                'decision' => ['required', Rule::in(['approve', 'changes'])],
                'feedback' => ['nullable', 'required_if:decision,changes', 'string', 'max:2000'],
            ],
            'submitPayment' => [
                'request_id' => ['nullable', 'integer'],
                'purpose' => ['required_without:request_id', Rule::in(Payment::PURPOSES)],
                'amount' => ['required_without:request_id', 'numeric', 'gt:0', 'max:999999999'],
                'method' => ['required', 'string', 'max:80'],
                'reference' => ['nullable', 'string', 'max:120'],
                'note' => ['nullable', 'string', 'max:1000'],
                'proof' => ['required', 'file', 'max:'.MediaService::FILE_KILOBYTES, 'extensions:'.implode(',', MediaService::PROOF_EXTENSIONS)],
            ],
            'postMessage' => [
                'body' => ['nullable', 'string', 'max:5000'],
                'attachments' => ['nullable', 'array', 'max:10'],
                'attachments.*' => MediaService::fileRules(false),
            ],
            'uploadPo' => [
                'po_number' => ['nullable', 'string', 'max:80'],
                'file' => ['nullable', 'file', 'max:'.MediaService::FILE_KILOBYTES, 'extensions:pdf,jpg,jpeg,png,xlsx,xls,docx'],
            ],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            'note.required_if' => __('Tell us what you would like changed.'),
            'feedback.required_if' => __('Tell us what to change on the sample.'),
            'proof.required' => __('Upload a screenshot or receipt of your payment.'),
            'size_breakdown.required' => __('Add at least one size and quantity.'),
        ];
    }
}
