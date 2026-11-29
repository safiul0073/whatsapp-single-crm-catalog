<?php

use App\Modules\AiSettings\Models\AiSetting;
use App\Modules\AiSettings\Services\AiSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
});

it('stores the encrypted openrouter key and keeps it on a blank resubmit', function (): void {
    $admin = createAdminUser();
    $service = app(AiSettingsService::class);

    $this->withoutMiddleware()->actingAs($admin, 'admin')
        ->put(route('admin.ai-settings.update'), ['settings' => ['openrouter_api_key' => 'sk-or-test']])
        ->assertRedirect();

    $raw = AiSetting::query()->where('key', 'openrouter_api_key')->value('value');
    expect($raw)->not->toBe('sk-or-test')
        ->and($service->get('openrouter_api_key'))->toBe('sk-or-test');

    $this->withoutMiddleware()->actingAs($admin, 'admin')
        ->put(route('admin.ai-settings.update'), ['settings' => ['openrouter_api_key' => '']])
        ->assertRedirect();

    expect($service->get('openrouter_api_key'))->toBe('sk-or-test');
});

it('shows a saved placeholder without echoing the encrypted key', function (): void {
    app(AiSettingsService::class)->set('openrouter_api_key', 'sk-or-secret');

    $this->withoutMiddleware()->actingAs(createAdminUser(), 'admin')
        ->withViewErrors([])
        ->get(route('admin.ai-settings.index'))
        ->assertOk()
        ->assertSee('Saved — leave blank to keep current key')
        ->assertDontSee('sk-or-secret');
});
