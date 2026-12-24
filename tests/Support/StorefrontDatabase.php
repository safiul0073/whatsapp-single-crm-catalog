<?php

namespace Tests\Support;

use App\Models\User;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class StorefrontDatabase
{
    public static function migrate(): void
    {
        Schema::disableForeignKeyConstraints();
        Schema::create('users', function (Blueprint $t): void {
            $t->id();
            $t->string('name')->nullable();
        });
        foreach (['Workspaces', 'Contacts', 'Media', 'MarketingChannels', 'Inbox', 'MessageTemplates', 'Shipping', 'AuditLog', 'PaymentGatewaySettings'] as $module) {
            $paths = glob(app_path("Modules/{$module}/Database/Migrations/*"));
            sort($paths);
            foreach ($paths as $path) {
                if (str_contains($path, 'workspace_role') || str_contains($path, 'extend_channel')) {
                    continue;
                } (require $path)->up();
            }
        }
        (require app_path('Modules/Chatbots/Database/Migrations/2026_07_07_000003_create_chatbot_widgets_table.php'))->up();
        (require app_path('Modules/NotificationTemplates/Database/Migrations/2026_12_24_000003_create_alert_preferences_table.php'))->up();
        $paths = glob(app_path('Modules/Commerce/Database/Migrations/*'));
        sort($paths);
        foreach ($paths as $path) {
            if (str_contains($path, 'seed_garment')) {
                continue;
            } (require $path)->up();
        }
        $paths = glob(database_path('migrations/*'));
        foreach ($paths as $path) {
            if (str_contains($path, 'wholesale_settings') || str_contains($path, 'wholesale_pack_pricing') || str_contains($path, 'volumetric_shipping') || str_contains($path, 'weight_to_commerce')) {
                (require $path)->up();
            }
        }
        $paths = glob(database_path('migrations/*personal_access_tokens*'));
        foreach ($paths as $path) {
            (require $path)->up();
        }
    }

    /** A team member who may see the live chat, with the role tables that migrate() leaves out. */
    public static function salesAgent(Workspace $store): User
    {
        if (! Schema::hasTable('workspace_roles')) {
            Schema::create('workspace_roles', function (Blueprint $t): void {
                $t->id();
                $t->foreignId('workspace_id');
                $t->string('name');
                $t->timestamps();
            });
            Schema::create('workspace_role_permissions', function (Blueprint $t): void {
                $t->id();
                $t->foreignId('workspace_id');
                $t->foreignId('workspace_role_id');
                $t->string('permission_name');
                $t->timestamps();
            });
            Schema::table('workspace_members', fn (Blueprint $t) => $t->foreignId('workspace_role_id')->nullable());
        }
        $role = WorkspaceRole::query()->create(['workspace_id' => $store->id, 'name' => 'Sales']);
        WorkspaceRolePermission::query()->create(['workspace_id' => $store->id, 'workspace_role_id' => $role->id, 'permission_name' => 'commerce.live-sales.view']);
        $agent = User::factory()->create();
        $store->members()->attach($agent->id, ['workspace_role_id' => $role->id, 'status' => 'active']);

        return $agent;
    }
}
