<?php

namespace App\Modules\Chatbots\Http\Requests\Api\Owner;

use App\Modules\KnowledgeBases\Models\KnowledgeBase;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OwnerChatbotPersonaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:255'],
            'knowledge_bases' => ['nullable', 'array'],
            'knowledge_bases.*' => ['integer', Rule::exists(KnowledgeBase::class, 'id')->where('workspace_id', $this->attributes->get('mobile_workspace_id'))],
            'greeting' => ['nullable', 'string', 'max:500'],
            'instruction' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
