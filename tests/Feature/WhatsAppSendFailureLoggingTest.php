<?php

use App\Models\User;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\WhatsAppCloud\Services\WhatsAppCloudDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

it('logs the Meta error when a WhatsApp send is rejected', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $workspace = app(WorkspaceResolver::class)->current($user);
    $account = ChannelAccount::query()->create([
        'workspace_id' => $workspace->id, 'provider' => 'whatsapp', 'name' => 'Shop WhatsApp', 'status' => 'connected',
        'credentials' => ['access_token' => 'expired-token'], 'webhook_verify_token' => 'x',
        'provider_account_id' => 'waba-1', 'provider_phone_id' => 'phone-1', 'connected_at' => now(),
    ]);

    Http::fake(['graph.facebook.com/*' => Http::response(['error' => [
        'message' => 'Error validating access token: Session has expired.', 'code' => 190, 'error_subcode' => 463,
    ]], 401)]);
    Log::spy();

    $result = app(WhatsAppCloudDriver::class)->sendMessage($account, ['to' => '8801700000000'], ['type' => 'text', 'text' => 'Hi']);

    expect($result['ok'])->toBeFalse()->and($result['error_code'])->toBe(190);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'WhatsApp send failed.'
        && $context['channel_account_id'] === $account->id
        && $context['http_status'] === 401
        && $context['error_code'] === 190)->once();
});
