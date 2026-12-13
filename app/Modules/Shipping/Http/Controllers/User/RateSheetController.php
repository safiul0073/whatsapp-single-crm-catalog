<?php

namespace App\Modules\Shipping\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Shipping\Http\Requests\RateSheetImportRequest;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Services\RateSheetImportService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Upload of customer shipping rate sheets (for example the DHL price list) into the zone rates.
 */
class RateSheetController extends Controller
{
    public function __construct(private WorkspaceResolver $workspaces) {}

    public function create(Request $request): View
    {
        $workspaceId = $this->workspace($request);

        return view('shipping::user.rate-sheets.create', [
            'methods' => ShippingMethod::query()->where('workspace_id', $workspaceId)->where('is_active', true)->orderBy('name')->get(),
            'currency' => StoreOrderSetting::forWorkspace($workspaceId)->currency,
            'sampleRates' => ShippingRate::query()->where('workspace_id', $workspaceId)->where('is_sample', true)->count(),
            'realRates' => ShippingRate::query()->where('workspace_id', $workspaceId)->where('is_sample', false)->count(),
        ]);
    }

    public function store(RateSheetImportRequest $request, RateSheetImportService $importer): RedirectResponse
    {
        $workspaceId = $this->workspace($request);
        $method = ShippingMethod::query()->where('workspace_id', $workspaceId)->findOrFail($request->integer('shipping_method_id'));
        $file = $request->file('file');
        $stored = $file->storeAs('shipping-rate-sheets/'.$workspaceId, uniqid('sheet_', true).'.'.strtolower($file->getClientOriginalExtension()), 'local');
        try {
            $result = $importer->import($workspaceId, Storage::disk('local')->path($stored), $method->id, $request->validated('currency'), $request->boolean('is_sample'));
        } finally {
            Storage::disk('local')->delete($stored);
        }

        $message = __(':imported rate row(s) imported into :zones zone(s), :skipped skipped.', ['imported' => $result['imported'], 'zones' => $result['zones'], 'skipped' => $result['skipped']]);
        if ($result['unmatched'] !== []) {
            $message .= ' '.__('Not matched to a zone: :list.', ['list' => implode(', ', array_slice($result['unmatched'], 0, 20))]);
        }

        return redirect()->route('user.shipping.rate-sheets.create')->with('success', $message);
    }

    public function template(Request $request): StreamedResponse
    {
        $this->workspace($request);

        return response()->streamDownload(function (): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, RateSheetImportService::TEMPLATE_HEADERS);
            foreach ([['US', '', '0', '0.5', '28.00', '0'], ['US', '', '0.5', '1', '34.00', '0'], ['US', '', '1', '10', '34.00', '9.50'], ['', 'Europe', '0', '0.5', '24.00', '0']] as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, 'shipping-rate-sheet-template.csv', ['Content-Type' => 'text/csv']);
    }

    public function destroySamples(Request $request): RedirectResponse
    {
        $removed = ShippingRate::query()->where('workspace_id', $this->workspace($request))->where('is_sample', true)->delete();

        return redirect()->route('user.shipping.rate-sheets.create')->with('success', __(':count sample rate(s) removed.', ['count' => $removed]));
    }

    private function workspace(Request $request): int
    {
        return $this->workspaces->current($request->user())->id;
    }
}
