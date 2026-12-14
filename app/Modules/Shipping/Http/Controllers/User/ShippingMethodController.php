<?php

namespace App\Modules\Shipping\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Shipping\Http\Requests\ShippingMethodRequest;
use App\Modules\Shipping\Models\CarrierAccount;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Services\Carriers\UpsRateClient;
use App\Modules\Shipping\Services\Rates\UpsZoneRateSync;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ShippingMethodController extends Controller
{
    public function index(Request $request): View
    {
        $workspaceId = app(WorkspaceResolver::class)->current($request->user())->id;

        $methods = ShippingMethod::query()
            ->with('liveCarrierAccount:id,name')
            ->withCount('rates')
            ->where('workspace_id', $workspaceId)
            ->orderBy('name')
            ->get();

        return view('shipping::user.methods.index', ['methods' => $methods, 'upsServices' => UpsRateClient::SERVICES]);
    }

    public function create(Request $request): View
    {
        return view('shipping::user.methods.create', $this->liveOptions($request));
    }

    public function store(ShippingMethodRequest $request): RedirectResponse
    {
        $workspaceId = app(WorkspaceResolver::class)->current($request->user())->id;

        ShippingMethod::query()->create([
            'workspace_id' => $workspaceId,
            'code' => str($request->input('name'))->slug(),
            'type' => 'manual',
            ...$request->methodData(),
        ]);

        return redirect()->route('user.shipping.methods.index')->with('success', __('Shipping method created.'));
    }

    public function edit(Request $request, ShippingMethod $method): View
    {
        $workspaceId = app(WorkspaceResolver::class)->current($request->user())->id;
        abort_if($method->workspace_id !== $workspaceId, 403);

        return view('shipping::user.methods.edit', ['method' => $method, ...$this->liveOptions($request)]);
    }

    public function update(ShippingMethodRequest $request, ShippingMethod $method): RedirectResponse
    {
        $workspaceId = app(WorkspaceResolver::class)->current($request->user())->id;
        abort_if($method->workspace_id !== $workspaceId, 403);

        $method->update($request->methodData());

        return redirect()->route('user.shipping.methods.index')->with('success', __('Shipping method updated.'));
    }

    public function destroy(Request $request, ShippingMethod $method): RedirectResponse
    {
        $workspaceId = app(WorkspaceResolver::class)->current($request->user())->id;
        abort_if($method->workspace_id !== $workspaceId, 403);

        $method->delete();

        return redirect()->route('user.shipping.methods.index')->with('success', __('Shipping method deleted.'));
    }

    public function syncLive(Request $request, ShippingMethod $method, UpsZoneRateSync $sync): RedirectResponse
    {
        $workspaceId = app(WorkspaceResolver::class)->current($request->user())->id;
        abort_if($method->workspace_id !== $workspaceId || ! $method->isLive(), 403);

        $result = $sync->syncMethod($method->load('liveCarrierAccount'));
        $method->refresh();

        return back()->with($method->live_sync_error ? 'error' : 'success', $method->live_sync_error
            ? __('UPS sync finished with problems: :error', ['error' => $method->live_sync_error])
            : __(':count UPS rate(s) updated.', ['count' => $result['updated']]));
    }

    /**
     * @return array{upsAccounts: Collection<int, CarrierAccount>, upsServices: array<string, string>}
     */
    private function liveOptions(Request $request): array
    {
        $workspaceId = app(WorkspaceResolver::class)->current($request->user())->id;

        return [
            'upsAccounts' => CarrierAccount::query()->where('workspace_id', $workspaceId)->where('carrier', 'ups')->orderBy('name')->get(['id', 'name', 'environment']),
            'upsServices' => UpsRateClient::SERVICES,
        ];
    }
}
