<?php

namespace App\Modules\Commerce\Http\Requests;

use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReceiverEntryAssignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.orders.payments.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'receiver_id' => ['required', 'integer', Rule::exists('commerce_payment_receivers', 'id')->where('workspace_id', app(WorkspaceResolver::class)->current($this->user())->id)],
            'redirect_to' => ['nullable', 'string', 'in:order'],
        ];
    }

    public function messages(): array
    {
        return ['receiver_id.required' => 'Choose a receiver.', 'receiver_id.exists' => 'Choose a receiver from this store.'];
    }
}
