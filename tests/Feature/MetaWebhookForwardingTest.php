<?php

use App\Models\User;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MarketingChannels\Models\ChannelWebhookEvent;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\MetaSocial\Jobs\ForwardMetaWebhookJob;
use App\Modules\MetaSocial\Services\MetaSocialSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const FORWARD_SECRET = 'shared-meta-app-secret';

function forwardingPage(string $pageId = 'local-page'): ChannelAccount
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $workspace = app(WorkspaceResolver::class)->current($user);

    return ChannelAccount::query()->create([
        'workspace_id' => $workspace->id,
        'provider' => 'messenger',
        'name' => 'Page',
        'status' => 'connected',
        'credentials' => ['access_token' => 'page-token'],
        'webhook_verify_token' => 'shared-hook',
        'provider_account_id' => $pageId,
        'settings' => [],
        'connected_at' => now(),
    ]);
}

/**
 * @param  list<string>  $pageIds
 */
function forwardingBody(array $pageIds): string
{
    return json_encode([
        'object' => 'page',
        'entry' => array_map(fn (string $id): array => [
            'id' => $id,
            'time' => 1710000000,
            'messaging' => [['sender' => ['id' => '111'], 'recipient' => ['id' => $id], 'timestamp' => 1710000001, 'message' => ['mid' => 'mid-'.$id, 'text' => 'Hi']]],
        ], $pageIds),
    ]);
}

function postForwardingWebhook(string $body, ?string $signature = null, array $headers = []): TestResponse
{
    return test()->call('POST', '/webhooks/meta/shared-hook', [], [], [], array_merge([
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $signature ?? 'sha256='.hash_hmac('sha256', $body, FORWARD_SECRET),
    ], $headers), $body);
}

beforeEach(function (): void {
    Queue::fake([ForwardMetaWebhookJob::class]);
    Http::fake(['graph.facebook.com/*' => Http::response(['first_name' => 'Rafi'])]);
    config(['app.url' => 'https://app.fashionfiest.test', 'services.meta.webhook_signature' => 'enforce']);
    app(MetaSocialSettingsService::class)->update([
        'meta_social_app_secret' => FORWARD_SECRET,
        'meta_social_webhook_forward_urls' => "https://app.aaafashionwear.test\nhttps://app.fashionfiest.test\nhttp://insecure.test",
    ]);
});

it('keeps events for its own pages and does not forward them', function (): void {
    $account = forwardingPage();

    postForwardingWebhook(forwardingBody(['local-page']))->assertOk();

    expect(ChannelWebhookEvent::query()->where('channel_account_id', $account->id)->count())->toBe(1);
    Queue::assertNotPushed(ForwardMetaWebhookJob::class);
});

it('forwards events for pages it does not have, with the body and signature unchanged', function (): void {
    forwardingPage();
    $body = forwardingBody(['remote-page']);
    $signature = 'sha256='.hash_hmac('sha256', $body, FORWARD_SECRET);

    postForwardingWebhook($body, $signature)->assertOk();

    expect(ChannelWebhookEvent::query()->count())->toBe(0);
    Queue::assertPushed(ForwardMetaWebhookJob::class, 1);
    Queue::assertPushed(ForwardMetaWebhookJob::class, fn (ForwardMetaWebhookJob $job): bool => $job->baseUrl === 'https://app.aaafashionwear.test'
        && $job->token === 'shared-hook'
        && $job->body === $body
        && $job->signature === $signature);
});

it('keeps local entries and forwards the rest of a mixed batch', function (): void {
    $account = forwardingPage();

    postForwardingWebhook(forwardingBody(['local-page', 'remote-page']))->assertOk();

    $event = ChannelWebhookEvent::query()->where('channel_account_id', $account->id)->sole();
    expect(collect($event->payload['entry'])->pluck('id')->all())->toBe(['local-page']);
    Queue::assertPushed(ForwardMetaWebhookJob::class, 1);
});

it('never forwards a webhook that was already forwarded', function (): void {
    forwardingPage();

    postForwardingWebhook(forwardingBody(['remote-page']), null, ['HTTP_X_META_FORWARDED' => '1'])->assertOk();

    Queue::assertNotPushed(ForwardMetaWebhookJob::class);
    expect(ChannelWebhookEvent::query()->count())->toBe(0);
});

it('forwards even when no local account uses the token', function (): void {
    postForwardingWebhook(forwardingBody(['remote-page']))->assertOk();

    Queue::assertPushed(ForwardMetaWebhookJob::class, 1);
});

it('returns 404 for an unknown token when forwarding is off', function (): void {
    app(MetaSocialSettingsService::class)->update(['meta_social_webhook_forward_urls' => '']);

    postForwardingWebhook(forwardingBody(['remote-page']))->assertNotFound();
});

it('does not forward a webhook with a bad signature', function (): void {
    forwardingPage();

    postForwardingWebhook(forwardingBody(['remote-page']), 'sha256=bad')->assertForbidden();
    Queue::assertNotPushed(ForwardMetaWebhookJob::class);
});

it('does not forward unsigned bodies when no local account can check them', function (): void {
    postForwardingWebhook(forwardingBody(['remote-page']), 'sha256=bad')->assertNotFound();

    Queue::assertNotPushed(ForwardMetaWebhookJob::class);
});

it('posts the raw body and signature to the other platform', function (): void {
    Http::fake(['app.aaafashionwear.test/*' => Http::response('', 200)]);
    $body = forwardingBody(['remote-page']);

    (new ForwardMetaWebhookJob('https://app.aaafashionwear.test', 'shared-hook', $body, 'sha256=abc'))->handle();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://app.aaafashionwear.test/webhooks/meta/shared-hook'
        && $request->body() === $body
        && $request->header('X-Hub-Signature-256') === ['sha256=abc']
        && $request->header('X-Meta-Forwarded') === ['1']);
});

it('fails the job so it retries when the other platform errors', function (): void {
    Http::fake(['app.aaafashionwear.test/*' => Http::response('', 500)]);

    (new ForwardMetaWebhookJob('https://app.aaafashionwear.test', 'shared-hook', '{}', 'sha256=abc'))->handle();
})->throws(RuntimeException::class);
