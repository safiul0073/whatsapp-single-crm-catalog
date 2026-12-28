<?php

namespace App\Modules\MessageTemplates\Http\Requests\Api\Owner;

use Illuminate\Foundation\Http\FormRequest;

class OwnerGenerateTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'provider' => ['required', 'in:whatsapp,telegram'],
            'language' => ['nullable', 'string', 'max:16'],
            'category' => ['nullable', 'in:marketing,utility,authentication'],
            'prompt' => ['required', 'string', 'max:1000'],
        ];
    }
}
