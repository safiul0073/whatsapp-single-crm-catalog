<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use App\Modules\Commerce\Models\StoreOrderSetting;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class SmartBoxSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
            'headline' => ['nullable', 'string', 'max:120'],
            'subline' => ['nullable', 'string', 'max:160'],
            'messages' => ['nullable', 'string', 'max:2000'],
            'video_url' => ['nullable', 'url:https', 'max:500', function (string $attribute, mixed $value, Closure $fail): void {
                if (StoreOrderSetting::videoEmbedUrl($value) === null) {
                    $fail(__('Use a link to one YouTube or Vimeo video.'));
                }
            }],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['messages.max' => 'Keep the promotional messages under 2000 characters in total.'];
    }
}
