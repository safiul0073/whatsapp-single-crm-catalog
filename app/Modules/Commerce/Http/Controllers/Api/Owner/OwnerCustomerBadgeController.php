<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Storefront\Http\Requests\CustomerBadgeAdminRequest;
use App\Modules\Commerce\Storefront\Jobs\RefreshCustomerBadges;
use App\Modules\Commerce\Storefront\Models\CustomerBadge;
use App\Modules\Commerce\Storefront\Services\CustomerBadgeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Customer badges of the owner web app: levels customers earn, with their targets and benefits. */
class OwnerCustomerBadgeController extends Controller
{
    public function __construct(protected CustomerBadgeService $badges) {}

    public function index(Request $request): JsonResponse
    {
        $settings = StoreOrderSetting::forWorkspace($this->storeId($request));
        $badges = $this->badges->withHolders($settings->workspace_id);
        $canMessage = $request->user()->can('campaigns.create');

        return response()->json([
            'data' => $badges->map(fn (CustomerBadge $badge): array => [
                ...$this->badges->describe($badge, $settings->precision()),
                'active' => $badge->active,
                'starting' => $badge->isStarting(),
                'holders' => (int) $badge->holders_count,
                'message_url' => $canMessage && $badge->holders_count > 0 ? route('user.campaigns.create', ['audience_type' => 'badges', 'audience_ids' => [$badge->id]]) : null,
            ]),
            'meta' => [
                'icons' => CustomerBadge::ICONS,
                'next_icon' => $this->badges->unusedIcon($badges),
                'next_rank' => ((int) $badges->max('rank')) + 1,
                'currency' => $settings->currency,
            ],
        ]);
    }

    public function store(CustomerBadgeAdminRequest $request): JsonResponse
    {
        return $this->save($request, new CustomerBadge(['workspace_id' => $this->storeId($request)]), 201);
    }

    public function update(CustomerBadgeAdminRequest $request, string $workspace, int $id): JsonResponse
    {
        return $this->save($request, $this->find($request, $id));
    }

    public function toggle(Request $request, string $workspace, int $id): JsonResponse
    {
        $badge = $this->find($request, $id);
        if (! $badge->active && $this->badges->startingTaken($badge)) {
            throw ValidationException::withMessages(['active' => __('Only one active badge can have no targets. Set a target on this badge first.')]);
        }
        $badge->update(['active' => ! $badge->active]);
        RefreshCustomerBadges::forWorkspace($badge->workspace_id);

        return response()->json(['message' => $badge->active ? __('Badge turned on.') : __('Badge turned off.')]);
    }

    public function destroy(Request $request, string $workspace, int $id): JsonResponse
    {
        $badge = $this->find($request, $id);
        $badge->delete();
        RefreshCustomerBadges::forWorkspace($badge->workspace_id);

        return response()->json(['message' => __('Badge deleted.')]);
    }

    private function save(CustomerBadgeAdminRequest $request, CustomerBadge $badge, int $status = 200): JsonResponse
    {
        $badge->fill($request->validated())->save();
        RefreshCustomerBadges::forWorkspace($badge->workspace_id);

        return response()->json(['message' => __('Badge saved. Customers are being moved to the badges they have earned.'), 'data' => ['id' => $badge->id]], $status);
    }

    private function find(Request $request, int $id): CustomerBadge
    {
        return CustomerBadge::query()->where('workspace_id', $this->storeId($request))->findOrFail($id);
    }

    private function storeId(Request $request): int
    {
        return (int) $request->attributes->get('mobile_workspace_id');
    }
}
