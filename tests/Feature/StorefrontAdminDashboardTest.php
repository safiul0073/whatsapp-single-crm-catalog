<?php

use App\Models\User;
use App\Modules\Commerce\Storefront\Models\Coupon;
use App\Modules\Commerce\Storefront\Models\PackTemplate;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontContent;
use App\Modules\Commerce\Storefront\Models\StorefrontMenu;
use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Modules\Commerce\Storefront\Models\StorefrontSlider;
use App\Modules\Commerce\Storefront\Services\CmsService;
use App\Modules\Commerce\Storefront\Services\FeatureIconCatalog;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
        'storefront.platform_secret' => str_repeat('p', 40),
        'storefront.preview_secret' => str_repeat('v', 40),
        'cache.default' => 'array',
    ]);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Schema::dropIfExists('users');
    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    (require database_path('migrations/2026_02_09_055051_create_permission_tables.php'))->up();
    (require app_path('Modules/SystemNotifications/Database/Migrations/2026_03_29_000001_create_system_notifications_table.php'))->up();
    Queue::fake();

    Gate::before(fn ($user, $ability) => true);
});

it('renders the improved storefront management dashboard with live preview and settings tabs', function (): void {
    $user = User::query()->create([
        'id' => 1,
        'name' => 'Store Owner',
        'email' => 'owner@example.com',
        'password' => bcrypt('secret123'),
        'email_verified_at' => now(),
    ]);

    $workspace = Workspace::query()->create([
        'name' => 'Demo Workspace',
        'slug' => 'demo-workspace-'.Str::uuid(),
        'owner_id' => $user->id,
        'status' => 'active',
    ]);

    WorkspaceMember::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => 'owner',
        'is_active' => true,
    ]);

    StoreDomain::query()->create([
        'workspace_id' => $workspace->id,
        'host' => 'demo.localhost',
        'handle' => 'demo',
        'type' => 'system',
        'status' => 'active',
        'is_primary' => true,
        'verification_token' => 'test-token',
    ]);

    $response = $this->actingAs($user)->get('/dashboard/commerce/storefront');

    $response->assertOk();
    $response->assertSee('Storefront Studio &amp; Settings', false);
    $response->assertSee('Storefront Theme &amp; Identity', false);
    $response->assertSee('Live Interactive Preview — Unsaved', false);
    $response->assertSee('Curated Theme Presets', false);
    $response->assertSee('Save &amp; Apply Theme', false);
    $response->assertSee('Save to apply them to the public storefront.');
    $response->assertSee('Domains &amp; DNS', false);
    $response->assertSee('Navigation Menus', false);
    $response->assertSee('Hero Sliders', false);
    $response->assertSee('Pages &amp; CMS', false);
    $response->assertSee('Coupons &amp; Promo', false);
    $response->assertSee('Review Moderation', false);
    $response->assertSee('Journal &amp; FAQs', false);
    $response->assertSee('Customer Inquiries', false);
    $response->assertSee(route('user.commerce.pack-templates.index'));
    $response->assertSee('Custom Order Boxes');
});

it('smoothly saves updated storefront settings including colors and relative logo paths', function (): void {
    $user = User::query()->create([
        'id' => 1,
        'name' => 'Store Owner',
        'email' => 'owner@example.com',
        'password' => bcrypt('secret123'),
        'email_verified_at' => now(),
    ]);

    $workspace = Workspace::query()->create([
        'name' => 'Demo Workspace',
        'slug' => 'demo-workspace-'.Str::uuid(),
        'owner_id' => $user->id,
        'status' => 'active',
    ]);

    WorkspaceMember::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => 'owner',
        'is_active' => true,
    ]);

    $response = $this->actingAs($user)->put('/dashboard/commerce/storefront/settings', [
        'config' => [
            'name' => 'Apex Apparel Studio',
            'primary' => '#1FAA53',
            'hover' => '#178A43',
            'footer_color' => '#075E54',
            'logo' => 'settings/brand-logo.png',
            'announcement' => 'Free global shipping on orders over $75! ✨',
            'contact_email' => 'support@apexapparel.com',
            'contact_phone' => '+18005550199',
            'footer_text' => 'Premium urban fashion handcrafted for everyday lifestyle.',
            'password_login' => 1,
        ],
    ]);

    $response->assertRedirect();
    $response->assertSessionHas('success', 'Settings saved.');

    $saved = StorefrontSetting::query()->where('workspace_id', $workspace->id)->first();
    expect($saved)->not->toBeNull();
    expect($saved->config['name'])->toBe('Apex Apparel Studio')
        ->and($saved->config['primary'])->toBe('#1FAA53')
        ->and($saved->config['hover'])->toBe('#178A43')
        ->and($saved->config['footer_color'])->toBe('#075E54')
        ->and($saved->config['logo'])->toBe('settings/brand-logo.png')
        ->and($saved->config['announcement'])->toBe('Free global shipping on orders over $75! ✨')
        ->and($saved->config['contact_email'])->toBe('support@apexapparel.com')
        ->and((bool) $saved->config['password_login'])->toBeTrue();
});

it('saves SEO settings, keeps them when omitted and exposes them to the storefront', function (): void {
    $user = User::query()->create([
        'id' => 3,
        'name' => 'Store Owner 3',
        'email' => 'owner3@example.com',
        'password' => bcrypt('secret123'),
        'email_verified_at' => now(),
    ]);
    $workspace = Workspace::query()->create([
        'name' => 'SEO Workspace',
        'slug' => 'seo-workspace-'.Str::uuid(),
        'owner_id' => $user->id,
        'status' => 'active',
    ]);
    WorkspaceMember::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => 'owner',
        'is_active' => true,
    ]);

    $base = ['name' => 'SEO Store', 'primary' => '#1FAA53', 'hover' => '#178A43', 'footer_color' => '#075E54'];

    $this->actingAs($user)->put('/dashboard/commerce/storefront/settings', [
        'config' => $base + ['seo' => [
            'title' => 'Wholesale Apparel',
            'description' => 'Factory direct hoodies and tees.',
            'og_image' => 'media/share.jpg',
            'twitter_handle' => '@seostore',
            'google_verification' => 'abc123_-X',
            'noindex' => '1',
        ]],
    ])->assertSessionHasNoErrors();

    $seo = app(CmsService::class)->settings($workspace->id)['seo'];
    expect($seo['title'])->toBe('Wholesale Apparel')
        ->and($seo['noindex'])->toBeTrue()
        ->and($seo['og_image'])->toEndWith('/storage/media/share.jpg')
        ->and($seo['keywords'])->toBe('');

    $this->actingAs($user)->put('/dashboard/commerce/storefront/settings', ['config' => $base])->assertSessionHasNoErrors();
    expect(app(CmsService::class)->settings($workspace->id)['seo']['title'])->toBe('Wholesale Apparel');

    $this->actingAs($user)->put('/dashboard/commerce/storefront/settings', [
        'config' => $base + ['seo' => ['google_verification' => 'bad code!']],
    ])->assertSessionHasErrors('config.seo.google_verification');
});

it('saves PWA settings, keeps them when omitted and exposes defaults to the storefront', function (): void {
    $user = User::query()->create([
        'id' => 4,
        'name' => 'Store Owner 4',
        'email' => 'owner4@example.com',
        'password' => bcrypt('secret123'),
        'email_verified_at' => now(),
    ]);
    $workspace = Workspace::query()->create([
        'name' => 'PWA Workspace',
        'slug' => 'pwa-workspace-'.Str::uuid(),
        'owner_id' => $user->id,
        'status' => 'active',
    ]);
    WorkspaceMember::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => 'owner',
        'is_active' => true,
    ]);

    $base = ['name' => 'PWA Store Long Name', 'primary' => '#1FAA53', 'hover' => '#178A43', 'footer_color' => '#075E54'];

    $this->actingAs($user)->put('/dashboard/commerce/storefront/settings', ['config' => $base])->assertSessionHasNoErrors();
    $pwa = app(CmsService::class)->settings($workspace->id)['pwa'];
    expect($pwa['enabled'])->toBeTrue()
        ->and($pwa['name'])->toBe('PWA Store Long Name')
        ->and($pwa['short_name'])->toBe('PWA Store Lo')
        ->and($pwa['theme_color'])->toBe('#1FAA53')
        ->and($pwa['offline_images'])->toBe([]);

    $this->actingAs($user)->put('/dashboard/commerce/storefront/settings', [
        'config' => $base + ['pwa' => [
            'enabled' => '0',
            'short_name' => 'PWA',
            'icon' => 'media/icon.png',
            'background_color' => '#ffffff',
            'offline_title' => 'No signal',
            'offline_images' => ['media/a.jpg', '', 'https://cdn.example.com/b.jpg'],
        ]],
    ])->assertSessionHasNoErrors();

    $pwa = app(CmsService::class)->settings($workspace->id)['pwa'];
    expect($pwa['enabled'])->toBeFalse()
        ->and($pwa['short_name'])->toBe('PWA')
        ->and($pwa['icon'])->toEndWith('/storage/media/icon.png')
        ->and($pwa['background_color'])->toBe('#FFFFFF')
        ->and($pwa['offline_title'])->toBe('No signal')
        ->and($pwa['offline_images'])->toHaveCount(2)
        ->and($pwa['offline_images'][0])->toEndWith('/storage/media/a.jpg')
        ->and($pwa['offline_images'][1])->toBe('https://cdn.example.com/b.jpg');

    $this->actingAs($user)->put('/dashboard/commerce/storefront/settings', ['config' => $base])->assertSessionHasNoErrors();
    expect(app(CmsService::class)->settings($workspace->id)['pwa']['offline_title'])->toBe('No signal');

    $this->actingAs($user)->put('/dashboard/commerce/storefront/settings', [
        'config' => $base + ['pwa' => ['theme_color' => 'red', 'short_name' => 'Way too long name', 'offline_images' => ['a', 'b', 'c', 'd']]],
    ])->assertSessionHasErrors(['config.pwa.theme_color', 'config.pwa.short_name', 'config.pwa.offline_images']);
});

it('renders media library integration for logo and hero slider slides without icon overlaps', function (): void {
    $user = User::query()->create([
        'id' => 2,
        'name' => 'Store Owner 2',
        'email' => 'owner2@example.com',
        'password' => bcrypt('secret123'),
        'email_verified_at' => now(),
    ]);

    $workspace = Workspace::query()->create([
        'name' => 'Demo Workspace 2',
        'slug' => 'demo-workspace-'.Str::uuid(),
        'owner_id' => $user->id,
        'status' => 'active',
    ]);

    WorkspaceMember::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => 'owner',
        'is_active' => true,
    ]);

    $response = $this->actingAs($user)->get('/dashboard/commerce/storefront');

    $response->assertOk();
    $response->assertSee('openGalleryForLogo()', false);
    $response->assertSee('openGalleryForSlide', false);
    $response->assertSee('Choose from Image Gallery', false);
    $response->assertDontSee('form-input pl-10', false);
});

it('creates and saves hero sliders with slides containing image paths', function (): void {
    $user = User::query()->create([
        'id' => 3,
        'name' => 'Store Owner 3',
        'email' => 'owner3@example.com',
        'password' => bcrypt('secret123'),
        'email_verified_at' => now(),
    ]);

    $workspace = Workspace::query()->create([
        'name' => 'Demo Workspace 3',
        'slug' => 'demo-workspace-'.Str::uuid(),
        'owner_id' => $user->id,
        'status' => 'active',
    ]);

    WorkspaceMember::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => 'owner',
        'is_active' => true,
    ]);

    $response = $this->actingAs($user)->post('/dashboard/commerce/storefront/sliders', [
        'name' => 'Main Hero Slider',
        'slides' => json_encode([
            [
                'title' => 'Summer Flash Sale',
                'subtitle' => 'Up to 50% off seasonal items',
                'image' => 'https://images.unsplash.com/photo-1441986300917-64674bd600d8',
                'mobile_image' => 'sliders/mobile-summer.jpg',
                'video' => 'sliders/hero-runway.mp4',
                'button_text' => 'Shop Now',
                'button_link' => '/products',
                'active' => true,
            ],
        ]),
    ]);

    $response->assertRedirect();
    $response->assertSessionHas('success', 'Slider saved.');

    $slider = StorefrontSlider::query()->where('workspace_id', $workspace->id)->first();
    expect($slider)->not->toBeNull();
    expect($slider->name)->toBe('Main Hero Slider');
    expect($slider->slides)->toHaveCount(1);
    expect($slider->slides[0]['title'])->toBe('Summer Flash Sale');
    expect($slider->slides[0]['image'])->toBe('https://images.unsplash.com/photo-1441986300917-64674bd600d8');
    expect($slider->slides[0]['mobile_image'])->toBe('sliders/mobile-summer.jpg');
    expect($slider->slides[0]['video'])->toBe('sliders/hero-runway.mp4');

    $dashboardResponse = $this->actingAs($user)->get('/dashboard/commerce/storefront');
    $dashboardResponse->assertOk();
    $dashboardResponse->assertSee('String(activeSliderId) === \''.$slider->id.'\'', false);
    $dashboardResponse->assertSee('Background Video URL (Optional — MP4, WebM, or YouTube)', false);
});

it('auto-provisions, rotates, and authenticates storefront env credentials from the dashboard', function (): void {
    config([
        'storefront.platform_secret' => '',
        'storefront.revalidation_secret' => '',
        'storefront.preview_secret' => '',
    ]);

    $user = User::query()->create([
        'id' => 4,
        'name' => 'Store Owner 4',
        'email' => 'owner4@example.com',
        'password' => bcrypt('secret123'),
        'email_verified_at' => now(),
    ]);

    $workspace = Workspace::query()->create([
        'name' => 'Demo Workspace 4',
        'slug' => 'demo-workspace-'.Str::uuid(),
        'owner_id' => $user->id,
        'status' => 'active',
    ]);

    WorkspaceMember::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => 'owner',
        'is_active' => true,
    ]);

    StoreDomain::query()->create([
        'workspace_id' => $workspace->id,
        'host' => 'owner4.localhost',
        'handle' => 'owner4',
        'type' => 'system',
        'status' => 'active',
        'is_primary' => true,
        'verification_token' => 'verify-4',
    ]);

    $this->actingAs($user)
        ->get('/dashboard/commerce/storefront')
        ->assertOk()
        ->assertSee('API &amp; Deployment (.env)', false)
        ->assertSee('STOREFRONT_PLATFORM_SECRET', false)
        ->assertSee('STOREFRONT_SESSION_SECRET', false)
        ->assertSee('STOREFRONT_REVALIDATION_SECRET', false)
        ->assertSee('STOREFRONT_PREVIEW_SECRET', false);

    $initialSetting = StorefrontSetting::query()->where('workspace_id', $workspace->id)->first();
    $initialPlatformSecret = $initialSetting?->config['deployment']['platform_secret'] ?? '';
    expect(strlen($initialPlatformSecret))->toBe(64);

    // Rotate all secrets
    $this->actingAs($user)
        ->post(route('user.commerce.storefront.credentials.generate'), ['target' => 'all'])
        ->assertRedirect();

    $rotatedSetting = StorefrontSetting::query()->where('workspace_id', $workspace->id)->first();
    $newPlatformSecret = $rotatedSetting?->config['deployment']['platform_secret'] ?? '';
    expect(strlen($newPlatformSecret))->toBe(64)
        ->and($newPlatformSecret)->not->toBe($initialPlatformSecret);

    // Update deployment endpoints
    $this->actingAs($user)
        ->put(route('user.commerce.storefront.credentials.update'), [
            'marketing_api_url' => 'https://api.myshop.com',
            'media_origin' => 'https://cdn.myshop.com',
            'storefront_url' => 'https://shop.myshop.com',
            'root_domain' => 'myshop.com',
            'dns_target' => 'cname.myshop.com',
        ])
        ->assertRedirect();

    $updatedDeployment = StorefrontSetting::query()->where('workspace_id', $workspace->id)->first()?->config['deployment'] ?? [];
    expect($updatedDeployment['marketing_api_url'])->toBe('https://api.myshop.com')
        ->and($updatedDeployment['storefront_url'])->toBe('https://shop.myshop.com');

    // Authenticate against internal storefront API using the dashboard-generated platform_secret
    $this->withHeaders(['X-Storefront-Secret' => $newPlatformSecret])
        ->getJson('/internal/stores/resolve?host=owner4.localhost')
        ->assertOk()
        ->assertJsonPath('data.store_id', $workspace->id);

    // The storefront URL host is automatically registered and resolvable
    $this->withHeaders(['X-Storefront-Secret' => $newPlatformSecret])
        ->getJson('/internal/stores/resolve?host=shop.myshop.com')
        ->assertOk()
        ->assertJsonPath('data.store_id', $workspace->id)
        ->assertJsonPath('data.primary_host', 'shop.myshop.com');
});

it('allows creating, updating, toggling status, and deleting coupons from the storefront dashboard', function (): void {
    $user = User::query()->create([
        'id' => 1,
        'name' => 'Store Owner',
        'email' => 'owner@example.com',
        'password' => bcrypt('secret123'),
        'email_verified_at' => now(),
    ]);

    $workspace = Workspace::query()->create([
        'name' => 'Demo Workspace',
        'slug' => 'demo-workspace-'.Str::uuid(),
        'owner_id' => $user->id,
        'status' => 'active',
    ]);

    WorkspaceMember::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => 'owner',
        'is_active' => true,
    ]);

    // 1. Create a coupon
    $this->actingAs($user)
        ->post(route('user.commerce.storefront.coupons.store'), [
            'code' => 'SAVE20',
            'type' => 'percentage',
            'value' => 20,
            'min_order' => 50,
            'max_discount' => 100,
            'usage_limit' => 200,
            'per_customer_limit' => 1,
            'active' => 1,
        ])
        ->assertRedirect();

    $coupon = Coupon::query()->where('workspace_id', $workspace->id)->where('code', 'SAVE20')->first();
    expect($coupon)->not->toBeNull()
        ->and($coupon->active)->toBeTrue()
        ->and((float) $coupon->value)->toBe(20.0);

    // 2. Toggle active to inactive
    $toggleResponse = $this->actingAs($user)
        ->post(route('user.commerce.storefront.coupons.toggle', $coupon->id));
    $toggleResponse->assertRedirect(route('user.commerce.storefront.index').'?tab=coupons#coupons');
    $toggleResponse->assertSessionHas('storefront_tab', 'coupons');

    expect($coupon->fresh()->active)->toBeFalse();

    // 3. Toggle back to active
    $this->actingAs($user)
        ->post(route('user.commerce.storefront.coupons.toggle', $coupon->id))
        ->assertRedirect(route('user.commerce.storefront.index').'?tab=coupons#coupons');

    expect($coupon->fresh()->active)->toBeTrue();

    // 4. Update coupon
    $this->actingAs($user)
        ->put(route('user.commerce.storefront.coupons.update', $coupon->id), [
            'code' => 'SAVE25',
            'type' => 'percentage',
            'value' => 25,
            'min_order' => 60,
            'max_discount' => 150,
            'usage_limit' => 300,
            'per_customer_limit' => 2,
            'active' => 1,
        ])
        ->assertRedirect();

    $updated = $coupon->fresh();
    expect($updated->code)->toBe('SAVE25')
        ->and((float) $updated->value)->toBe(25.0)
        ->and((float) $updated->min_order)->toBe(60.0);

    // 5. Delete coupon
    $this->actingAs($user)
        ->delete(route('user.commerce.storefront.coupons.delete', $coupon->id))
        ->assertRedirect();

    expect(Coupon::query()->find($coupon->id))->toBeNull();
});

it('saves navigation menus with mega-menu styles, badges, and nested sub-links', function (): void {
    $user = User::query()->create([
        'id' => 6,
        'name' => 'Menu Owner',
        'email' => 'menu-owner@example.com',
        'password' => bcrypt('secret123'),
        'email_verified_at' => now(),
    ]);

    $workspace = Workspace::query()->create([
        'name' => 'Menu Workspace',
        'slug' => 'menu-workspace-'.Str::uuid(),
        'owner_id' => $user->id,
        'status' => 'active',
    ]);

    WorkspaceMember::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => 'owner',
        'is_active' => true,
    ]);

    $response = $this->actingAs($user)->put(route('user.commerce.storefront.menus'), [
        'slot' => 'header',
        'items' => [
            [
                'label' => 'Summer Edit',
                'href' => '/collections/summer',
                'mega' => 'custom',
                'badge' => 'HOT',
                'children' => [
                    ['label' => 'Linen Shirts', 'href' => '/category/men-tops'],
                    ['label' => 'Resort Shorts', 'href' => '/category/men-bottoms'],
                ],
            ],
            [
                'label' => 'Order Tracking',
                'href' => '/track-order',
                'mega' => 'none',
            ],
            [
                'label' => 'Winter',
                'href' => '/category/winter',
                'mega' => 'category',
            ],
        ],
    ]);

    $response->assertRedirect(route('user.commerce.storefront.index').'?tab=menus&slot=header#menus');
    $response->assertSessionHas('success', 'Menu saved.');

    $menu = StorefrontMenu::query()
        ->where('workspace_id', $workspace->id)
        ->where('slot', 'header')
        ->first();

    expect($menu)->not->toBeNull()
        ->and($menu->items)->toHaveCount(3)
        ->and($menu->items[2]['mega'])->toBe('category')
        ->and($menu->items[0]['label'])->toBe('Summer Edit')
        ->and($menu->items[0]['mega'])->toBe('custom')
        ->and($menu->items[0]['badge'])->toBe('HOT')
        ->and($menu->items[0]['children'])->toHaveCount(2);
});

it('renders the custom order box pages and saves boxes by weight capacity', function (): void {
    $user = User::query()->create([
        'id' => 20,
        'name' => 'Pack Admin',
        'email' => 'pack-admin@example.com',
        'password' => bcrypt('secret123'),
        'email_verified_at' => now(),
    ]);

    $workspace = Workspace::query()->create([
        'name' => 'Pack Workspace',
        'slug' => 'pack-workspace-'.Str::uuid(),
        'owner_id' => $user->id,
        'status' => 'active',
    ]);

    WorkspaceMember::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => 'owner',
        'is_active' => true,
    ]);

    $template = PackTemplate::query()->create([
        'workspace_id' => $workspace->id,
        'name' => 'Large Box',
        'description' => 'Fits about 40 t-shirts',
        'max_weight_kg' => 20,
        'min_weight_kg' => 15,
        'published' => true,
        'position' => 1,
    ]);
    PackTemplate::query()->create(['workspace_id' => $workspace->id, 'name' => 'Small Box', 'max_weight_kg' => 5, 'published' => true, 'position' => 2]);

    $this->actingAs($user)->get(route('user.commerce.pack-templates.index'))
        ->assertOk()
        ->assertSee('Custom order boxes')
        ->assertSeeInOrder(['Small Box', 'Large Box'])
        ->assertSee('Min 15 kg')
        ->assertSee(route('user.commerce.pack-templates.create'))
        ->assertSee(route('user.commerce.pack-templates.edit', $template->id))
        ->assertSee(route('user.commerce.inventory.index'));

    $this->actingAs($user)->get(route('user.commerce.pack-templates.create'))
        ->assertOk()
        ->assertSee('Back to custom order boxes')
        ->assertSee('Box capacity (kg)')
        ->assertSee('Minimum fill (kg, optional)')
        ->assertSee('Create box');

    $this->actingAs($user)->get(route('user.commerce.pack-templates.edit', $template->id))
        ->assertOk()
        ->assertSee('Large Box')
        ->assertSee('Update box');

    $this->actingAs($user)->post(route('user.commerce.pack-templates.store'), ['name' => 'No capacity', 'published' => '1'])
        ->assertSessionHasErrors('max_weight_kg');
    $this->actingAs($user)->post(route('user.commerce.pack-templates.store'), ['name' => 'Upside down', 'max_weight_kg' => 5, 'min_weight_kg' => 5, 'published' => '1'])
        ->assertSessionHasErrors('min_weight_kg');
    $this->actingAs($user)->post(route('user.commerce.pack-templates.store'), ['name' => 'Medium Box', 'max_weight_kg' => '10.5', 'min_weight_kg' => '8', 'published' => '1', 'position' => 3])
        ->assertRedirect(route('user.commerce.pack-templates.index'));
    $this->actingAs($user)->put(route('user.commerce.pack-templates.update', $template->id), ['name' => 'Large Box', 'max_weight_kg' => 25, 'min_weight_kg' => '', 'published' => '0', 'position' => 1])
        ->assertRedirect(route('user.commerce.pack-templates.index'));

    expect(PackTemplate::query()->where('name', 'Medium Box')->sole()->only(['max_weight_kg', 'min_weight_kg', 'published']))
        ->toBe(['max_weight_kg' => 10.5, 'min_weight_kg' => 8.0, 'published' => true])
        ->and($template->fresh()->only(['max_weight_kg', 'min_weight_kg', 'published']))
        ->toBe(['max_weight_kg' => 25.0, 'min_weight_kg' => null, 'published' => false]);
});

it('allows store owners to publish blog posts, FAQs, and review/delete customer inquiries', function (): void {
    $user = User::query()->create([
        'id' => 35,
        'name' => 'Editorial Owner',
        'email' => 'editor@example.com',
        'password' => bcrypt('secret123'),
        'email_verified_at' => now(),
    ]);

    $workspace = Workspace::query()->create([
        'name' => 'Editorial Workspace',
        'slug' => 'editorial-workspace-'.Str::uuid(),
        'owner_id' => $user->id,
        'status' => 'active',
    ]);

    WorkspaceMember::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => 'owner',
        'is_active' => true,
    ]);

    // 1. Create a blog article using standard form fields
    $this->actingAs($user)->post(route('user.commerce.storefront.contents.store'), [
        'type' => 'blog',
        'title' => 'The Art of Heavyweight French Terry',
        'slug' => 'art-of-heavyweight-french-terry',
        'category' => 'Fabric & Quality',
        'excerpt' => 'A guide to GSM weights and loops.',
        'content' => 'Full article detailing 450 GSM french terry cotton craftsmanship.',
        'published' => 1,
    ])->assertRedirect(route('user.commerce.storefront.index').'?tab=content#content');

    $blog = StorefrontContent::query()
        ->where('workspace_id', $workspace->id)
        ->where('type', 'blog')
        ->where('slug', 'art-of-heavyweight-french-terry')
        ->first();

    expect($blog)->not->toBeNull()
        ->and($blog->data['title'])->toBe('The Art of Heavyweight French Terry')
        ->and($blog->published_at)->not->toBeNull();

    // 2. Create an FAQ using standard form fields
    $this->actingAs($user)->post(route('user.commerce.storefront.contents.store'), [
        'type' => 'faq',
        'question' => 'How long does worldwide express take?',
        'slug' => 'faq-how-long-does-worldwide-express-take',
        'category' => 'Orders & Shipping',
        'answer' => 'Express delivery arrives within 3-5 business days.',
        'published' => 1,
    ])->assertRedirect(route('user.commerce.storefront.index').'?tab=content#content');

    $faq = StorefrontContent::query()
        ->where('workspace_id', $workspace->id)
        ->where('type', 'faq')
        ->first();

    expect($faq)->not->toBeNull()
        ->and($faq->data['question'])->toBe('How long does worldwide express take?');

    // 3. Receive a contact submission and display in inquiries
    $inquiry = StorefrontContent::query()->create([
        'workspace_id' => $workspace->id,
        'type' => 'contact',
        'slug' => 'contact-'.Str::uuid(),
        'data' => [
            'name' => 'Marcus Vance',
            'email' => 'marcus@boutique.co',
            'phone' => '+14155552671',
            'subject' => 'Wholesale Inquiry',
            'message' => 'Looking to order 200 units of heavy oversized tees.',
        ],
        'published_at' => now(),
    ]);

    $viewResponse = $this->actingAs($user)->get(route('user.commerce.storefront.index').'?tab=inquiries');
    $viewResponse->assertOk();
    $viewResponse->assertSee('Marcus Vance');
    $viewResponse->assertSee('marcus@boutique.co');
    $viewResponse->assertSee('Wholesale Inquiry');

    // 4. Delete the inquiry
    $this->actingAs($user)
        ->delete(route('user.commerce.storefront.contents.destroy', $inquiry->id))
        ->assertRedirect(route('user.commerce.storefront.index').'?tab=inquiries#inquiries');

    expect(StorefrontContent::query()->find($inquiry->id))->toBeNull();
});

it('allows store owners to configure and upload mobile apps for iOS and Android', function (): void {
    Storage::fake('public');

    $user = User::query()->create([
        'id' => 45,
        'name' => 'Mobile App Admin',
        'email' => 'mobile@example.com',
        'password' => bcrypt('secret123'),
        'email_verified_at' => now(),
    ]);

    $workspace = Workspace::query()->create([
        'name' => 'Mobile Workspace',
        'slug' => 'mobile-workspace-'.Str::uuid(),
        'owner_id' => $user->id,
        'status' => 'active',
    ]);

    WorkspaceMember::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => 'owner',
        'is_active' => true,
    ]);

    // 1. Direct AJAX upload of Android APK
    $apkFile = UploadedFile::fake()->create('fashionfiest-release.apk', 5000, 'application/vnd.android.package-archive');
    $uploadResponse = $this->actingAs($user)->postJson(route('user.commerce.storefront.upload-app'), [
        'file' => $apkFile,
        'platform' => 'android',
    ]);

    $uploadResponse->assertOk()
        ->assertJson([
            'success' => true,
            'platform' => 'android',
            'filename' => 'fashionfiest-release.apk',
        ]);

    $apkUrl = $uploadResponse->json('url');
    expect($apkUrl)->toContain('/storage/storefront/apps/app-android-');

    // 2. Save settings with mobile app links and verify
    $this->actingAs($user)->put(route('user.commerce.storefront.settings'), [
        'config' => [
            'name' => 'FashionFiest App Store',
            'primary' => '#0866FF',
            'hover' => '#0055D4',
            'footer_color' => '#0A2540',
            'app_download_enabled' => 1,
            'app_download_title' => 'Download FashionFiest App',
            'app_ios_url' => 'https://apps.apple.com/app/fashionfiest/id987654321',
            'app_android_url' => $apkUrl,
        ],
    ])->assertRedirect(route('user.commerce.storefront.index').'?tab=settings#settings');

    $cms = app(CmsService::class);
    $settings = $cms->settings($workspace->id);

    expect($settings['app_download_enabled'])->toBeTrue()
        ->and($settings['app_download_title'])->toBe('Download FashionFiest App')
        ->and($settings['app_ios_url'])->toBe('https://apps.apple.com/app/fashionfiest/id987654321')
        ->and($settings['app_android_url'])->toContain('/storage/storefront/apps/app-android-');

    // 3. Render settings dashboard page and check for mobile app configuration UI
    $response = $this->actingAs($user)->get(route('user.commerce.storefront.index').'?tab=settings');
    $response->assertOk();
    $response->assertSee('Mobile App Downloads (iOS &amp; Android)', false);
    $response->assertSee('Download FashionFiest App');
    $response->assertSee('Choose .apk file');
});

it('lets the owner manage product feature icon presets and keeps them when omitted', function (): void {
    $user = User::query()->create(['id' => 7, 'name' => 'Icon Owner', 'email' => 'icons@example.com', 'password' => bcrypt('secret123'), 'email_verified_at' => now()]);
    $workspace = Workspace::query()->create(['name' => 'Icons', 'slug' => 'icons-'.Str::uuid(), 'owner_id' => $user->id, 'status' => 'active']);
    WorkspaceMember::query()->create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'role' => 'owner', 'is_active' => true]);
    $catalog = app(FeatureIconCatalog::class);
    $base = ['name' => 'Icon Store', 'primary' => '#1FAA53', 'hover' => '#178A43', 'footer_color' => '#075E54'];

    expect($catalog->presets($workspace->id))->toBe(FeatureIconCatalog::DEFAULTS);

    $this->actingAs($user)->put('/dashboard/commerce/storefront/settings', [
        'feature_icons_submitted' => '1',
        'config' => $base + ['feature_icons' => [
            ['icon' => 'ph-snowflake', 'label' => '  Winter Ready '],
            ['icon' => 'ph-ruler', 'label' => 'True Size'],
        ]],
    ])->assertSessionHasNoErrors();
    expect($catalog->presets($workspace->id))->toBe([
        ['icon' => 'ph-snowflake', 'label' => 'Winter Ready'],
        ['icon' => 'ph-ruler', 'label' => 'True Size'],
    ]);

    // Another settings form that doesn't include the card keeps the presets.
    $this->actingAs($user)->put('/dashboard/commerce/storefront/settings', ['config' => $base])->assertSessionHasNoErrors();
    expect($catalog->presets($workspace->id))->toHaveCount(2);

    // Removing every preset from the card saves an empty list.
    $this->actingAs($user)->put('/dashboard/commerce/storefront/settings', ['feature_icons_submitted' => '1', 'config' => $base])->assertSessionHasNoErrors();
    expect($catalog->presets($workspace->id))->toBe([]);

    $this->actingAs($user)->put('/dashboard/commerce/storefront/settings', [
        'config' => $base + ['feature_icons' => [['icon' => 'fa-bad<script>', 'label' => 'Bad']]],
    ])->assertSessionHasErrors('config.feature_icons.0.icon');
});

it('lists phosphor icons for the feature icon picker', function (): void {
    $icons = app(FeatureIconCatalog::class)->allIcons();

    expect($icons)->toContain('ph-ruler')->toContain('ph-snowflake')
        ->and(count($icons))->toBeGreaterThan(500);
});

it('updates FAQs and blog posts through PUT and always renders the method spoof on both content forms', function (): void {
    $user = User::query()->create([
        'id' => 36,
        'name' => 'Editorial Owner',
        'email' => 'editor-update@example.com',
        'password' => bcrypt('secret123'),
        'email_verified_at' => now(),
    ]);
    $workspace = Workspace::query()->create([
        'name' => 'Editorial Update Workspace',
        'slug' => 'editorial-update-workspace-'.Str::uuid(),
        'owner_id' => $user->id,
        'status' => 'active',
    ]);
    WorkspaceMember::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => 'owner',
        'is_active' => true,
    ]);
    $faq = StorefrontContent::query()->create([
        'workspace_id' => $workspace->id,
        'type' => 'faq',
        'slug' => 'faq-accepted-payment-methods',
        'data' => ['question' => 'What payment methods do you accept?', 'answer' => '<p>Visa</p>', 'category' => 'Orders & Shipping'],
        'published_at' => now(),
    ]);

    $this->actingAs($user)->put(route('user.commerce.storefront.contents.update', $faq->id), [
        'type' => 'faq',
        'question' => 'Which payment methods do you accept?',
        'slug' => 'faq-accepted-payment-methods',
        'category' => 'Orders & Shipping',
        'answer' => '<p>Visa and PayPal</p>',
        'published' => 1,
    ])->assertRedirect(route('user.commerce.storefront.index').'?tab=content#content');

    expect($faq->refresh()->data['question'])->toBe('Which payment methods do you accept?');

    $this->actingAs($user)->post(route('user.commerce.storefront.contents.update', $faq->id), ['type' => 'faq'])->assertStatus(405);

    $view = file_get_contents(base_path('app/Modules/Commerce/Resources/views/user/storefront-journal-faqs.blade.php'));
    expect($view)
        ->toContain(':value="faqForm.id ? \'PUT\' : \'POST\'"')
        ->toContain(':value="blogForm.id ? \'PUT\' : \'POST\'"');
});
