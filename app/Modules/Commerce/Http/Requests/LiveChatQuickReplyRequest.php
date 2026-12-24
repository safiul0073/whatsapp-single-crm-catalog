<?php

namespace App\Modules\Commerce\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LiveChatQuickReplyRequest extends FormRequest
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
            'title' => ['required', 'string', 'max:80'],
            'body' => ['required', 'string', 'max:2000'],
        ];
    }
}
