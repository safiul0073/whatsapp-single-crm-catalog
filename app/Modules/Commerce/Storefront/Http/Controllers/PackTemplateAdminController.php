<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Storefront\Http\Requests\PackTemplateRequest;
use App\Modules\Commerce\Storefront\Http\Requests\SmartBoxSettingsRequest;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Models\PackTemplate;
use App\Modules\Commerce\Storefront\Services\SmartBoxJourneyService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Shipping\Models\ShippingZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Custom order boxes: weight-capacity templates customers fill with any retail products.
 */
class PackTemplateAdminController extends Controller
{
    public function __construct(private WorkspaceResolver $workspaces, private SmartBoxJourneyService $smartBox) {}

    public function index(Request $r): View
    {
        $w = $this->workspace($r);
        $workspace = $this->workspaces->current($r->user());

        return view('commerce::user.pack-templates', [
            'templates' => PackTemplate::query()->where('workspace_id', $w)->orderByRaw('max_weight_kg IS NULL')->orderBy('max_weight_kg')->orderBy('position')->get(),
            'retailProducts' => Product::query()->where('workspace_id', $w)->where('status', 'active')->whereIn('selling_mode', ['retail', 'both'])->count(),
            'retailCopies' => Product::query()->where('workspace_id', $w)->whereNotNull('retail_source_product_id')->count(),
            'smartbox' => SmartBoxJourneyService::settings($workspace),
            'shippingGaps' => $this->smartBox->shippingGaps($workspace),
            'shippingZones' => ShippingZone::query()->where('workspace_id', $w)->where('is_active', true)->whereHas('countries')->exists(),
        ]);
    }

    public function create(Request $r): View
    {
        $this->workspace($r);

        return view('commerce::user.pack-template-form', ['template' => null]);
    }

    public function edit(Request $r, int $id): View
    {
        $template = PackTemplate::query()->where('workspace_id', $this->workspace($r))->findOrFail($id);

        return view('commerce::user.pack-template-form', ['template' => $template]);
    }

    public function save(PackTemplateRequest $r, ?int $id = null): RedirectResponse
    {
        $w = $this->workspace($r);
        $template = $id ? PackTemplate::query()->where('workspace_id', $w)->findOrFail($id) : new PackTemplate(['workspace_id' => $w]);
        $template->fill($r->validated())->save();

        return redirect()->route('user.commerce.pack-templates.index')->with('success', $id ? __('Box updated.') : __('Box created.'));
    }

    /**
     * SmartBox bar copy on Open Deals: headline, subline, promotional messages (one per line) and the how-it-works video.
     */
    public function saveSmartBox(SmartBoxSettingsRequest $r): RedirectResponse
    {
        $this->workspace($r);
        $workspace = $this->workspaces->current($r->user());
        $settings = $workspace->settings ?? [];
        $settings['commerce']['smartbox'] = [
            'enabled' => $r->boolean('enabled'),
            'headline' => trim((string) $r->validated('headline')),
            'subline' => trim((string) $r->validated('subline')),
            'messages' => array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $r->validated('messages')) ?: []))),
            'video_url' => trim((string) $r->validated('video_url')),
        ];
        $workspace->forceFill(['settings' => $settings])->save();
        RevalidateStorefront::dispatch($workspace->id, ['pack-templates']);

        return redirect()->route('user.commerce.pack-templates.index')->with('success', __('SmartBox settings saved.'));
    }

    public function destroy(Request $r, int $id): RedirectResponse
    {
        PackTemplate::query()->where('workspace_id', $this->workspace($r))->findOrFail($id)->delete();

        return redirect()->route('user.commerce.pack-templates.index')->with('success', __('Box deleted.'));
    }

    private function workspace(Request $r): int
    {
        $w = $this->workspaces->current($r->user())->id;
        abort_unless(StoreFeatures::retailEnabled($w), 404);

        return $w;
    }
}
