<?php

namespace App\Modules\Workspaces\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\PlansSubscriptions\Services\PlanFeatureGate;
use App\Modules\Workspaces\Http\Requests\Api\Owner\OwnerTeamRoleRequest;
use App\Modules\Workspaces\Http\Requests\User\InviteTeamMemberRequest;
use App\Modules\Workspaces\Http\Requests\User\StoreTeamMemberRequest;
use App\Modules\Workspaces\Http\Requests\User\UpdateRolePermissionsRequest;
use App\Modules\Workspaces\Http\Requests\User\UpdateTeamMemberRequest;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceInvitation;
use App\Modules\Workspaces\Models\WorkspaceMember;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Services\TeamManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class OwnerTeamController extends Controller
{
    public function __construct(
        protected WorkspaceResolver $workspaces,
        protected TeamManagementService $team,
        protected PlanFeatureGate $plans,
    ) {}

    /** The whole team page: people, open invitations, roles with their permissions, and seats. */
    public function index(Request $request): JsonResponse
    {
        $store = $this->workspaces->current($request->user());
        $data = $this->team->getTeamData($store);
        $matrix = $this->team->rolePermissionMatrix($store);
        $shared = $this->peopleWithOtherStores($store, $data['members']);

        return response()->json(['data' => [
            'members' => $data['members']->map(fn (User $member): array => [
                'id' => $member->id,
                'name' => $member->name,
                'first_name' => $member->first_name,
                'last_name' => $member->last_name,
                'email' => $member->email,
                'role_id' => $member->pivot->workspace_role_id,
                'status' => $member->pivot->status->value,
                'is_owner' => $store->isOwner($member),
                'is_you' => $member->is($request->user()),
                'can_edit_details' => ! $shared->contains($member->id),
                'last_active_at' => $member->last_login_at?->toIso8601String(),
            ])->values(),
            'invitations' => $data['invitations']->map(fn (WorkspaceInvitation $invitation): array => [
                'id' => $invitation->id,
                'email' => $invitation->email,
                'role_id' => $invitation->workspace_role_id,
                'invited_at' => $invitation->created_at?->toIso8601String(),
                'expires_at' => $invitation->expires_at?->toIso8601String(),
                'expired' => $invitation->isExpired(),
            ])->values(),
            'roles' => $data['roles']->map(fn (WorkspaceRole $role): array => [
                'id' => $role->id,
                'name' => $role->name,
                'description' => $role->description,
                'is_system' => $role->is_system,
                'members_count' => $data['counts']['role_'.$role->id],
                'permissions' => $this->inPlan($store, $matrix['roles'][$role->id]['permissions']),
            ])->values(),
            'permission_groups' => collect($matrix['groups'])->map(fn (array $group): array => [
                'label' => $group['label'],
                'permissions' => collect($group['permissions'])
                    ->filter(fn (array $permission): bool => $this->plans->includesPermission($store->id, $permission['name']))
                    ->map(fn (array $permission): array => ['name' => $permission['name'], 'label' => $permission['label']])
                    ->values(),
            ])->filter(fn (array $group): bool => $group['permissions']->isNotEmpty())->values(),
            'seats' => ['used' => $data['counts']['seats_used'], 'limit' => $data['counts']['seat_limit']],
        ]]);
    }

    public function store(StoreTeamMemberRequest $request): JsonResponse
    {
        $store = $this->workspaces->current($request->user());
        $this->ensureFreeSeat($store);
        $member = $this->team->createMember($store, $request->validated(), $request->user());

        return response()->json(['message' => __(':name was added to the team.', ['name' => $member->name])], 201);
    }

    public function update(UpdateTeamMemberRequest $request, string $workspace, User $member): JsonResponse
    {
        $store = $this->workspaces->current($request->user());
        $member = $this->member($store, $member);
        $data = $request->validated();

        // An owner may rename accounts made for this store, never the login of someone who also has another store.
        if ($this->peopleWithOtherStores($store, collect([$member]))->isNotEmpty()) {
            $data = array_intersect_key($data, ['role' => true]);
        }

        $this->team->updateMember($store, $member, $data, $request->user());

        return response()->json(['message' => __('Changes saved.')]);
    }

    public function destroy(Request $request, string $workspace, User $member): JsonResponse
    {
        $store = $this->workspaces->current($request->user());
        $this->team->removeMember($store, $this->member($store, $member), $request->user());

        return response()->json(['message' => __(':name was removed from the team.', ['name' => $member->name])]);
    }

    public function invite(InviteTeamMemberRequest $request): JsonResponse
    {
        $store = $this->workspaces->current($request->user());
        // Inviting the same address again replaces the open invitation, so it needs no new seat.
        if (! $store->invitations()->whereNull('accepted_at')->where('email', $request->validated('email'))->exists()) {
            $this->ensureFreeSeat($store);
        } else {
            $store->invitations()->whereNull('accepted_at')->where('email', $request->validated('email'))->delete();
        }
        $invitation = $this->team->inviteMember($store, $request->validated(), $request->user());

        return response()->json(['message' => __('Invitation sent to :email.', ['email' => $invitation->email])], 201);
    }

    public function resendInvite(Request $request, string $workspace, int $invitation): JsonResponse
    {
        $this->team->resendInvite($this->invitation($request, $invitation), $request->user());

        return response()->json(['message' => __('Invitation sent again.')]);
    }

    public function revokeInvite(Request $request, string $workspace, int $invitation): JsonResponse
    {
        $this->team->revokeInvite($this->invitation($request, $invitation), $request->user());

        return response()->json(['message' => __('Invitation cancelled.')]);
    }

    public function storeRole(OwnerTeamRoleRequest $request): JsonResponse
    {
        $role = WorkspaceRole::query()->create([
            ...$request->validated(),
            'workspace_id' => $this->workspaces->current($request->user())->id,
            'is_system' => false,
        ]);

        return response()->json(['data' => ['id' => $role->id], 'message' => __('Role added. Now choose what it can do.')], 201);
    }

    public function updateRolePermissions(UpdateRolePermissionsRequest $request, string $workspace, int $role): JsonResponse
    {
        $store = $this->workspaces->current($request->user());
        $role = $this->role($store, $role);
        $current = $this->team->rolePermissionDetails($role)['permissions'];
        // Permissions outside the plan are not shown, so saving must not silently drop them.
        $hidden = array_values(array_diff($current, $this->inPlan($store, $current)));

        $this->team->updateRolePermissions($role, [...($request->validated('permissions') ?? []), ...$hidden]);

        return response()->json(['message' => __('Permissions saved for :role.', ['role' => $role->name])]);
    }

    public function destroyRole(Request $request, string $workspace, int $role): JsonResponse
    {
        $role = $this->role($this->workspaces->current($request->user()), $role);

        $problem = match (true) {
            $role->is_system => __('Built-in roles cannot be deleted.'),
            $role->members()->exists() => __('Give the people with this role another role first.'),
            // Deleting the role would also delete these invitations.
            $role->invitations()->whereNull('accepted_at')->exists() => __('Cancel the open invitations for this role first.'),
            default => null,
        };
        if ($problem !== null) {
            throw ValidationException::withMessages(['role' => $problem]);
        }
        $role->delete();

        return response()->json(['message' => __('Role deleted.')]);
    }

    protected function ensureFreeSeat(Workspace $store): void
    {
        if (! $this->team->canAddMember($store)) {
            throw ValidationException::withMessages(['seats' => __('Your plan has no free seats. Upgrade it or remove someone first.')]);
        }
    }

    protected function member(Workspace $store, User $member): User
    {
        return $store->members()->withPivot('workspace_role_id', 'status')->where('users.id', $member->id)->firstOrFail();
    }

    protected function role(Workspace $store, int $role): WorkspaceRole
    {
        return WorkspaceRole::query()->where('workspace_id', $store->id)->findOrFail($role);
    }

    protected function invitation(Request $request, int $invitation): WorkspaceInvitation
    {
        return $this->workspaces->current($request->user())->invitations()->findOrFail($invitation);
    }

    /**
     * @param  Collection<int, User>  $members
     * @return Collection<int, int>
     */
    protected function peopleWithOtherStores(Workspace $store, Collection $members): Collection
    {
        $ids = $members->pluck('id');

        return Workspace::query()->whereKeyNot($store->id)->whereIn('owner_id', $ids)->pluck('owner_id')
            ->merge(WorkspaceMember::query()->where('workspace_id', '!=', $store->id)->whereIn('user_id', $ids)->pluck('user_id'))
            ->unique()->values();
    }

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    protected function inPlan(Workspace $store, array $permissions): array
    {
        return array_values(array_filter($permissions, fn (string $permission): bool => $this->plans->includesPermission($store->id, $permission)));
    }
}
