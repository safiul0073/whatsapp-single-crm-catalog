<?php

namespace App\Modules\Commerce\Http\Requests;

use App\Modules\Commerce\Services\CustomerRetentionService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CustomerRetentionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can($this->isMethod('GET') ? 'commerce.customers.view' : 'commerce.customers.manage') ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'list' => [$this->isMethod('GET') ? 'nullable' : 'required', Rule::in(array_keys(CustomerRetentionService::lists()))],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function listKey(): string
    {
        return $this->validated('list') ?: 'quiet_30';
    }
}
