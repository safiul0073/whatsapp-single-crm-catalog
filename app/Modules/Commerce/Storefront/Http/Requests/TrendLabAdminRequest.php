<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use App\Modules\Commerce\Storefront\Models\TrendIdea;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TrendLabAdminRequest extends FormRequest
{
    /** Lists on the overview: waiting for approval, live, taken down. */
    public const LISTS = [TrendIdea::PENDING, TrendIdea::PUBLISHED, TrendIdea::HIDDEN];

    public function authorize(): bool
    {
        return $this->user()?->can($this->isMethod('GET') ? 'commerce.trend-lab.view' : 'commerce.trend-lab.manage') ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $details = [
            ...TrendLabRequest::detailRules(),
            'pieces_per_set' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ];

        return match ($this->route()->getActionMethod()) {
            'index' => [
                'list' => ['nullable', Rule::in(self::LISTS)],
                'stage' => ['nullable', Rule::in(TrendIdea::STAGES)],
                'page' => ['nullable', 'integer', 'min:1'],
            ],
            'settings' => ['enabled' => ['required', 'boolean']],
            'store' => $details,
            'update' => [
                ...$details,
                // An idea can be older than the season it was meant for.
                'season_year' => ['nullable', 'integer', 'min:2020', 'max:'.(now()->year + 3)],
                'product' => ['nullable', 'string', 'max:500'],
                'keep_photos' => ['nullable', 'array'],
                'keep_photos.*' => ['string', 'max:255'],
            ],
            'status' => ['status' => ['required', Rule::in([TrendIdea::PUBLISHED, TrendIdea::HIDDEN])]],
            'advance' => [
                'stage' => ['required', Rule::in(TrendIdea::STAGES)],
                'message' => ['nullable', 'string', 'max:500'],
                'notify' => ['required', 'boolean'],
            ],
            default => [],
        };
    }
}
