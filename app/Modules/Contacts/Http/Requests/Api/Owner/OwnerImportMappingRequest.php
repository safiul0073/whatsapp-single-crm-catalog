<?php

namespace App\Modules\Contacts\Http\Requests\Api\Owner;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

class OwnerImportMappingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'column_mapping' => ['required', 'array', function (string $attribute, mixed $value, Closure $fail): void {
                if (array_intersect(['phone', 'email'], array_values((array) $value)) === []) {
                    $fail(__('Choose which column holds the phone number or the email.'));
                }
            }],
            'column_mapping.*' => ['nullable', 'string', 'max:255'],
        ];
    }
}
