<?php

namespace App\Modules\Commerce\Http\Requests;

use App\Modules\Commerce\Storefront\Services\LiveSalesAttachmentService;
use Illuminate\Foundation\Http\FormRequest;

class LiveSalesMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.live-sales.manage') ?? false;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'body' => ['nullable', 'required_without:file', 'string', 'max:2000'],
            ...LiveSalesAttachmentService::rules(),
        ];
    }
}
