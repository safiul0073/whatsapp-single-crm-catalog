<?php

namespace App\Modules\Commerce\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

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
            // Slugs identify categories, so a name needs at least one letter or digit.
            'name' => ['required', 'string', 'max:60', 'regex:/[A-Za-z0-9]/'],
            'on' => ['required', 'boolean'],
        ];
    }
}
