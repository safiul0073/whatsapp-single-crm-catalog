<?php

namespace App\Modules\Chatbots\Http\Requests\Api\Owner;

use Illuminate\Foundation\Http\FormRequest;

class OwnerChatbotTestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return ['message' => ['required', 'string', 'min:2', 'max:1000']];
    }
}
