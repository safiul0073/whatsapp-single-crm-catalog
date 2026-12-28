<?php

use App\Models\User;
use App\Modules\Commerce\Mail\LiveChatMail;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesOfferTemplate;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\Inbox\Models\Message;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('local');
    Event::fake([LiveSalesChatEvent::class]);
    config(['sanctum.stateful' => ['owner.test']]);
    $this->withHeader('Origin', 'https://owner.test');
    $access = Mockery::mock(SubscriptionAccessService::class)->makePartial();
    $access->shouldReceive('canUseServices')->andReturn(true);
    $access->shouldReceive('assertActiveForUse')->andReturnNull();
    $access->shouldReceive('currentForWorkspace')->andReturn(null);
    app()->instance(SubscriptionAccessService::class, $access);

    $this->owner = User::factory()->create();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'owner_id' => $this->owner->id]);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active', 'owner_id' => User::factory()->create()->id]);
    StoreOrderSetting::forWorkspace($this->store->id)->update(['currency' => 'USD']);
    foreach ([$this->store, $this->other] as $store) {
        StoreDomain::query()->create(['workspace_id' => $store->id, 'host' => $store->slug.'.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    }
    $this->url = "/api/v1/owner/workspaces/{$this->store->id}";
    $this->actingAs($this->owner->fresh(), 'web');
});

/** A website chat: answering it sends nothing outside this app. */
function ownerChat(Workspace $store, string $name, array $more = []): Conversation
{
    $contact = Contact::query()->create(['workspace_id' => $store->id, 'name' => $name, 'phone' => '+88017'.fake()->unique()->numberBetween(10000000, 99999999)]);
    $chat = Conversation::query()->create(['workspace_id' => $store->id, 'provider' => 'website_widget', 'contact_id' => $contact->id, 'status' => 'open', 'labels' => [], 'last_message_at' => now(), ...$more]);
    Message::query()->create(['workspace_id' => $store->id, 'provider' => 'website_widget', 'conversation_id' => $chat->id, 'contact_id' => $contact->id, 'direction' => 'inbound', 'type' => 'text', 'body' => "Hello from {$name}", 'status' => 'received', 'payload' => ['access_token' => 'hidden-token']]);

    return $chat;
}

function ownerVisitor(Workspace $store): StorefrontVisitor
{
    return StorefrontVisitor::query()->create(['workspace_id' => $store->id, 'visitor_key' => (string) Str::uuid(), 'first_seen_at' => now(), 'last_seen_at' => now()]);
}

it('reads, answers and marks inbox chats of this store', function (): void {
    $chat = ownerChat($this->store, 'Rahim');
    $hidden = ownerChat($this->other, 'Hidden');

    $list = $this->getJson("{$this->url}/inbox/conversations")->assertOk()->assertJsonCount(1, 'conversations')->assertJsonPath('conversations.0.unread_count', 1);
    expect($list->getContent())->not->toContain('hidden-token');
    $thread = $this->getJson("{$this->url}/inbox/conversations/{$chat->id}")->assertOk()->assertJsonPath('messages.0.body', 'Hello from Rahim');
    expect($thread->getContent())->not->toContain('hidden-token');
    $this->postJson("{$this->url}/inbox/conversations/{$chat->id}/read")->assertOk();
    $this->getJson("{$this->url}/inbox/conversations?status=unread")->assertOk()->assertJsonCount(0, 'conversations');
    $this->postJson("{$this->url}/inbox/conversations/{$chat->id}/messages", [])->assertUnprocessable();
    $this->post("{$this->url}/inbox/conversations/{$chat->id}/messages", ['body' => 'Hi', 'attachment' => UploadedFile::fake()->image('shirt.jpg')], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('message.attachment.type', 'image');
    $this->postJson("{$this->url}/inbox/conversations/{$chat->id}/ai-pause", ['paused' => true])->assertOk()->assertJsonPath('conversation.ai_paused', true);
    $this->getJson("{$this->url}/inbox/conversations/{$chat->id}/crm")->assertOk()->assertJsonPath('data.contact.name', 'Rahim');
    $this->postJson("{$this->url}/inbox/contacts/{$chat->contact_id}/conversation", ['provider' => 'website_widget'])->assertOk()->assertJsonPath('data.conversation_id', $chat->id);
    $this->getJson("{$this->url}/inbox/conversations/{$chat->id}/products")->assertOk()->assertJsonPath('catalog.connected', false);

    foreach (['', '/crm', '/products'] as $path) {
        $this->getJson("{$this->url}/inbox/conversations/{$hidden->id}{$path}")->assertNotFound();
    }
    $this->postJson("{$this->url}/inbox/conversations/{$hidden->id}/messages", ['body' => 'x'])->assertNotFound();
    $this->postJson("{$this->url}/inbox/contacts/{$hidden->contact_id}/conversation")->assertNotFound();
});

it('shows staff only the chats given to them', function (): void {
    $staff = User::factory()->create();
    $role = WorkspaceRole::query()->create(['workspace_id' => $this->store->id, 'name' => 'Agent', 'is_system' => false]);
    foreach (['inbox.assigned_only', 'commerce.products.view', 'inbox.reply'] as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $this->store->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $this->store->members()->attach($staff, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);
    ownerChat($this->store, 'Mine', ['assigned_to' => $staff->id]);
    $notMine = ownerChat($this->store, 'Not mine');
    $this->actingAs($staff->fresh(), 'web');

    $this->getJson("{$this->url}/inbox/conversations")->assertOk()->assertJsonCount(1, 'conversations');
    $this->getJson("{$this->url}/inbox/conversations/{$notMine->id}")->assertNotFound();
    $this->getJson("{$this->url}/inbox/conversations/{$notMine->id}/products")->assertNotFound();
    $this->postJson("{$this->url}/inbox/conversations/{$notMine->id}/products", ['variant_id' => 1])->assertForbidden();
    $this->getJson("{$this->url}/live-chat")->assertForbidden();
    $this->postJson("{$this->url}/live-chat/offer-templates", ['title' => 'Eid', 'body' => 'Save'])->assertForbidden();
});

it('chats with store visitors, keeps who they are and sends offers', function (): void {
    Mail::fake();
    $visitor = ownerVisitor($this->store);
    $product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Shirt', 'slug' => 'shirt', 'sku' => 'shirt', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 20]);
    $variant = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $product->id, 'sku' => 'shirt-m', 'meta_retailer_id' => 'shirt-m', 'size' => 'M', 'price' => 20, 'stock_quantity' => 5, 'status' => 'active']);
    $url = "{$this->url}/live-chat/{$visitor->id}";

    $this->postJson("{$url}/chat", ['body' => 'Can I help?'])->assertCreated();
    $this->post("{$url}/chat", ['file' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])->assertCreated();
    $messages = $this->getJson("{$url}/chat")->assertOk()->assertJsonPath('data.thread.messages.0.body', 'Can I help?')->json('data.thread.messages');
    expect($messages[1]['file_url'])->toBe("{$this->url}/live-chat/files/{$messages[1]['id']}");
    $this->get($messages[1]['file_url'])->assertOk();

    $this->postJson("{$url}/contact", ['name' => 'Rahim', 'email' => 'rahim@example.com'])->assertCreated()->assertJsonPath('data.name', 'Rahim');
    $this->postJson("{$url}/categories", ['name' => 'VIP', 'on' => true])->assertOk()->assertJsonPath('data.0.name', 'VIP');
    $this->getJson("{$this->url}/live-chat/conversations")->assertOk()->assertJsonPath('conversations.0.customer', 'Rahim');
    $this->postJson("{$url}/products", ['product_ids' => [$product->id]])->assertCreated();
    $offer = ['kind' => 'cart', 'items' => [['variant_id' => $variant->id, 'quantity' => 2]], 'discount_type' => 'percentage', 'discount_value' => '10', 'discount_minutes' => 60];
    $this->postJson("{$url}/offers/preview", $offer)->assertOk()->assertJsonPath('data.total', '36.00');
    $this->postJson("{$url}/offers", $offer)->assertCreated();
    $this->getJson("{$this->url}/live-chat/discounts")->assertOk()->assertJsonPath('data.0.discount', '4.00')->assertJsonPath('data.0.percent', '10')->assertJsonPath('data.0.customer', 'Rahim');
    $this->postJson("{$url}/email", ['subject' => 'Your shirt', 'message' => 'Hello'])->assertCreated();
    Mail::assertQueued(LiveChatMail::class);
    $this->postJson("{$url}/help", ['type' => 'how_to_order'])->assertCreated();
    $this->postJson("{$url}/assist/invite")->assertOk()->assertJsonPath('data.status', 'invited');
    $reply = $this->postJson("{$this->url}/live-chat/quick-replies", ['title' => 'Hi', 'body' => 'Hello there'])->assertCreated()->json('data.id');
    $this->deleteJson("{$this->url}/live-chat/quick-replies/{$reply}")->assertOk();
});

it('keeps offer templates for the owner web and the seller app', function (string $path): void {
    $url = str_replace('{store}', (string) $this->store->id, $path);
    $id = $this->postJson($url, ['title' => 'Eid', 'body' => 'Save {discount}'])->assertCreated()->json('data.id');
    $this->putJson("{$url}/{$id}", ['title' => 'Eid sale', 'body' => 'Save {discount}'])->assertOk();
    $this->getJson("{$this->url}/live-chat")->assertOk()->assertJsonPath('data.offer_templates.0.id', null)->assertJsonPath('data.offer_templates.3.title', 'Eid sale');
    $foreign = LiveSalesOfferTemplate::query()->create(['workspace_id' => $this->other->id, 'title' => 'Other', 'body' => 'Other']);
    $this->putJson("{$url}/{$foreign->id}", ['title' => 'Mine', 'body' => 'Mine'])->assertNotFound();
    $this->deleteJson("{$url}/{$foreign->id}")->assertNotFound();
    $this->deleteJson("{$url}/{$id}")->assertOk();
    $this->getJson("/api/v1/mobile/workspaces/{$this->store->id}/live-sales/offer-templates")->assertOk()->assertJsonCount(3, 'data');
})->with(['/api/v1/owner/workspaces/{store}/live-chat/offer-templates', '/api/v1/mobile/workspaces/{store}/live-sales/offer-templates']);

it('calls a visitor, and sends no signals before they answer', function (): void {
    $visitor = ownerVisitor($this->store);
    $url = "{$this->url}/live-chat/{$visitor->id}/calls";
    $call = $this->postJson($url, ['media' => 'audio'])->assertCreated()->assertJsonPath('data.status', 'ringing')->json('data.id');
    $this->postJson("{$url}/{$call}/signal", ['type' => 'offer', 'payload' => ['type' => 'offer', 'sdp' => 'v=0']])->assertConflict();
    $this->postJson("{$url}/{$call}/ping", ['after' => 0])->assertOk()->assertJsonPath('data.signals', []);
    $this->postJson("{$url}/{$call}/end")->assertOk();
    $this->getJson("{$this->url}/live-chat/ringing")->assertOk()->assertJsonPath('data', []);
});

it('keeps live chats inside their store', function (): void {
    $hidden = ownerVisitor($this->other);
    foreach (['chat', 'profile'] as $path) {
        $this->getJson("{$this->url}/live-chat/{$hidden->id}/{$path}")->assertNotFound();
    }
    foreach (['chat' => ['body' => 'x'], 'contact' => ['name' => 'x', 'email' => 'x@example.com'], 'help' => ['type' => 'how_to_order'], 'assist/invite' => [], 'calls' => ['media' => 'audio']] as $path => $body) {
        $this->postJson("{$this->url}/live-chat/{$hidden->id}/{$path}", $body)->assertNotFound();
    }
    expect(LiveSalesMessage::query()->count())->toBe(0);
});
