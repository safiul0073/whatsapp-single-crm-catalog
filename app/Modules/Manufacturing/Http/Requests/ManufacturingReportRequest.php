<?php

namespace App\Modules\Manufacturing\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class ManufacturingReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manufacturing.reports.view');
    }

    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /**
     * The chosen range, defaulting to the last 30 days, capped at two years.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function range(): array
    {
        $to = $this->filled('to') ? CarbonImmutable::createFromFormat('Y-m-d', (string) $this->input('to'))->endOfDay() : CarbonImmutable::now()->endOfDay();
        $from = $this->filled('from') ? CarbonImmutable::createFromFormat('Y-m-d', (string) $this->input('from'))->startOfDay() : $to->subDays(29)->startOfDay();

        return [$from->max($to->subYears(2)->startOfDay()), $to];
    }
}
