<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Storefront\Http\Requests\CustomerBadgeAdminRequest;
use App\Modules\Commerce\Storefront\Jobs\RefreshCustomerBadges;
use App\Modules\Commerce\Storefront\Models\CustomerBadge;
use App\Modules\Commerce\Storefront\Services\CustomerBadgeService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CustomerBadgeAdminController extends Controller
{
    public function __construct(private WorkspaceResolver $workspaces, private CustomerBadgeService $badges) {}

    private function workspace(Request $r): int
    {
        return $this->workspaces->current($r->user())->id;
    }

    public function index(Request $r): View
    {
        $w = $this->workspace($r);
        $badges = $this->badges->withHolders($w);
        $editing = $r->filled('edit') ? $badges->firstWhere('id', $r->integer('edit')) : null;

        return view('commerce::user.customer-badges', [
            'badges' => $badges,
            'editing' => $editing,
            'icons' => CustomerBadge::ICONS,
            'nextIcon' => $this->badges->unusedIcon($badges),
            'nextRank' => ((int) $badges->max('rank')) + 1,
            'currency' => StoreOrderSetting::forWorkspace($w)->currency,
            'canMessage' => $r->user()->can('campaigns.create'),
        ]);
    }

    public function save(CustomerBadgeAdminRequest $r, ?int $id = null): RedirectResponse
    {
        $w = $this->workspace($r);
        $badge = $id ? CustomerBadge::query()->where('workspace_id', $w)->findOrFail($id) : new CustomerBadge(['workspace_id' => $w]);
        $badge->fill($r->validated())->save();
        RefreshCustomerBadges::forWorkspace($w);

        return redirect()->route('user.commerce.badges.index')->with('success', __('Badge saved. Customers are being moved to the badges they have earned.'));
    }

    public function toggle(Request $r, int $id): RedirectResponse
    {
        abort_unless($r->user()->can('commerce.badges.manage'), 403);
        $w = $this->workspace($r);
        $badge = CustomerBadge::query()->where('workspace_id', $w)->findOrFail($id);
        if (! $badge->active && $this->badges->startingTaken($badge)) {
            return redirect()->route('user.commerce.badges.index')->withErrors(['active' => __('Only one active badge can have no targets. Set a target on this badge first.')]);
        }
        $badge->update(['active' => ! $badge->active]);
        RefreshCustomerBadges::forWorkspace($w);

        return redirect()->route('user.commerce.badges.index')->with('success', $badge->active ? __('Badge turned on.') : __('Badge turned off.'));
    }

    public function destroy(Request $r, int $id): RedirectResponse
    {
        abort_unless($r->user()->can('commerce.badges.manage'), 403);
        $w = $this->workspace($r);
        CustomerBadge::query()->where('workspace_id', $w)->findOrFail($id)->delete();
        RefreshCustomerBadges::forWorkspace($w);

        return redirect()->route('user.commerce.badges.index')->with('success', __('Badge deleted.'));
    }
}
