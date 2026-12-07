<?php

use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('restricts Horizon dashboard access to authenticated admins only', function (): void {
    $this->get('/horizon')->assertForbidden();

    $user = User::factory()->create();
    $this->actingAs($user, 'web')
        ->get('/horizon')
        ->assertForbidden();

    $admin = Admin::query()->create([
        'name' => 'Horizon Admin',
        'email' => 'horizon-admin@example.com',
        'password' => 'password',
        'is_active' => true,
    ]);

    $this->actingAs($admin, 'admin')
        ->get('/horizon')
        ->assertOk();
});
