<?php

namespace App\Modules\Commerce\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class LiveChatCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.live-sales.manage') ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60', function (string $attribute, mixed $value, Closure $fail): void {
                // Slugs identify categories. Bengali and Arabic letters make one too; emoji alone does not.
                if (Str::slug((string) $value) === '') {
                    $fail(__('Use letters or numbers in the category name.'));
                }
            }],
            'on' => ['required', 'boolean'],
        ];
    }
}
