<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use App\Modules\Commerce\Storefront\Models\ProductReview;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EngagementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->has('store_workspace');
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'review' => [
                'rating' => 'required|integer|min:1|max:5',
                'body' => 'required|string|max:3000',
                'media' => 'nullable|array|max:5',
                'media.*' => 'file|mimes:jpg,jpeg,png,webp,mp4,mov,webm|max:20480',
                'keep_media' => 'nullable|array|max:5',
                'keep_media.*' => 'string|max:500',
                'fit_feedback' => ['nullable', Rule::in(ProductReview::FIT_FEEDBACK)],
                'fit_size' => 'nullable|string|max:80',
            ],
            'contact' => ['name' => 'required|string|max:150', 'email' => 'required|email|max:255', 'phone' => 'nullable|string|max:50', 'subject' => 'nullable|string|max:200', 'order_ref' => 'nullable|string|max:100', 'message' => 'required|string|max:5000'],
            'newsletter' => ['email' => 'required|email|max:255', 'consent' => 'accepted'],
            default => []
        };
    }

    public function after(): array
    {
        return [function ($validator): void {
            if ($this->route()->getActionMethod() !== 'review') {
                return;
            }
            $files = $this->file('media', []);
            foreach ($files as $i => $file) {
                if (! str_starts_with((string) $file->getMimeType(), 'video/') && $file->getSize() > 5 * 1024 * 1024) {
                    $validator->errors()->add("media.$i", 'Each photo must be 5 MB or smaller.');
                }
            }
            if (count($files) + count((array) $this->input('keep_media', [])) > 5) {
                $validator->errors()->add('media', 'You can attach up to 5 photos or videos.');
            }
        }];
    }
}
