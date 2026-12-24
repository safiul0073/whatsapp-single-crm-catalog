<?php

namespace App\Modules\Campaigns\Http\Requests;

use App\Modules\Commerce\Storefront\Models\CustomerBadge;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'channel_account_id' => ['required', 'integer', 'exists:channel_accounts,id'],
            'message_type' => ['required', 'in:custom,template,automation'],
            'message_template_id' => ['nullable', 'integer', 'exists:message_templates,id'],
            'automation_id' => ['nullable', 'integer', 'exists:automations,id'],
            'type' => ['nullable', 'in:broadcast,follow_up,automation'],
            'audience_type' => ['required', 'in:contacts,groups,tags,imported,badges'],
            'audience_ids' => ['nullable', 'array'],
            'audience_ids.*' => ['integer'],
            'message_subject' => ['nullable', 'string', 'max:255'],
            'message_body' => ['nullable', 'string'],
            'variables' => ['nullable', 'array'],
            'settings' => ['nullable', 'array'],
            'settings.crm_create_lead_on_reply' => ['nullable', 'boolean'],
            'settings.commerce' => ['nullable', 'array'],
            'settings.commerce.thumbnail_product_retailer_id' => ['nullable', 'string', 'max:120'],
            'settings.commerce.variant_ids' => ['nullable', 'array', 'max:30'],
            'settings.commerce.variant_ids.*' => ['integer', 'distinct'],
            'schedule' => ['required', 'in:now,later,draft'],
            'send_date' => ['nullable', 'date'],
            'send_time' => ['nullable', 'date_format:H:i'],
            'timezone' => ['nullable', 'timezone'],
            'throttle' => ['nullable', 'integer', 'min:0'],
            'use_ai_copy' => ['nullable', 'boolean'],
        ];
    }

    /**
     * A badge audience needs at least one badge, all from the current store.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->input('audience_type') !== 'badges' || $validator->errors()->has('audience_ids.*')) {
                return;
            }
            $ids = array_values(array_unique(array_map('intval', array_filter((array) $this->input('audience_ids', [])))));
            $workspace = app(WorkspaceResolver::class)->current($this->user())->id;
            $owned = $ids === [] ? 0 : CustomerBadge::query()->where('workspace_id', $workspace)->whereIn('id', $ids)->count();
            if ($ids === [] || $owned !== count($ids)) {
                $validator->errors()->add('audience_ids', __('Choose at least one of your customer badges.'));
            }
        }];
    }
}
