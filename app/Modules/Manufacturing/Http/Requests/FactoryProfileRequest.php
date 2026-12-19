<?php

namespace App\Modules\Manufacturing\Http\Requests;

use App\Modules\Manufacturing\Models\GalleryItem;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class FactoryProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manufacturing.settings.manage');
    }

    /**
     * List fields arrive as one entry per line; title and text rows as "Title | text" lines.
     */
    protected function prepareForValidation(): void
    {
        $lines = fn (mixed $value): array => array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) $value) ?: []), fn (string $line): bool => $line !== ''));
        foreach (ManufacturingSetting::PROFILE_LIST_FIELDS as $key) {
            if (is_string($this->input($key))) {
                $this->merge([$key => $lines($this->input($key))]);
            }
        }
        foreach (ManufacturingSetting::PROFILE_PAIR_FIELDS as $key) {
            if (is_string($this->input($key))) {
                $this->merge([$key => array_map(function (string $line): array {
                    [$title, $text] = array_pad(array_map('trim', explode('|', $line, 2)), 2, '');

                    return ['title' => $title, 'text' => $text];
                }, $lines($this->input($key)))]);
            }
        }
        // Skip people left completely empty, keeping the positions so errors point at the right one.
        if (is_array($this->input('leaders'))) {
            $this->merge(['leaders' => array_filter($this->input('leaders'), fn (mixed $row): bool => ! is_array($row) || array_filter($row) !== [])]);
        }
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'leaders.*.name' => __('leader name'),
            'leaders.*.role' => __('leader position'),
            'leaders.*.message' => __('leader message'),
            'leaders.*.media_id' => __('leader photo'),
        ];
    }

    public function rules(): array
    {
        $ownMedia = fn (): Exists => Rule::exists('media', 'id')->where('uploaded_by', $this->user()?->id);

        return match ($this->route()->getActionMethod()) {
            'updateProfile' => [
                'name' => ['nullable', 'string', 'max:120'],
                'tagline' => ['nullable', 'string', 'max:200'],
                'about' => ['nullable', 'string', 'max:5000'],
                'location' => ['nullable', 'string', 'max:200'],
                'established_year' => ['nullable', 'integer', 'between:1800,'.(int) date('Y')],
                'workers' => ['nullable', 'string', 'max:40'],
                'monthly_capacity' => ['nullable', 'string', 'max:60'],
                'area_sqft' => ['nullable', 'string', 'max:40'],
                'lead_time' => ['nullable', 'string', 'max:60'],
                'business_type' => ['nullable', 'string', 'max:120'],
                'production_lines' => ['nullable', 'string', 'max:60'],
                'sample_time' => ['nullable', 'string', 'max:60'],
                'payment_terms' => ['nullable', 'string', 'max:200'],
                'shipping_terms' => ['nullable', 'string', 'max:200'],
                'address' => ['nullable', 'string', 'max:300'],
                'contact_person' => ['nullable', 'string', 'max:120'],
                'phone' => ['nullable', 'string', 'max:40', 'regex:/^\+?[0-9][0-9\s().-]{4,}$/'],
                'email' => ['nullable', 'email', 'max:160'],
                'working_hours' => ['nullable', 'string', 'max:120'],
                'cover_media_id' => ['nullable', 'integer', $ownMedia()->where('type', 'image')],
                'leaders' => ['nullable', 'array', 'max:'.ManufacturingSetting::MAX_LEADERS],
                'leaders.*' => ['array:media_id,name,role,message'],
                'leaders.*.media_id' => ['nullable', 'integer', $ownMedia()->where('type', 'image')],
                'leaders.*.name' => ['required', 'string', 'max:120'],
                'leaders.*.role' => ['nullable', 'string', 'max:120'],
                'leaders.*.message' => ['nullable', 'string', 'max:3000'],
                'certifications' => ['nullable', 'array', 'max:30'],
                'certifications.*' => ['string', 'max:120'],
                'machines' => ['nullable', 'array', 'max:40'],
                'machines.*' => ['string', 'max:160'],
                'capabilities' => ['nullable', 'array', 'max:40'],
                'capabilities.*' => ['string', 'max:160'],
                'clients' => ['nullable', 'array', 'max:40'],
                'clients.*' => ['string', 'max:120'],
                'highlights' => ['nullable', 'array', 'max:12'],
                'highlights.*.title' => ['required', 'string', 'max:80'],
                'highlights.*.text' => ['nullable', 'string', 'max:300'],
                'export_markets' => ['nullable', 'array', 'max:60'],
                'export_markets.*' => ['string', 'max:80'],
                'sustainability' => ['nullable', 'array', 'max:20'],
                'sustainability.*' => ['string', 'max:200'],
                'quality_steps' => ['nullable', 'array', 'max:12'],
                'quality_steps.*.title' => ['required', 'string', 'max:80'],
                'quality_steps.*.text' => ['nullable', 'string', 'max:300'],
                'milestones' => ['nullable', 'array', 'max:20'],
                'milestones.*.title' => ['required', 'string', 'max:80'],
                'milestones.*.text' => ['nullable', 'string', 'max:300'],
                'faqs' => ['nullable', 'array', 'max:20'],
                'faqs.*.title' => ['required', 'string', 'max:200'],
                'faqs.*.text' => ['required', 'string', 'max:1000'],
            ],
            'storeGalleryItem', 'updateGalleryItem' => [
                'media_id' => [$this->route()->getActionMethod() === 'storeGalleryItem' ? 'required' : 'sometimes', 'integer', $ownMedia()->whereIn('type', ['image', 'video'])],
                'caption' => ['nullable', 'string', 'max:200'],
                'category' => ['required', Rule::in(GalleryItem::CATEGORIES)],
                'product_type_id' => ['nullable', 'integer', Rule::exists('mfg_product_types', 'id')->where('workspace_id', app(WorkspaceResolver::class)->current($this->user())?->id)],
                'active' => ['boolean'],
                'position' => ['nullable', 'integer', 'min:0', 'max:9999'],
            ],
            default => [],
        };
    }
}
