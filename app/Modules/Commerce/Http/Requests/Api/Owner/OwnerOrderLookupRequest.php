<?php

namespace App\Modules\Commerce\Http\Requests\Api\Owner;

use Illuminate\Foundation\Http\FormRequest;

/** Search box inside the order form: finds products or saved contacts. */
class OwnerOrderLookupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canAny(['commerce.orders.create', 'commerce.orders.update']) ?? false;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1', 'max:500']];
    }

    public function like(): ?string
    {
        $search = trim((string) $this->validated('q'));

        return $search === '' ? null : '%'.addcslashes($search, '\\%_').'%';
    }
}
