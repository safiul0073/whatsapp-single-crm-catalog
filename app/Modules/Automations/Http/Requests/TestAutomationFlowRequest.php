<?php

namespace App\Modules\Automations\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TestAutomationFlowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'nodes' => ['required', 'array', 'min:1'],
            'edges' => ['nullable', 'array'],
            'message' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
