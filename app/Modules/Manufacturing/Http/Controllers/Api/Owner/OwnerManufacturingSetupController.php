<?php

namespace App\Modules\Manufacturing\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Manufacturing\Http\Controllers\User\FactoryController;
use App\Modules\Manufacturing\Http\Controllers\User\ReportController;
use App\Modules\Manufacturing\Http\Controllers\User\SettingsController;
use App\Modules\Manufacturing\Http\Requests\ManufacturingReportRequest;
use App\Modules\Manufacturing\Models\ProductType;
use App\Modules\Manufacturing\Services\OwnerManufacturingPresenter;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Manufacturing reports, settings and the public factory page. */
class OwnerManufacturingSetupController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(private OwnerManufacturingPresenter $present) {}

    public function reports(ManufacturingReportRequest $request): JsonResponse
    {
        $page = $this->panelData([ReportController::class, 'index'], ['request' => $request]);
        $precision = StoreOrderSetting::forWorkspace($this->storeId($request))->precision();
        $sums = fn (array $values): array => collect($values)->map(fn (int $minor, string $currency): array => ['currency' => $currency, 'amount' => $this->present->money($minor, $precision)])->values()->all();

        return response()->json(['data' => [
            'from' => $page['from']->toDateString(),
            'to' => $page['to']->toDateString(),
            'funnel' => [...$page['funnel'], 'by_status' => collect($page['funnel']['by_status'])->map(fn (array $row, string $status): array => ['status' => $status, ...$row])->values()],
            'quotations' => [...$page['quotations'], 'accepted_value' => $sums($page['quotations']['accepted_value'])],
            'merchandisers' => $page['merchandisers']->map(fn (array $row): array => [...$row, 'accepted_value' => $sums($row['accepted_value'])])->values(),
            'delivery' => $page['delivery'],
            'profitability' => $page['profitability']?->map(fn (array $row): array => [
                ...collect($row)->except(['revenue_minor', 'cost_minor', 'margin_minor', 'paid_minor'])->all(),
                'revenue' => $this->present->money($row['revenue_minor'], $precision),
                'cost' => $this->present->money($row['cost_minor'], $precision),
                'margin' => $this->present->money($row['margin_minor'], $precision),
                'paid' => $this->present->money($row['paid_minor'], $precision),
            ])->values(),
            'profit_totals' => $page['profitTotals']?->map(fn (array $row, string $currency): array => [
                'currency' => $currency,
                'revenue' => $this->present->money($row['revenue'], $precision),
                'cost' => $this->present->money($row['cost'], $precision),
                'margin' => $this->present->money($row['costed_revenue'] - $row['cost'], $precision),
                'paid' => $this->present->money($row['paid'], $precision),
                'uncosted' => $row['uncosted'],
            ])->values(),
        ]]);
    }

    public function settings(Request $request): JsonResponse
    {
        $page = $this->panelData([SettingsController::class, 'edit']);
        $settings = $page['settings'];

        return response()->json(['data' => [
            ...$settings->only(['inquiry_prefix', 'quotation_prefix']),
            'enabled' => (bool) $settings->enabled,
            'default_margin_percent' => $this->present->number($settings->default_margin_percent),
            'default_min_qty' => (int) $settings->default_min_qty,
            'quotation_valid_days' => (int) $settings->quotation_valid_days,
            'advance_percent' => (int) data_get($settings->options, 'advance_percent', 50),
            'whatsapp_notifications' => (bool) data_get($settings->options, 'whatsapp_notifications', true),
            ...collect($page['options'])->only(['fabrics', 'sizes', 'customizations'])->all(),
            'gsm_options' => $page['options']['gsm'],
            'customization_types' => $page['customizationTypes'],
            'product_types' => $page['productTypes']->map(fn (ProductType $type): array => $type->only(['id', 'name', 'description', 'image', 'min_qty', 'fabrics', 'gsm_options', 'active', 'position']))->values(),
            'has_banner' => $page['hasBanner'],
            'has_home_page' => $page['hasHomePage'],
            'has_menu_link' => $page['hasMenuLink'],
            'can_add_banner' => $request->user()->can('commerce.storefront.pages'),
            'can_add_menu_link' => $request->user()->can('commerce.storefront.marketing'),
        ]]);
    }

    public function factory(): JsonResponse
    {
        $page = $this->panelData([FactoryController::class, 'edit']);

        return response()->json(['data' => [
            'enabled' => (bool) $page['settings']->enabled,
            'profile' => $page['profile'],
            'gallery' => $page['gallery']->map($this->present->galleryItem(...))->values(),
            'product_types' => $page['productTypes']->map(fn (ProductType $type): array => $type->only(['id', 'name']))->values(),
            'categories' => $page['categories'],
        ]]);
    }
}
