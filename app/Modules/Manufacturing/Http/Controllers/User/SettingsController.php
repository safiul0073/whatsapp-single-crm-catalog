<?php

namespace App\Modules\Manufacturing\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Models\StorefrontPage;
use App\Modules\Commerce\Storefront\Services\CmsService;
use App\Modules\Manufacturing\Http\Requests\ManufacturingSettingsRequest;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\Manufacturing\Models\ProductType;
use App\Modules\Manufacturing\Services\ManufacturingRoleService;
use App\Modules\Manufacturing\Services\ManufacturingStorefrontService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function __construct(private WorkspaceResolver $workspaces, private ManufacturingRoleService $roles, private ManufacturingStorefrontService $storefront) {}

    public function edit(Request $request): View
    {
        $workspace = $this->workspace($request);
        $settings = ManufacturingSetting::forWorkspace($workspace->id);
        $home = StorefrontPage::query()->where('workspace_id', $workspace->id)->where('slug', 'home')->first();

        return view('manufacturing::user.settings', [
            'settings' => $settings,
            'options' => $settings->resolvedOptions(),
            'productTypes' => ProductType::query()->where('workspace_id', $workspace->id)->orderBy('position')->orderBy('id')->get(),
            'customizationTypes' => ManufacturingSetting::DEFAULT_OPTIONS['customizations'],
            'hasBanner' => $home ? $this->storefront->hasBanner($home) : false,
            'hasHomePage' => (bool) $home,
            'hasMenuLink' => $this->storefront->hasMenuLink($workspace->id),
        ]);
    }

    public function update(ManufacturingSettingsRequest $request): RedirectResponse
    {
        $workspace = $this->workspace($request);
        $settings = ManufacturingSetting::forWorkspace($workspace->id);
        $data = $request->validated();
        $turningOn = ! $settings->enabled && $request->boolean('enabled');
        $settings->update([
            'enabled' => $request->boolean('enabled'),
            'inquiry_prefix' => $data['inquiry_prefix'],
            'quotation_prefix' => $data['quotation_prefix'],
            'default_margin_percent' => $data['default_margin_percent'],
            'default_min_qty' => $data['default_min_qty'],
            'quotation_valid_days' => $data['quotation_valid_days'],
            'options' => [
                'fabrics' => $data['fabrics'] ?? [],
                'gsm' => array_map('intval', $data['gsm_options'] ?? []),
                'sizes' => $data['sizes'] ?? [],
                'customizations' => $data['customizations'] ?? [],
                'advance_percent' => (int) $data['advance_percent'],
                'whatsapp_notifications' => $request->boolean('whatsapp_notifications', true),
            ],
        ]);
        $created = $turningOn ? $this->roles->seed($workspace) : 0;
        CmsService::forgetSettingsCache($workspace->id);
        RevalidateStorefront::dispatch($workspace->id, ['all']);

        return back()->with('success', $created > 0 ? __('Settings saved. Merchandiser and Manufacturing Manager roles were added to your team.') : __('Settings saved.'));
    }

    public function storeProductType(ManufacturingSettingsRequest $request): RedirectResponse
    {
        $workspaceId = $this->workspace($request)->id;
        ProductType::query()->create([...$this->productTypeData($request), 'workspace_id' => $workspaceId]);
        RevalidateStorefront::dispatch($workspaceId, ['all']);

        return back()->with('success', __('Product type added.'));
    }

    public function updateProductType(ManufacturingSettingsRequest $request, ProductType $productType): RedirectResponse
    {
        abort_unless($productType->workspace_id === $this->workspace($request)->id, 404);
        $productType->update($this->productTypeData($request));
        RevalidateStorefront::dispatch($productType->workspace_id, ['all']);

        return back()->with('success', __('Product type updated.'));
    }

    public function destroyProductType(Request $request, ProductType $productType): RedirectResponse
    {
        abort_unless($request->user()->can('manufacturing.settings.manage') && $productType->workspace_id === $this->workspace($request)->id, 404);
        $productType->delete();
        RevalidateStorefront::dispatch($productType->workspace_id, ['all']);

        return back()->with('success', __('Product type removed.'));
    }

    public function addBanner(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('manufacturing.settings.manage') && $request->user()->can('commerce.storefront.pages'), 403);

        return back()->with('success', $this->storefront->addHomeBanner($this->workspace($request)->id) ? __('Banner added to your home page.') : __('Your home page already has the banner.'));
    }

    public function addMenuLink(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('manufacturing.settings.manage') && $request->user()->can('commerce.storefront.marketing'), 403);

        return back()->with('success', $this->storefront->addMenuLink($this->workspace($request)->id) ? __('Menu link added.') : __('Your menus already link to custom manufacturing.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function productTypeData(ManufacturingSettingsRequest $request): array
    {
        $data = $request->validated();

        return [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'image' => $data['image'] ?? null,
            'min_qty' => $data['min_qty'],
            'fabrics' => $data['fabrics'] ?? [],
            'gsm_options' => array_map('intval', $data['gsm_options'] ?? []),
            'active' => $request->boolean('active'),
            'position' => $data['position'] ?? 0,
        ];
    }

    private function workspace(Request $request): Workspace
    {
        $workspace = $this->workspaces->current($request->user());
        abort_unless($workspace, 404);

        return $workspace;
    }
}
