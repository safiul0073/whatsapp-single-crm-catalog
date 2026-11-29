<?php

namespace App\Modules\Commerce\Http\Requests;

use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class PaymentReceiverRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.orders.payments.manage') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['username' => strtolower(trim((string) $this->input('username'))), 'active' => $this->boolean('active')]);
    }

    public function rules(): array
    {
        $workspaceId = app(WorkspaceResolver::class)->current($this->user())->id;
        $receiver = $this->route('receiver');

        return [
            'name' => ['required', 'string', 'max:120'],
            'username' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9._-]+$/', Rule::unique('commerce_payment_receivers', 'username')->where('workspace_id', $workspaceId)->ignore($receiver)],
            'phone' => ['nullable', 'string', 'max:40'],
            'password' => [$receiver ? 'nullable' : 'required', 'string', Password::min(8), 'max:100'],
            'active' => ['boolean'],
        ];
    }

    public function messages(): array
    {
        return ['username.regex' => 'Use only lowercase letters, numbers, dots, dashes or underscores.', 'username.unique' => 'Another receiver already uses this username.'];
    }
}
