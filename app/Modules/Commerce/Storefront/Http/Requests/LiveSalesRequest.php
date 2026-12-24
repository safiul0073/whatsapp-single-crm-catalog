<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use App\Modules\Commerce\Storefront\Services\LiveSalesAttachmentService;
use Illuminate\Foundation\Http\FormRequest;

class LiveSalesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        $send = str_ends_with($this->path(), 'live-sales/messages');

        return [
            'visitor_key' => ['required', 'uuid'],
            'path' => ['nullable', 'string', 'max:500'],
            'body' => ['nullable', ...($send ? ['required_without:file'] : []), 'string', 'max:2000'],
            ...($send ? LiveSalesAttachmentService::rules() : []),
        ];
    }
}
