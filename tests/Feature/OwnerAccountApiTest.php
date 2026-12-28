<?php

use App\Mail\PasswordChangedMail;
use App\Models\User;
use App\Modules\AuthApi\Notifications\LoginOtpNotification;
use App\Modules\NotificationTemplates\Services\OwnerAlertService;
use App\Modules\SystemNotifications\Services\SystemNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sanctum.stateful' => ['owner.test']]);
    $this->withHeader('Origin', 'https://owner.test');
    $this->user = User::factory()->create(['email' => 'me@example.com', 'password' => 'Password123', 'phone' => '+15550001111', 'phone_verified_at' => now()])->fresh();
    $this->actingAs($this->user, 'web');
});

it('needs a signed-in person', function (): void {
    auth('web')->logout();
    foreach (['profile', 'profile/sessions', 'notifications', 'notifications/alerts', 'notifications/settings'] as $path) {
        $this->getJson("/api/v1/owner/{$path}")->assertUnauthorized();
    }
});

it('saves details and preferences but not the email address', function (): void {
    $this->getJson('/api/v1/owner/profile')->assertOk()->assertJsonPath('data.user.email', 'me@example.com')->assertJsonPath('data.two_factor.available', true);

    $this->putJson('/api/v1/owner/profile', ['section' => 'details', 'name' => 'Ada Ray', 'email' => 'other@example.com', 'phone' => '+15550002222', 'bio' => 'Hi'])
        ->assertOk()->assertJsonPath('data.user.name', 'Ada Ray');
    expect($this->user->fresh())->email->toBe('me@example.com')->email_verified_at->not->toBeNull()
        ->phone->toBe('+15550002222')->phone_verified_at->toBeNull()->bio->toBe('Hi');

    $this->putJson('/api/v1/owner/profile', ['section' => 'preferences', 'locale' => 'en', 'timezone' => 'Asia/Dhaka'])->assertOk();
    $this->putJson('/api/v1/owner/profile', ['section' => 'preferences', 'locale' => 'xx', 'timezone' => 'Nowhere'])->assertUnprocessable()->assertJsonValidationErrors(['locale', 'timezone']);
    expect($this->user->fresh()->timezone)->toBe('Asia/Dhaka');
});

it('does not move the phone that sign-in codes go to', function (): void {
    $this->user->forceFill(['otp_two_factor_enabled' => true, 'otp_two_factor_channel' => 'sms'])->save();
    $this->withSession(['2fa_verified' => true]);

    $this->putJson('/api/v1/owner/profile', ['section' => 'details', 'name' => 'Ada', 'phone' => '+15559999999'])->assertUnprocessable()->assertJsonValidationErrors('phone');
    $this->putJson('/api/v1/owner/profile', ['section' => 'details', 'name' => 'Ada', 'phone' => '+15550001111'])->assertOk();
});

it('changes the password and stays signed in', function (): void {
    Mail::fake();
    $this->getJson('/api/v1/owner/profile')->assertOk();
    $change = ['section' => 'security', 'password' => 'NewPassword9', 'password_confirmation' => 'NewPassword9'];

    $this->putJson('/api/v1/owner/profile', [...$change, 'current_password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
    $this->putJson('/api/v1/owner/profile', [...$change, 'current_password' => 'Password123'])->assertOk();

    Mail::assertQueued(PasswordChangedMail::class);
    expect(Hash::check('NewPassword9', $this->user->fresh()->password))->toBeTrue();
    $this->getJson('/api/v1/owner/profile')->assertOk();
});

it('changes the email only after the code sent to the new address', function (): void {
    Notification::fake();
    User::factory()->create(['email' => 'taken@example.com']);

    $this->postJson('/api/v1/owner/auth/email/confirm', ['otp' => '123456'])->assertUnprocessable();
    $this->postJson('/api/v1/owner/auth/email', ['email' => 'taken@example.com', 'current_password' => 'Password123'])->assertUnprocessable()->assertJsonValidationErrors('email');
    $this->postJson('/api/v1/owner/auth/email', ['email' => 'new@example.com', 'current_password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
    $this->postJson('/api/v1/owner/auth/email', ['email' => 'New@example.com', 'current_password' => 'Password123'])->assertOk();
    Notification::assertSentOnDemand(LoginOtpNotification::class, fn ($notification, $channels, $to): bool => $to->routes['mail'] === 'new@example.com');
    expect($this->user->fresh()->email)->toBe('me@example.com');

    $this->postJson('/api/v1/owner/auth/email/confirm', ['otp' => '000000'])->assertUnprocessable();
    $this->postJson('/api/v1/owner/auth/email/confirm', ['otp' => '123456'])->assertOk()->assertJsonPath('data.user.email', 'new@example.com');
    expect($this->user->fresh())->email->toBe('new@example.com')->email_verified_at->not->toBeNull();
});

it('lets someone with a mistyped, unconfirmed address correct it', function (): void {
    Notification::fake();
    $this->user->forceFill(['email_verified_at' => null])->save();

    $this->getJson('/api/v1/owner/profile')->assertForbidden()->assertJsonPath('code', 'email_unverified');
    $this->postJson('/api/v1/owner/auth/email', ['email' => 'right@example.com', 'current_password' => 'Password123'])->assertOk();
    $this->postJson('/api/v1/owner/auth/email/confirm', ['otp' => '123456'])->assertOk();
    $this->getJson('/api/v1/owner/profile')->assertOk();
});

it('sets and removes the photo', function (): void {
    Storage::fake('public');
    $this->postJson('/api/v1/owner/profile/avatar', ['avatar_upload' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])->assertUnprocessable();
    $this->postJson('/api/v1/owner/profile/avatar', ['avatar_upload' => UploadedFile::fake()->image('me.png', 200, 200)])->assertOk();
    expect($this->user->fresh()->avatar)->not->toBeNull();
    $this->postJson('/api/v1/owner/profile/avatar', ['remove_avatar' => true])->assertOk()->assertJsonPath('data.user.avatar_url', null);
});

it('lists devices without their session ids and signs out only your own', function (): void {
    $row = fn (string $id, int $user): array => ['id' => $id, 'user_id' => $user, 'ip_address' => '10.0.0.1', 'user_agent' => 'Mozilla/5.0 (Windows) Firefox/130', 'payload' => '', 'last_activity' => time()];
    DB::table('sessions')->insert([$row('mine-a', $this->user->id), $row('mine-b', $this->user->id), $row('theirs', User::factory()->create()->id)]);
    $this->user->forceFill(['remember_token' => 'old'])->save();

    $devices = $this->getJson('/api/v1/owner/profile/sessions')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.browser', 'Firefox');
    expect($devices->getContent())->not->toContain('mine-a');

    $this->deleteJson('/api/v1/owner/profile/sessions/'.hash('sha256', 'theirs'))->assertNotFound();
    $this->deleteJson('/api/v1/owner/profile/sessions/'.hash('sha256', 'mine-a'))->assertOk();
    expect(DB::table('sessions')->pluck('id')->all())->toEqualCanonicalizing(['mine-b', 'theirs'])
        ->and($this->user->fresh()->remember_token)->not->toBe('old');
    $this->deleteJson('/api/v1/owner/profile/sessions')->assertOk();
    expect(DB::table('sessions')->pluck('id')->all())->toBe(['theirs']);
});

it('shows and marks only your own notifications', function (): void {
    $send = fn (User $to, string $title) => app(SystemNotificationService::class)->send($to, ['title' => $title, 'body' => 'Body']);
    $mine = $send($this->user, 'Mine');
    $send($this->user, 'Second');
    $theirs = $send(User::factory()->create(), 'Theirs');

    $this->getJson('/api/v1/owner/notifications')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 2);
    $this->postJson("/api/v1/owner/notifications/{$theirs->id}/read")->assertNotFound();
    expect($theirs->fresh()->read_at)->toBeNull();

    $this->postJson("/api/v1/owner/notifications/{$mine->id}/read")->assertOk();
    $this->getJson('/api/v1/owner/notifications?status=unread')->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Second');
    $this->getJson('/api/v1/owner/notifications/alerts')->assertJsonPath('data.unread', 1);
    $this->postJson('/api/v1/owner/notifications/read')->assertOk();
    $this->getJson('/api/v1/owner/notifications/alerts')->assertJsonPath('data.unread', 0);
    expect($theirs->fresh()->read_at)->toBeNull();
});

it('hands new alerts to open pages with their store, and saves alert choices', function (): void {
    app(OwnerAlertService::class)->send($this->user, 'order', ['title' => 'New order', 'body' => 'ORD-1', 'url' => 'https://panel.test/x'], [], 42);

    $this->getJson('/api/v1/owner/notifications/alerts?after='.(time() - 30))->assertOk()
        ->assertJsonPath('data.alerts.0.title', 'New order')->assertJsonPath('data.alerts.0.sound', true);
    $this->getJson('/api/v1/owner/notifications')->assertJsonPath('data.0.store_id', 42);

    $this->putJson('/api/v1/owner/notifications/settings', ['alerts' => ['order' => ['on' => true, 'sound' => false]]])->assertOk();
    $this->putJson('/api/v1/owner/notifications/settings', ['alerts' => ['nonsense' => ['on' => true]]])->assertUnprocessable();
    $order = collect($this->getJson('/api/v1/owner/notifications/settings')->json('data.types'))->firstWhere('key', 'order');
    expect($order['channels'])->toBe(['on' => true, 'sound' => false, 'vibrate' => false, 'push' => false]);
});
