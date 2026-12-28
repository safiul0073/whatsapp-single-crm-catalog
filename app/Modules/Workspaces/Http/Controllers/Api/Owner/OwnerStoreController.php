<?php

namespace App\Modules\Workspaces\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Workspaces\Enums\WorkspaceMemberStatus;
use App\Modules\Workspaces\Enums\WorkspaceStatus;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Services\WorkspacePermissionResolver;
use App\Services\Navigation\WorkspaceNavigationRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class OwnerStoreController extends Controller
{
    public function __construct(
        protected WorkspaceResolver $workspaces,
        protected WorkspacePermissionResolver $permissions,
        protected WorkspaceNavigationRegistry $navigation,
        protected SubscriptionAccessService $subscriptions,
    ) {}

    /** The stores this person owns or works in. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->workspaces->current($user);

        $stores = Workspace::query()
            ->where('status', WorkspaceStatus::Active->value)
            ->where(fn ($query) => $query->where('owner_id', $user->id)
                ->orWhereHas('members', fn ($members) => $members->where('users.id', $user->id)
                    ->where('workspace_members.status', WorkspaceMemberStatus::Active->value)))
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'owner_id']);

        return response()->json(['data' => $stores->map(fn (Workspace $store): array => $this->summary($store, $user))->all()]);
    }

    /** Everything the app needs to draw one store: role, permissions, menu and money settings. */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $store = $this->workspaces->current($user);

        return response()->json(['data' => [
            ...$this->summary($store, $user),
            'role' => $this->roleName($store, $user),
            'currency' => StoreOrderSetting::catalogCurrency($store->id),
            'timezone' => display_timezone(),
            'subscription_expired' => ! $this->subscriptions->canUseServices($store->id),
            'permissions' => $this->permissions->grantedIn($store, $user),
            'features' => [
                'retail' => StoreFeatures::retailEnabled($store->id),
                'wholesale' => StoreFeatures::wholesaleEnabled($store->id),
                'smart_fit' => StoreFeatures::smartFitEnabled($store->id),
            ],
            'navigation' => $this->menu($user, $request),
        ]]);
    }

    /** @return array{id: int, name: string, slug: string, is_owner: bool} */
    protected function summary(Workspace $store, User $user): array
    {
        return ['id' => $store->id, 'name' => $store->name, 'slug' => $store->slug, 'is_owner' => $store->isOwner($user)];
    }

    protected function roleName(Workspace $store, User $user): string
    {
        if ($store->isOwner($user)) {
            return __('Owner');
        }

        $roleId = $store->activeMembers()->where('users.id', $user->id)->first()?->pivot->workspace_role_id;

        return (string) (WorkspaceRole::query()->whereKey($roleId)->value('name') ?? __('Member'));
    }

    /**
     * The panel's own menu, already filtered by plan and permission. "key" is the shared route name.
     *
     * @return list<array<string, mixed>>
     */
    protected function menu(User $user, Request $request): array
    {
        return array_map(fn (array $module): array => [
            'id' => $module['id'],
            'label' => $module['label'],
            'groups' => array_map(fn (array $group): array => [
                'label' => $group['label'],
                'items' => array_map(fn (array $item): array => [
                    'key' => Str::after($item['route'], 'user.'),
                    'label' => $item['label'],
                    'keywords' => $item['keywords'],
                    'classic_url' => $item['url'],
                ], $group['items']),
            ], $module['groups']),
        ], $this->navigation->forUser($user, $request)['modules']);
    }
}
