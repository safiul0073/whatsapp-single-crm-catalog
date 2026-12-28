<?php

namespace App\Modules\Inbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ConversationAutomationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('inbox.reply');
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['automated_reply_enabled' => ['required', 'boolean']];
    }
}
