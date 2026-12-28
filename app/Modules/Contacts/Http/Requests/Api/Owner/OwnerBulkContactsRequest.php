<?php

namespace App\Modules\Contacts\Http\Requests\Api\Owner;

use Illuminate\Foundation\Http\FormRequest;

class OwnerBulkContactsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
            'tag_id' => [$this->routeIs('*.bulk.tag') ? 'required' : 'exclude', 'integer'],
            'group_id' => [$this->routeIs('*.bulk.group') ? 'required' : 'exclude', 'integer'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'ids.required' => __('Choose at least one contact.'),
            'tag_id.required' => __('Choose a tag.'),
            'group_id.required' => __('Choose a group.'),
        ];
    }
}
