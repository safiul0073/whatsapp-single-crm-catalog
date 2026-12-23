<?php

use App\Models\User;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\Inbox\Models\Message;
use App\Modules\Inbox\Services\InboxService;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\WhatsAppCloud\Services\WhatsAppCloudDriver;
use App\Modules\WhatsAppCloud\Services\WhatsAppReadinessChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create(['email_verified_at' => now()]);
    $workspace = app(WorkspaceResolver::class)->current($this->user);
    $this->channel = ChannelAccount::query()->create([
        'workspace_id' => $workspace->id, 'provider' => 'whatsapp', 'name' => 'Shop WhatsApp', 'status' => 'connected',
        'credentials' => ['access_token' => 'token'], 'webhook_verify_token' => 'x',
        'provider_account_id' => 'waba-1', 'provider_phone_id' => 'phone-1', 'connected_at' => now(),
    ]);
    $contact = Contact::query()->create(['workspace_id' => $workspace->id, 'name' => 'Customer', 'phone' => '+8801876150613']);
    $conversation = Conversation::query()->create([
        'workspace_id' => $workspace->id, 'channel_account_id' => $this->channel->id, 'provider' => 'whatsapp',
        'provider_conversation_id' => $contact->phone, 'contact_id' => $contact->id, 'status' => 'open', 'labels' => [],
    ]);
    $this->message = Message::query()->create([
        'workspace_id' => $workspace->id, 'channel_account_id' => $this->channel->id, 'provider' => 'whatsapp',
        'conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'direction' => 'outbound',
        'type' => 'text', 'body' => 'Hello', 'status' => 'sent', 'provider_message_id' => 'wamid.1',
    ]);
});

/**
 * @param  array<string, mixed>  $status
 */
function whatsAppStatusWebhook(array $status): array
{
    return ['entry' => [['changes' => [['field' => 'messages', 'value' => ['statuses' => [$status]]]]]]];
}

function unpaidBillStatus(string $id = 'wamid.1'): array
{
    return ['id' => $id, 'status' => 'failed', 'recipient_id' => '8801876150613', 'errors' => [[
        'code' => 131042, 'title' => 'Business eligibility payment issue',
        'error_data' => ['details' => 'Message failed to send because your WhatsApp Business account has unsettled payments.'],
        'href' => 'https://business.facebook.com/billing_hub/accounts/details/',
    ]]];
}

it('saves Meta\'s failure reason on the message and shows it in the inbox', function () {
    app(WhatsAppCloudDriver::class)->processWebhook($this->channel, whatsAppStatusWebhook(unpaidBillStatus()));

    $message = $this->message->fresh();
    expect($message->status->value)->toBe('failed')
        ->and(data_get($message->payload, 'delivery_error.code'))->toBe('131042')
        ->and(data_get($message->payload, 'delivery_error.message'))->toContain('unpaid bill');

    $format = new ReflectionMethod(InboxService::class, 'formatMessage');
    expect($format->invoke(app(InboxService::class), $message)['error'])->toContain('unpaid bill')
        ->toContain('has unsettled payments. (code 131042)');
});

it('flags the unpaid Meta bill on the channel until a paid message is delivered', function () {
    $driver = app(WhatsAppCloudDriver::class);
    $driver->processWebhook($this->channel, whatsAppStatusWebhook(unpaidBillStatus()));

    expect(data_get($this->channel->fresh()->settings, 'payment_issue.details'))->toContain('unsettled payments');

    $driver->processWebhook($this->channel->fresh(), whatsAppStatusWebhook(['id' => 'wamid.2', 'status' => 'delivered', 'pricing' => ['category' => 'service']]));
    expect(data_get($this->channel->fresh()->settings, 'payment_issue'))->not->toBeNull();

    $driver->processWebhook($this->channel->fresh(), whatsAppStatusWebhook(['id' => 'wamid.3', 'status' => 'delivered', 'pricing' => ['category' => 'authentication']]));
    expect(data_get($this->channel->fresh()->settings, 'payment_issue'))->toBeNull();
});

it('blocks the payment readiness step while Meta reports an unpaid bill', function () {
    app(WhatsAppCloudDriver::class)->processWebhook($this->channel, whatsAppStatusWebhook(unpaidBillStatus()));

    Http::fake(['graph.facebook.com/*' => Http::response(['id' => 'x', 'primary_funding_id' => 'card-1', 'data' => [['id' => 'app']]])]);

    $payment = collect(app(WhatsAppReadinessChecker::class)->check($this->channel->fresh())['items'])->firstWhere('key', 'payment');

    expect($payment['state'])->toBe('blocked')
        ->and($payment['detail'])->toContain('unsettled payments')
        ->and($payment['link'])->toBe('https://business.facebook.com/billing_hub/accounts/details/');
});
