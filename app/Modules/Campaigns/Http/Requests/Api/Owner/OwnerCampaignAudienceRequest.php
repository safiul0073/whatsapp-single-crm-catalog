<?php

namespace App\Modules\Campaigns\Http\Requests\Api\Owner;

use Illuminate\Foundation\Http\FormRequest;

class OwnerCampaignAudienceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'channel_account_id' => ['required', 'integer'],
            'audience_type' => ['required', 'in:contacts,groups,tags,imported,badges'],
            'audience_ids' => ['nullable', 'array'],
            'audience_ids.*' => ['integer'],
        ];
    }
}
