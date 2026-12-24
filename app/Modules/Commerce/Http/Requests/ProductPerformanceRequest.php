<?php

namespace App\Modules\Commerce\Http\Requests;

class ProductPerformanceRequest extends VisitorAnalyticsRequest
{
    public const FILTERS = ['all', 'not_selling', 'low', 'new'];

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [...parent::rules(), 'show' => ['nullable', 'in:'.implode(',', self::FILTERS)]];
    }
}
