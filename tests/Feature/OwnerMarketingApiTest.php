<?php

use App\Models\User;
use App\Modules\Automations\Models\Automation;
use App\Modules\AutoReplies\Models\AutoReplyRule;
use App\Modules\Campaigns\Jobs\PrepareCampaignRecipientsJob;
use App\Modules\Campaigns\Models\Campaign;
use App\Modules\Chatbots\Models\Chatbot;
use App\Modules\Chatbots\Models\ChatbotWidget;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Contacts\Models\Contact;
use App\Modules\KnowledgeBases\Jobs\IndexKnowledgeBaseSourceJob;
use App\Modules\KnowledgeBases\Models\KnowledgeBase;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\Media\Models\Media;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use App\Modules\PlansSubscriptions\Services\PlanLimitService;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('local');
    Queue::fake();
    Http::preventStrayRequests();
    config(['sanctum.stateful' => ['owner.test']]);
    $this->withHeader('Origin', 'https://owner.test');
    $access = Mockery::mock(SubscriptionAccessService::class)->makePartial();
    $access->shouldReceive('canUseServices')->andReturn(true);
    $access->shouldReceive('assertActiveForUse')->andReturnNull();
    $access->shouldReceive('currentForWorkspace')->andReturn(null);
    app()->instance(SubscriptionAccessService::class, $access);
    $limits = Mockery::mock(PlanLimitService::class)->makePartial();
    $limits->shouldReceive('allows', 'withinLimit', 'featureEnabled')->andReturn(true);
    $limits->shouldReceive('reached')->andReturn(false);
    $limits->shouldReceive('consume', 'ensurePlatformAiCredits', 'consumePlatformAiCredits')->andReturnNull();
    app()->instance(PlanLimitService::class, $limits);

    $this->owner = User::factory()->create();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'owner_id' => $this->owner->id]);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active', 'owner_id' => $this->owner->id]);
    StoreOrderSetting::forWorkspace($this->store->id)->update(['currency' => 'USD']);
    $this->url = "/api/v1/owner/workspaces/{$this->store->id}";
    $this->channel = ChannelAccount::query()->create(['workspace_id' => $this->store->id, 'provider' => 'whatsapp', 'name' => 'Shop number', 'status' => 'connected', 'provider_account_id' => 'waba-1', 'provider_channel_id' => 'phone-1', 'credentials' => ['access_token' => 'hidden-token']]);
    $this->actingAs($this->owner->fresh(), 'web');
});

function ownerCampaign(array $more = []): array
{
    return ['name' => 'Eid offer', 'channel_account_id' => test()->channel->id, 'message_type' => 'custom', 'type' => 'broadcast', 'audience_type' => 'imported', 'audience_ids' => [], 'message_body' => 'Hi {{first_name}}', 'schedule' => 'draft', ...$more];
}

it('plans, sends, stops and copies a campaign', function (): void {
    Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Rina', 'phone' => '+8801711111111', 'opt_in_status' => 'subscribed']);
    Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Blocked', 'phone' => '+8801711111112', 'blocked_at' => now()]);

    $this->getJson("{$this->url}/campaigns/create")->assertOk()->assertJsonPath('data.channels.0.name', 'Shop number')->assertDontSee('hidden-token');
    $this->postJson("{$this->url}/campaigns/audience", ['channel_account_id' => $this->channel->id, 'audience_type' => 'imported'])->assertOk()
        ->assertJsonPath('data.total', 2)->assertJsonPath('data.skipped.blocked', 1);

    $id = $this->postJson("{$this->url}/campaigns", ownerCampaign())->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
    Queue::assertNotPushed(PrepareCampaignRecipientsJob::class);
    $this->postJson("{$this->url}/campaigns/{$id}/pause")->assertConflict();

    $this->putJson("{$this->url}/campaigns/{$id}", ownerCampaign(['name' => 'Eid offer 2', 'schedule' => 'later', 'send_date' => '2030-05-01', 'send_time' => '10:00', 'timezone' => 'Asia/Dhaka']))->assertOk()->assertJsonPath('data.status', 'scheduled');
    Queue::assertPushed(PrepareCampaignRecipientsJob::class, 1);
    $this->getJson("{$this->url}/campaigns/{$id}/edit")->assertOk()->assertJsonPath('data.name', 'Eid offer 2')->assertJsonPath('data.scheduled_at', '2030-05-01T04:00:00+00:00');
    $this->getJson("{$this->url}/campaigns/{$id}/report")->assertOk()->assertJsonPath('meta.campaign.name', 'Eid offer 2')->assertJsonPath('meta.campaign.summary.total_recipients', 0);
    $this->postJson("{$this->url}/campaigns/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson("{$this->url}/campaigns/{$id}/duplicate")->assertCreated();
    $this->get("{$this->url}/campaigns/{$id}/export")->assertOk();
    $this->getJson("{$this->url}/campaigns")->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('meta.stats.campaigns', 2);
    $this->deleteJson("{$this->url}/campaigns/{$id}")->assertOk();
    expect(Campaign::query()->find($id))->toBeNull();
});

it('refuses a campaign on a channel of another store', function (): void {
    $channel = ChannelAccount::query()->create(['workspace_id' => $this->other->id, 'provider' => 'whatsapp', 'name' => 'Other', 'status' => 'connected', 'provider_account_id' => 'waba-2']);

    $this->postJson("{$this->url}/campaigns", ownerCampaign(['channel_account_id' => $channel->id]))->assertNotFound();
    $this->postJson("{$this->url}/campaigns/audience", ['channel_account_id' => $channel->id, 'audience_type' => 'imported'])->assertNotFound();
});

it('writes, edits and removes a message template', function (): void {
    $payload = ['provider' => 'whatsapp', 'name' => 'order_ready', 'language' => 'en_US', 'category' => 'utility', 'header' => ['type' => 'text', 'text' => 'Good news'], 'body' => 'Hello {{full_name}}, your order {{custom.order_id}} is ready.', 'body_examples' => ['full_name' => 'Rina', 'custom.order_id' => 'A-1'], 'footer' => ['text' => 'Thank you'], 'buttons' => [['type' => 'url', 'text' => 'See order', 'url' => 'https://shop.test/orders']]];
    $id = $this->postJson("{$this->url}/templates", $payload)->assertCreated()->json('data.id');

    $this->postJson("{$this->url}/templates", $payload)->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->getJson("{$this->url}/templates/{$id}/edit")->assertOk()->assertJsonPath('data.header.text', 'Good news')->assertJsonPath('data.footer', 'Thank you')
        ->assertJsonPath('data.body_examples', ['full_name' => 'Rina', 'custom.order_id' => 'A-1'])->assertJsonPath('data.buttons.0.type', 'url')->assertJsonPath('data.on_whatsapp', false);
    $this->putJson("{$this->url}/templates/{$id}", [...$payload, 'body' => 'Hello {{full_name}}, it is ready.'])->assertOk();
    $this->getJson("{$this->url}/templates?search=order")->assertOk()->assertJsonPath('meta.stats.total', 1)->assertJsonPath('meta.accounts.0.name', 'Shop number')->assertDontSee('hidden-token');
    $this->deleteJson("{$this->url}/templates/{$id}")->assertOk();
});

it('refuses a template picture another person uploaded', function (): void {
    $media = Media::query()->create(['name' => 'x', 'file_name' => 'x.jpg', 'original_name' => 'x.jpg', 'mime_type' => 'image/jpeg', 'extension' => 'jpg', 'type' => 'image', 'size' => 1, 'disk' => 'public', 'path' => 'media/x.jpg', 'uploaded_by' => User::factory()->create()->id]);

    $this->postJson("{$this->url}/templates", ['provider' => 'whatsapp', 'name' => 'picture', 'language' => 'en', 'category' => 'marketing', 'header' => ['type' => 'image', 'media_id' => $media->id], 'body' => 'Look at this offer today.'])
        ->assertUnprocessable()->assertJsonValidationErrors('header.media_id');
});

it('builds, tests and turns an automation on and off', function (): void {
    $nodes = [
        ['id' => 'a', 'type' => 'trigger', 'kind' => 'keyword_matched', 'label' => 'Keyword', 'x' => 1, 'y' => 1, 'data' => ['keyword' => 'price'], 'ports' => [['id' => 'default', 'direction' => 'output']]],
        ['id' => 'b', 'type' => 'action', 'kind' => 'send_whatsapp_message', 'label' => 'Reply', 'x' => 1, 'y' => 1, 'data' => ['body' => 'Hello'], 'ports' => [['id' => 'input', 'direction' => 'input'], ['id' => 'default', 'direction' => 'output']]],
    ];
    $edges = [['id' => 'e', 'sourceNodeId' => 'a', 'sourcePortId' => 'default', 'targetNodeId' => 'b', 'targetPortId' => 'input']];
    $payload = ['name' => 'Price help', 'description' => null, 'nodes' => json_encode($nodes), 'edges' => json_encode($edges), 'activate' => false];

    $id = $this->postJson("{$this->url}/automations", $payload)->assertCreated()->json('data.id');
    $this->getJson("{$this->url}/automations/{$id}/edit")->assertOk()->assertJsonCount(2, 'data.nodes')->assertJsonPath('data.edges.0.sourceNodeId', 'a');
    $this->patchJson("{$this->url}/automations/{$id}/toggle")->assertOk()->assertJsonPath('data.is_active', true);
    $this->putJson("{$this->url}/automations/{$id}", [...$payload, 'nodes' => json_encode([$nodes[0]]), 'edges' => '[]', 'activate' => true])->assertUnprocessable()->assertJsonValidationErrors('activate');
    $this->postJson("{$this->url}/automations/test-flow", ['nodes' => $nodes, 'edges' => $edges, 'message' => 'price?'])->assertOk()->assertJsonPath('data.completed', true)->assertJsonCount(2, 'data.steps');
    $this->getJson("{$this->url}/automations/builder")->assertOk()->assertJsonStructure(['data' => ['pipelines', 'tags', 'agents', 'chatbots', 'templates', 'can_use_ai']]);
    $this->getJson("{$this->url}/automations")->assertOk()->assertJsonPath('data.0.steps', 2)->assertJsonPath('meta.stats.active', 1);
    $this->deleteJson("{$this->url}/automations/{$id}")->assertOk();
});

it('does not turn on an automation without an action', function (): void {
    $automation = Automation::query()->create(['workspace_id' => $this->store->id, 'name' => 'Empty', 'nodes' => [], 'edges' => [], 'is_active' => false]);

    $this->patchJson("{$this->url}/automations/{$automation->id}/toggle")->assertUnprocessable();
    expect($automation->fresh()->is_active)->toBeFalse();
});

it('saves text and file auto replies', function (): void {
    $id = $this->postJson("{$this->url}/auto-replies", ['name' => 'Prices', 'trigger_type' => 'keyword', 'trigger_value' => 'price, cost', 'match_type' => 'contains', 'reply_type' => 'text', 'reply_text' => 'See our shop', 'priority' => 5, 'is_active' => true])->assertCreated()->json('data.id');
    $file = $this->postJson("{$this->url}/auto-replies/files", ['file' => UploadedFile::fake()->create('menu.pdf', 20, 'application/pdf')])->assertCreated()->json('data');
    $this->putJson("{$this->url}/auto-replies/{$id}", ['name' => 'Menu', 'trigger_type' => 'fallback', 'reply_type' => 'media', 'media_id' => $file['id'], 'media_caption' => 'Our menu', 'is_active' => true])->assertOk();
    $this->getJson("{$this->url}/auto-replies/{$id}/edit")->assertOk()->assertJsonPath('data.media_id', $file['id'])->assertJsonPath('data.media_caption', 'Our menu')->assertJsonPath('data.trigger_value', null);
    $this->getJson("{$this->url}/auto-replies/create")->assertOk()->assertJsonPath('data.files.0.name', 'menu.pdf');
    $this->patchJson("{$this->url}/auto-replies/{$id}/toggle")->assertOk()->assertJsonPath('data.is_active', false);
    $this->deleteJson("{$this->url}/auto-replies/{$id}")->assertOk();
    expect(AutoReplyRule::query()->count())->toBe(0);
});

it('manages chatbots, website chats and AI replies', function (): void {
    $base = KnowledgeBase::query()->create(['workspace_id' => $this->store->id, 'name' => 'Shop facts', 'status' => 'ready', 'visibility' => 'workspace', 'settings' => []]);
    $foreign = KnowledgeBase::query()->create(['workspace_id' => $this->other->id, 'name' => 'Secret', 'status' => 'ready', 'visibility' => 'workspace', 'settings' => []]);
    $payload = ['name' => 'Helper', 'persona' => 'Help shoppers politely.', 'greeting' => 'Hi', 'temperature' => 0.4, 'max_tokens' => 512, 'fallback_only_knowledge_base' => false, 'handoff_on_request' => true, 'handoff_on_unsure' => false, 'is_active' => true, 'knowledge_bases' => [$base->id]];

    $this->postJson("{$this->url}/chatbots", [...$payload, 'knowledge_bases' => [$foreign->id]])->assertUnprocessable();
    $id = $this->postJson("{$this->url}/chatbots", $payload)->assertCreated()->json('data.id');
    $this->getJson("{$this->url}/chatbots/{$id}")->assertOk()->assertJsonPath('data.knowledge_bases', [$base->id])->assertJsonPath('data.handoff_on_unsure', false)->assertDontSee('Secret');
    $this->postJson("{$this->url}/chatbots/{$id}/test", ['message' => 'Do you deliver?'])->assertOk()->assertJsonStructure(['data' => ['reply', 'handoff', 'sources']]);
    $this->postJson("{$this->url}/chatbots/persona", ['name' => 'Helper', 'instruction' => 'Friendly'])->assertOk()->assertJsonStructure(['data' => ['persona']]);
    $this->putJson("{$this->url}/chatbots/channels", ['channels' => ['whatsapp' => ['enabled' => true, 'chatbot_id' => $id]]])->assertOk();
    $this->getJson("{$this->url}/chatbots/channels")->assertOk()->assertJsonPath('data.channels.whatsapp.enabled', true)->assertJsonPath('data.channels.whatsapp.chatbot_id', $id);

    $widget = $this->postJson("{$this->url}/chatbots/widgets", ['name' => 'Site', 'chatbot_id' => $id, 'primary_color' => '#111111', 'position' => 'right', 'launcher_label' => 'Chat', 'allowed_domains' => "Shop.test\nshop.test", 'lead_fields' => ['name'], 'is_active' => true, 'automated_reply_enabled' => true])
        ->assertCreated()->assertJsonPath('data.allowed_domains', 'shop.test')->json('data.id');
    $this->getJson("{$this->url}/chatbots/widgets")->assertOk()->assertJsonPath('data.0.chatbot', 'Helper');
    $this->deleteJson("{$this->url}/chatbots/widgets/{$widget}")->assertOk();
    $this->patchJson("{$this->url}/chatbots/{$id}/toggle")->assertOk()->assertJsonPath('data.is_active', false);
    $this->deleteJson("{$this->url}/chatbots/{$id}")->assertOk();
});

it('fills a knowledge base', function (): void {
    $id = $this->postJson("{$this->url}/knowledge-bases", ['name' => 'Returns', 'description' => 'Rules'])->assertCreated()->json('data.id');
    $source = $this->postJson("{$this->url}/knowledge-bases/{$id}/sources", ['type' => 'faq', 'faq' => [['question' => 'Can I return?', 'answer' => 'Yes, in 7 days.']]])->assertCreated()->json('data.id');
    $this->postJson("{$this->url}/knowledge-bases/{$id}/sources", ['type' => 'file', 'file' => UploadedFile::fake()->create('rules.txt', 2, 'text/plain')])->assertCreated();
    Queue::assertPushed(IndexKnowledgeBaseSourceJob::class, 2);

    $this->getJson("{$this->url}/knowledge-bases/{$id}")->assertOk()->assertJsonPath('meta.base.sources', 2)->assertJsonPath('meta.total', 2)->assertDontSee('knowledge-bases/'.$id.'/');
    $this->postJson("{$this->url}/knowledge-base-sources/{$source}/reindex")->assertOk();
    $this->deleteJson("{$this->url}/knowledge-base-sources/{$source}")->assertOk();
    $this->putJson("{$this->url}/knowledge-bases/{$id}", ['name' => 'Return rules'])->assertOk();
    $this->getJson("{$this->url}/knowledge-bases?q=rules")->assertOk()->assertJsonPath('data.0.name', 'Return rules')->assertJsonPath('data.0.sources', 1);
    $this->deleteJson("{$this->url}/knowledge-bases/{$id}")->assertOk();
});

it('hides the records of the owner\'s other store', function (): void {
    $chatbot = Chatbot::query()->create(['workspace_id' => $this->other->id, 'name' => 'B', 'persona' => 'x', 'is_active' => true]);
    $base = KnowledgeBase::query()->create(['workspace_id' => $this->other->id, 'name' => 'K', 'status' => 'ready', 'visibility' => 'workspace', 'settings' => []]);
    $source = $base->sources()->create(['type' => 'text', 'title' => 'S', 'content' => 'x', 'status' => 'ready']);
    $widget = ChatbotWidget::query()->create(['workspace_id' => $this->other->id, 'chatbot_id' => $chatbot->id, 'name' => 'W', 'public_token' => 'tok', 'is_active' => true]);
    $template = MessageTemplate::query()->create(['workspace_id' => $this->other->id, 'provider' => 'whatsapp', 'name' => 't', 'language' => 'en', 'category' => 'utility', 'status' => 'approved', 'body' => 'x']);
    $automation = Automation::query()->create(['workspace_id' => $this->other->id, 'name' => 'A', 'nodes' => [], 'edges' => []]);
    $reply = AutoReplyRule::query()->create(['workspace_id' => $this->other->id, 'name' => 'R', 'trigger_type' => 'welcome', 'reply_type' => 'text', 'reply_text' => 'x', 'priority' => 1]);

    foreach (["chatbots/{$chatbot->id}", "knowledge-bases/{$base->id}", "templates/{$template->id}/edit", "automations/{$automation->id}/edit", "auto-replies/{$reply->id}/edit"] as $path) {
        $this->getJson("{$this->url}/{$path}")->assertNotFound();
    }
    foreach (["chatbots/{$chatbot->id}", "chatbots/widgets/{$widget->id}", "knowledge-bases/{$base->id}", "knowledge-base-sources/{$source->id}", "templates/{$template->id}", "automations/{$automation->id}", "auto-replies/{$reply->id}"] as $path) {
        $this->deleteJson("{$this->url}/{$path}")->assertNotFound();
    }
});

it('keeps marketing pages closed for staff without the permission', function (): void {
    $staff = User::factory()->create();
    $role = WorkspaceRole::query()->create(['workspace_id' => $this->store->id, 'name' => 'Reader', 'slug' => 'reader', 'is_system' => false]);
    WorkspaceRolePermission::query()->create(['workspace_id' => $this->store->id, 'workspace_role_id' => $role->id, 'permission_name' => 'campaigns.view']);
    $this->store->members()->attach($staff->id, ['workspace_role_id' => $role->id, 'role' => 'member', 'status' => 'active']);
    $this->actingAs($staff->fresh(), 'web');

    $this->getJson("{$this->url}/campaigns")->assertOk();
    $this->postJson("{$this->url}/campaigns", ownerCampaign())->assertForbidden();
    foreach (['templates', 'automations', 'auto-replies', 'chatbots', 'knowledge-bases', 'campaigns/create'] as $path) {
        $this->getJson("{$this->url}/{$path}")->assertForbidden();
    }
});
