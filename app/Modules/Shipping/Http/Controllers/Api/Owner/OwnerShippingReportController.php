<?php

namespace App\Modules\Shipping\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use App\Modules\Shipping\Http\Controllers\User\ReportController;
use App\Modules\Shipping\Http\Requests\ReportRequest;
use App\Modules\Shipping\Services\OwnerShippingPresenter;
use Illuminate\Http\JsonResponse;

class OwnerShippingReportController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(private OwnerShippingPresenter $present) {}

    public function index(ReportRequest $request): JsonResponse
    {
        $page = $this->panelData([ReportController::class, 'index'], ['request' => $request]);
        $totals = fn (array $row, int $precision): array => [
            ...collect($row)->only(['orders', 'shipments', 'percent_of_revenue', 'profit_incomplete'])->all(),
            ...collect($row)->only(['revenue', 'estimated', 'actual', 'difference', 'cost_per_set', 'profit'])->map(fn (?int $minor): ?string => $this->present->minor($minor, $precision))->all(),
        ];

        return response()->json(['data' => [
            'from' => $page['from']->toDateString(),
            'to' => $page['to']->toDateString(),
            'period' => $page['period'],
            'currency' => $page['currency'],
            'mixed_currencies' => $page['rows']->pluck('currency')->push($page['currency'])->unique()->count() > 1,
            'totals' => $totals($page['totals'], $page['precision']),
            'periods' => $page['buckets']->map(fn (array $row): array => ['label' => $row['label'], ...$totals($row, $page['precision'])])->values(),
            'orders' => $page['rows']->map(fn (array $row): array => [
                'id' => $row['order']->id,
                'number' => $row['order']->number,
                'date' => $row['date']->toIso8601String(),
                ...collect($row)->only(['currency', 'shipments', 'sets', 'percent_of_revenue', 'needs_review'])->all(),
                ...collect($row)->only(['revenue', 'estimated', 'approved', 'actual', 'difference', 'cost_per_set', 'product_cost', 'other_costs', 'profit'])
                    ->map(fn (?int $minor): ?string => $this->present->minor($minor, $row['precision']))->all(),
            ])->values(),
            'can_manage_costs' => $page['canManageCosts'],
        ]]);
    }

    public function productCosts(): JsonResponse
    {
        $page = $this->panelData([ReportController::class, 'productCosts']);

        return $this->page($page['variants'], fn (ProductVariant $variant): array => [
            'id' => $variant->id,
            'sku' => $variant->sku,
            'product' => $variant->product?->name,
            'options' => collect($variant->attributes ?? [])->filter(fn ($value): bool => is_scalar($value) && filled($value))->values()->implode(' · '),
            'cost' => $this->present->number($variant->cost_price),
        ], ['currency' => $page['currency']]);
    }

    public function audit(): JsonResponse
    {
        return $this->page($this->panelData([ReportController::class, 'audit'])['entries'], $this->present->auditEntry(...));
    }
}
