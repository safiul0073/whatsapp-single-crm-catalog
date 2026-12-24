<?php

namespace App\Modules\Commerce\Http\Requests;

use App\Modules\Commerce\Models\FollowUpSetting;
use App\Modules\Contacts\Services\ContactConsentService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FollowUpSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.customers.manage') ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
            'task_when_unreachable' => ['required', 'boolean'],
            'first_channel' => ['required', Rule::in(ContactConsentService::CHANNELS)],
            'whatsapp_template_id' => ['nullable', 'integer'],
            'steps' => ['required', 'array:'.implode(',', array_keys(FollowUpSetting::defaults()))],
            'steps.*.mode' => ['required', Rule::in(FollowUpSetting::MODES)],
            'steps.*.subject' => ['required', 'string', 'max:150'],
            // WhatsApp accepts at most 1,024 characters in a template, with the names filled in.
            'steps.*.message' => ['required', 'string', 'max:800'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'steps.*.subject.required' => __('Every step needs a title.'),
            'steps.*.message.required' => __('Every step needs a message.'),
            'steps.*.message.max' => __('Keep each message under 800 characters.'),
        ];
    }
}
