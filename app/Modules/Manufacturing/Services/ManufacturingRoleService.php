<?php

namespace App\Modules\Manufacturing\Services;

use App\Models\User;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Support\Collection;

/**
 * Ready-made team roles for custom manufacturing. The workspace owner always has full
 * access and can still edit these roles from the team screen.
 */
class ManufacturingRoleService
{
    public const WORK_PERMISSIONS = ['manufacturing.inquiries.view', 'manufacturing.inquiries.view_all'];

    public const ROLES = [
        'Merchandiser' => [
            'description' => 'Works on assigned custom manufacturing inquiries: costing and quotations',
            'permissions' => [
                'manufacturing.inquiries.view', 'manufacturing.inquiries.manage',
                'manufacturing.costing.view', 'manufacturing.costing.manage', 'manufacturing.quotations.manage',
                'manufacturing.samples.manage', 'manufacturing.production.manage', 'manufacturing.messages.reply',
            ],
        ],
        'Manufacturing Manager' => [
            'description' => 'All custom manufacturing inquiries, assignment, costing and settings',
            'permissions' => [
                'manufacturing.inquiries.view', 'manufacturing.inquiries.view_all', 'manufacturing.inquiries.manage', 'manufacturing.inquiries.assign',
                'manufacturing.costing.view', 'manufacturing.costing.manage', 'manufacturing.quotations.manage', 'manufacturing.settings.manage',
                'manufacturing.samples.manage', 'manufacturing.payments.manage', 'manufacturing.production.manage', 'manufacturing.messages.reply',
                'manufacturing.reports.view',
            ],
        ],
    ];

    /**
     * Creates any missing manufacturing role for the workspace. Existing roles are left as the owner set them.
     */
    public function seed(Workspace $workspace): int
    {
        $created = 0;
        foreach (self::ROLES as $name => $definition) {
            $role = WorkspaceRole::query()->firstOrCreate(
                ['workspace_id' => $workspace->id, 'name' => $name],
                ['description' => $definition['description'], 'is_system' => false],
            );
            if (! $role->wasRecentlyCreated) {
                continue;
            }
            $created++;
            foreach ($definition['permissions'] as $permission) {
                WorkspaceRolePermission::query()->firstOrCreate([
                    'workspace_id' => $workspace->id,
                    'workspace_role_id' => $role->id,
                    'permission_name' => $permission,
                ]);
            }
        }

        return $created;
    }

    /**
     * The owner plus active members whose role can work on manufacturing inquiries.
     *
     * @return Collection<int, User>
     */
    public function merchandisers(Workspace $workspace): Collection
    {
        $roleIds = WorkspaceRolePermission::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('permission_name', self::WORK_PERMISSIONS)
            ->pluck('workspace_role_id');
        $members = $workspace->activeMembers()->wherePivotIn('workspace_role_id', $roleIds)->orderBy('name')->get();

        return collect([$workspace->owner])->filter()->concat($members)->unique('id')->values();
    }

    public function canWorkOn(User $user, Workspace $workspace): bool
    {
        return $this->merchandisers($workspace)->contains('id', $user->id);
    }
}
