<?php

use App\Models\User;
use App\Modules\Commerce\Models\MobileCustomerDevice;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Services\StorePushService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\NotificationTemplates\Notifications\MobileAlert;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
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
    Notification::fake();
    Gate::before(fn ($user, $ability) => true);

    $this->owner = User::query()->create(['name' => 'Store Owner', 'email' => 'owner@shop.test', 'password' => bcrypt('secret123'), 'email_verified_at' => now()]);
    $this->workspace = Workspace::query()->create(['name' => 'Demo Shop', 'slug' => 'demo-'.Str::uuid(), 'owner_id' => $this->owner->id, 'status' => 'active']);
    WorkspaceMember::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->owner->id, 'role' => 'owner', 'is_active' => true]);

    app(StorePushService::class)->save($this->workspace->id, [
        'enabled' => true,
        'project_id' => 'fashion-fiest-test',
        'api_key' => 'AIzaTestKey',
        'messaging_sender_id' => '123456789012',
        'android_app_id' => '1:123456789012:android:abc123',
        'service_account' => json_encode(['type' => 'service_account', 'project_id' => 'fashion-fiest-test', 'private_key' => "-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----\n", 'client_email' => 'firebase-adminsdk@fashion-fiest-test.iam.gserviceaccount.com'], JSON_THROW_ON_ERROR),
    ]);

    $contact = Contact::withoutEvents(fn () => Contact::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Owner as customer', 'phone' => '+12015550123', 'source' => 'website', 'opt_in_status' => 'unknown']));
    $this->customer = Customer::query()->create(['workspace_id' => $this->workspace->id, 'contact_id' => $contact->id, 'verified_phone' => '+12015550123', 'verified_at' => now(), 'registered_at' => now()]);
});

it('sends the test notification to the phones of the customer with that number', function (): void {
    $device = MobileCustomerDevice::query()->create(['workspace_id' => $this->workspace->id, 'customer_reference' => 'storefront:'.$this->customer->id, 'token' => 'fcm-owner-phone', 'platform' => 'ios']);
    MobileCustomerDevice::query()->create(['workspace_id' => $this->workspace->id, 'customer_reference' => 'storefront:999', 'token' => 'fcm-someone-else', 'platform' => 'android']);

    $this->actingAs($this->owner)
        ->post(route('user.commerce.storefront.push.test'), ['_tab' => 'push', 'phone' => '+1 (201) 555-0123'])
        ->assertRedirect()
        ->assertSessionHas('success');

    Notification::assertSentTo($device, MobileAlert::class);
    Notification::assertCount(1);
});

it('explains when no phone is registered for that number', function (): void {
    $this->actingAs($this->owner)
        ->post(route('user.commerce.storefront.push.test'), ['_tab' => 'push', 'phone' => '+12015550123'])
        ->assertRedirect()
        ->assertSessionHas('error');

    Notification::assertNothingSent();
});

it('requires a phone number for the test', function (): void {
    $this->actingAs($this->owner)
        ->post(route('user.commerce.storefront.push.test'), ['_tab' => 'push', 'phone' => 'abc'])
        ->assertSessionHasErrors('phone');
});
