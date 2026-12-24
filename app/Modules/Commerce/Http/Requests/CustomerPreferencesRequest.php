<?php

namespace App\Modules\Commerce\Http\Requests;

use App\Modules\Contacts\Services\ContactConsentService;
use Illuminate\Foundation\Http\FormRequest;

/** What a customer agreed to receive: saved by the customer in their account, or by staff for them. */
class CustomerPreferencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->has('store_customer') || ($this->user()?->can('commerce.customers.manage') ?? false);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return array_fill_keys(ContactConsentService::CHANNELS, ['required', 'boolean']);
    }

    /**
     * @return array<string, bool>
     */
    public function channels(): array
    {
        return array_map(boolval(...), $this->validated());
    }
}
