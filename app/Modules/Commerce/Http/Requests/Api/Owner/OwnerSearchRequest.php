<?php

namespace App\Modules\Commerce\Http\Requests\Api\Owner;

use Illuminate\Foundation\Http\FormRequest;

class OwnerSearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['q' => ['required', 'string', 'min:2', 'max:100']];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['q' => $this->string('q')->trim()->toString()]);
    }
}
