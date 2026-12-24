<?php

use App\Models\User;
use App\Modules\Campaigns\Services\AudienceResolver;
use App\Modules\Commerce\Jobs\SendFollowUp;
use App\Modules\Commerce\Mail\FollowUpMail;
use App\Modules\Commerce\Models\FollowUp;
use App\Modules\Commerce\Models\FollowUpSetting;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\CustomerRetentionService;
use App\Modules\Commerce\Services\FollowUpService;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Services\ContactConsentService;
use App\Modules\Crm\Models\CrmTask;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\Inbox\Models\Message;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MarketingChannels\Services\ChannelManager;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use App\Modules\MessageTemplates\Models\MessageTemplateSubmission;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'storefront.platform_secret' => str_repeat('p', 40), 'cache.default' => 'array']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Queue::fake();
    Notification::fake();
    Mail::fake();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active']);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active']);
    foreach ([$this->store, $this->other] as $w) {
        StoreDomain::query()->create(['workspace_id' => $w->id, 'host' => $w->slug.'.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    }
    $this->headers = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost'];
    $this->product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Shirt', 'slug' => 'shirt', 'sku' => 'shirt', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 20]);
    $this->m = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $this->product->id, 'sku' => 'shirt-m', 'meta_retailer_id' => 'shirt-m', 'size' => 'M', 'price' => 20, 'stock_quantity' => 9, 'status' => 'active']);

    Schema::dropIfExists('users');
    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    (require database_path('migrations/2026_02_09_055051_create_permission_tables.php'))->up();
    (require app_path('Modules/Settings/Database/Migrations/2026_02_09_120000_create_settings_table.php'))->up();
    (require app_path('Modules/SystemNotifications/Database/Migrations/2026_03_29_000001_create_system_notifications_table.php'))->up();
    config(['webpush.database_connection' => 'sqlite', 'webpush.vapid.public_key' => 'public', 'webpush.vapid.private_key' => 'private']);
    (require database_path('migrations/2026_03_30_062644_create_push_subscriptions_table.php'))->up();
    (require app_path('Modules/Crm/Database/Migrations/2026_07_14_000001_create_crm_tables.php'))->up();
    Gate::before(fn ($user, $ability) => true);
    $this->agent = User::factory()->create();
    $this->store->update(['owner_id' => $this->agent->id]);
    WorkspaceMember::query()->create(['workspace_id' => $this->store->id, 'user_id' => $this->agent->id, 'role' => 'owner', 'is_active' => true]);
    $this->actingAs($this->agent);
    $this->travelTo(now()->setTime(12, 0));
    $this->maya = Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Maya Khan', 'phone' => '+14155550100', 'email' => 'maya@example.test']);
});

afterEach(function (): void {
    DB::disconnect('sqlite');
});

/** An order Maya, or someone else, got this many days ago. */
function delivered(object $test, int $days, ?Contact $contact = null, array $with = [], string $color = 'Black', int $quantity = 1): Order
{
    $order = Order::query()->create(['workspace_id' => $test->store->id, 'contact_id' => ($contact ?? $test->maya)->id, 'number' => 'ORD-'.Str::random(6), 'source' => 'storefront_checkout', 'status' => 'completed', 'currency' => 'USD', 'total' => 20, 'delivered_at' => now()->subDays($days), ...$with]);
    $order->items()->create(['workspace_id' => $test->store->id, 'variant_id' => $test->m->id, 'retailer_id' => 'shirt-m', 'product_name' => 'Shirt', 'attributes' => ['color' => $color], 'quantity' => $quantity, 'unit_price' => 20, 'line_total' => 20]);
    $order->forceFill(['created_at' => $with['created_at'] ?? now()->subDays($days + 5)])->save();

    return $order;
}

function followUpsOn(object $test, array $with = []): void
{
    FollowUpSetting::query()->updateOrCreate(['workspace_id' => $test->store->id], ['enabled' => true, 'first_channel' => 'email', ...$with]);
}

/** Runs the hourly check and the jobs it queues; returns what was recorded, as "day:status:reason". */
function runFollowUps(): array
{
    Queue::fake();
    app(FollowUpService::class)->queueDue();
    Queue::pushed(SendFollowUp::class)->each(fn (SendFollowUp $job) => $job->handle(app(FollowUpService::class)));

    return FollowUp::query()->orderBy('id')->get()->map(fn (FollowUp $f): string => $f->days.':'.$f->status.':'.($f->channel ?? $f->reason))->all();
}

it('sends nothing until the store turns follow-ups on, and never reaches back', function (): void {
    delivered($this, 3);
    expect(runFollowUps())->toBe([]);
    FollowUp::query()->delete();

    followUpsOn($this);
    delivered($this, 40, Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Old', 'email' => 'old@example.test']));
    expect(runFollowUps())->toBe(['3:sent:email'])->and(runFollowUps())->toBe(['3:sent:email']);
    Mail::assertQueued(FollowUpMail::class, 1);
    Mail::assertQueued(FollowUpMail::class, fn (FollowUpMail $mail): bool => $mail->hasTo('maya@example.test')
        && str_starts_with($mail->mailMessage, 'Hi Maya, your order ORD-')
        && str_contains($mail->headers()->text['List-Unsubscribe'], '/message-preferences/'.$this->maya->id)
        && str_contains($mail->render(), 'Stop these emails'));
});

it('sends offers only after a yes, and otherwise reminds the team', function (): void {
    followUpsOn($this);
    delivered($this, 30);
    expect(runFollowUps())->toBe(['30:task:no_consent']);
    Mail::assertNothingQueued();
    $task = CrmTask::query()->sole();
    expect($task->contact_id)->toBe($this->maya->id)->and($task->assigned_to)->toBe($this->agent->id)->and($task->title)->toStartWith('Day 30: ');

    app(ContactConsentService::class)->choose($this->maya, ['email' => true], ContactConsentService::BY_CUSTOMER);
    $this->travel(30)->days();
    expect(runFollowUps()[1])->toBe('60:sent:email');
    Mail::assertQueued(FollowUpMail::class, fn (FollowUpMail $mail): bool => $mail->products[0]['title'] === 'Shirt');
});

it('leaves people alone who said no, ordered again or were contacted that day', function (): void {
    followUpsOn($this);
    $consent = app(ContactConsentService::class);
    $consent->choose($this->maya, ['email' => true], ContactConsentService::BY_CUSTOMER);
    delivered($this, 30);
    delivered($this, 1, with: ['status' => 'paid', 'delivered_at' => null, 'created_at' => now()->subDay()]);

    $twice = Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Two', 'email' => 'two@example.test']);
    delivered($this, 3, $twice);
    delivered($this, 3, $twice);

    $no = Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'No', 'email' => 'no@example.test']);
    $consent->choose($no, ['email' => false, 'whatsapp' => false, 'app' => false], ContactConsentService::BY_CUSTOMER);
    delivered($this, 7, $no);

    expect(runFollowUps())->toEqualCanonicalizing(['30:skipped:ordered_again', '3:sent:email', '3:skipped:contacted_recently', '7:skipped:refused'])
        ->and(CrmTask::query()->count())->toBe(0);
});

it('keeps each channel choice, and a stop always wins', function (): void {
    $consent = app(ContactConsentService::class);
    $audience = app(AudienceResolver::class);
    expect($consent->marketing($this->maya))->toBe(['email' => false, 'whatsapp' => false, 'app' => false])
        ->and($consent->applyReply($this->maya, 'whatsapp', 'Please stop by the shop'))->toBeFalse();

    $this->maya->update(['opt_in_status' => 'subscribed']);
    expect($audience->sendability($this->maya, 'whatsapp'))->toBeNull()
        ->and($consent->applyReply($this->maya, 'whatsapp', ' STOP. '))->toBeTrue()
        ->and($audience->sendability($this->maya, 'whatsapp'))->toBe('opt_out')
        ->and($consent->allows($this->maya, 'whatsapp', marketing: false))->toBeFalse()
        ->and($consent->allows($this->maya, 'email'))->toBeTrue();

    // A box ticked at checkout, which anyone who knows the number could do, does not undo it.
    $consent->grantIfUnset($this->maya, ContactConsentService::BY_CHECKOUT);
    expect($consent->marketing($this->maya))->toBe(['email' => true, 'whatsapp' => false, 'app' => true])
        ->and($consent->applyReply($this->maya, 'whatsapp', 'start'))->toBeTrue()
        ->and($consent->allows($this->maya, 'whatsapp'))->toBeTrue();

    $this->maya->update(['blocked_at' => now()]);
    $consent->choose($this->maya, ['email' => true], ContactConsentService::BY_CUSTOMER);
    expect($consent->allows($this->maya, 'email'))->toBeFalse();
});

it('unsubscribes from the email link only when the button or the mail app asks', function (): void {
    $url = FollowUpService::unsubscribeUrl($this->maya);
    auth()->logout();
    $consent = app(ContactConsentService::class);
    $this->get($url)->assertOk()->assertSee('Stop emails from One?');
    expect($consent->allows($this->maya->fresh(), 'email', marketing: false))->toBeTrue();

    $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertSee('You are unsubscribed');
    expect($consent->allows($this->maya->fresh(), 'email', marketing: false))->toBeFalse()
        ->and($consent->allows($this->maya->fresh(), 'whatsapp', marketing: false))->toBeTrue();
    $this->post('/message-preferences/'.$this->maya->id)->assertForbidden();
});

it('lets a signed-in customer choose, and staff change it for their own store only', function (): void {
    $customer = Customer::query()->create(['workspace_id' => $this->store->id, 'contact_id' => $this->maya->id, 'source' => 'website']);
    $this->put("/dashboard/commerce/customers/{$customer->id}/preferences", ['email' => 1, 'whatsapp' => 0, 'app' => 0])->assertRedirect();
    expect($this->maya->preference()->sole()->only(['email', 'whatsapp', 'source', 'changed_by']))->toBe(['email' => true, 'whatsapp' => false, 'source' => 'staff', 'changed_by' => $this->agent->id]);

    $foreign = Customer::query()->create(['workspace_id' => $this->other->id, 'contact_id' => Contact::query()->create(['workspace_id' => $this->other->id, 'name' => 'X'])->id, 'source' => 'website']);
    $this->put("/dashboard/commerce/customers/{$foreign->id}/preferences", ['email' => 1, 'whatsapp' => 1, 'app' => 1])->assertNotFound();

    $customer->update(['verified_at' => now(), 'verified_phone' => $this->maya->phone]);
    $token = $customer->createToken('storefront', ['storefront'], now()->addDay())->plainTextToken;
    app('auth')->forgetGuards();
    $this->putJson('/api/storefront/v1/me/preferences', ['email' => false, 'whatsapp' => true, 'app' => false], [...$this->headers, 'Authorization' => 'Bearer '.$token])
        ->assertOk()->assertJsonPath('data.preferences', ['email' => false, 'whatsapp' => true, 'app' => false]);
    expect($this->maya->preference()->sole()->source)->toBe('customer');
});

it('sorts customers into lists with what they like, and saves a list as a category', function (): void {
    delivered($this, 95, with: ['created_at' => now()->subDays(100)], color: 'Navy', quantity: 9);
    delivered($this, 95, with: ['created_at' => now()->subDays(95)], quantity: 2);
    $once = Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Once']);
    delivered($this, 1, $once, ['created_at' => now()->subDays(35)]);
    $regular = Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Rita']);
    delivered($this, 1, $regular, ['created_at' => now()->subDays(80)]);
    delivered($this, 1, $regular, ['created_at' => now()->subDay()]);
    delivered($this, 1, Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Gone']), ['status' => 'cancelled']);
    $foreign = Contact::query()->create(['workspace_id' => $this->other->id, 'name' => 'Foreign']);
    delivered($this, 95, $foreign, ['workspace_id' => $this->other->id]);

    $retention = app(CustomerRetentionService::class);
    expect($retention->summary($this->store->id))->toBe(['customers' => 3, 'repeat_rate' => 66.7, 'lists' => ['quiet_30' => 1, 'quiet_60' => 0, 'quiet_90' => 1, 'once' => 1, 'lapsed' => 1, 'regular' => 1]]);
    $row = $retention->page($this->store->id, 'lapsed', $this->agent)->getCollection()->sole();
    expect($row)->toMatchArray(['name' => 'Maya Khan', 'orders' => 2, 'spent' => 'USD 40.00', 'last_contact' => null])
        ->and($row['favorites'])->toMatchArray(['product' => 'Shirt', 'color' => 'Navy']);
    $this->get('/dashboard/commerce/customers/retention?list=lapsed')->assertOk()->assertSee('Maya Khan')->assertSee('Navy')->assertDontSee('Rita');

    $save = fn () => $this->post('/dashboard/commerce/customers/retention/category', ['list' => 'quiet_90'])->assertRedirect();
    $save();
    expect($this->maya->tags()->pluck('name')->all())->toBe(['No order in 90 days']);
    delivered($this, 0, with: ['created_at' => now()]);
    $save();
    expect($this->maya->tags()->count())->toBe(0);
});

it('saves the store\'s own wording and rejects another store\'s template', function (): void {
    $steps = FollowUpSetting::defaults();
    $steps[3]['message'] = 'Hello {name}!';
    $steps[15]['mode'] = 'task';
    $data = ['enabled' => 1, 'task_when_unreachable' => 1, 'first_channel' => 'email', 'steps' => $steps];
    $this->put('/dashboard/commerce/customers/follow-ups', $data)->assertRedirect()->assertSessionHasNoErrors();
    $this->get('/dashboard/commerce/customers/follow-ups')->assertOk()->assertSee('Hello {name}!');
    delivered($this, 3);
    runFollowUps();
    Mail::assertQueued(FollowUpMail::class, fn (FollowUpMail $mail): bool => $mail->mailMessage === 'Hello Maya!');

    $this->put('/dashboard/commerce/customers/follow-ups', [...$data, 'whatsapp_template_id' => 999])->assertNotFound();
    $this->put('/dashboard/commerce/customers/follow-ups', [...$data, 'steps' => [5 => $steps[3]]])->assertSessionHasErrors('steps');
});

it('writes on WhatsApp inside the 24 hours and needs an approved marketing template outside them', function (): void {
    $account = ChannelAccount::query()->create(['workspace_id' => $this->store->id, 'provider' => 'whatsapp', 'name' => 'WhatsApp', 'status' => 'connected', 'credentials' => ['access_token' => 'token'], 'provider_account_id' => 'waba-1', 'provider_phone_id' => 'phone-1']);
    StoreOrderSetting::forWorkspace($this->store->id)->update(['whatsapp_notifications' => true, 'whatsapp_channel_id' => $account->id]);
    $sent = [];
    $this->mock(ChannelManager::class)->shouldReceive('sendMessage')->andReturnUsing(function ($account, array $to, array $payload) use (&$sent): array {
        $sent[] = [$to['to'], $payload];

        return ['ok' => true, 'provider_message_id' => 'wamid.'.count($sent)];
    });
    $chat = Conversation::query()->create(['workspace_id' => $this->store->id, 'provider' => 'whatsapp', 'contact_id' => $this->maya->id, 'channel_account_id' => $account->id, 'status' => 'open', 'labels' => [], 'session_expires_at' => now()->addHour()]);
    followUpsOn($this, ['first_channel' => 'whatsapp']);
    delivered($this, 3);
    expect(runFollowUps())->toBe(['3:sent:whatsapp'])
        ->and($sent[0][0])->toBe('+14155550100')->and($sent[0][1]['type'])->toBe('text')
        ->and($sent[0][1]['body'])->toEndWith('Reply STOP to stop these messages.')
        ->and(Message::query()->sole()->conversation_id)->toBe($chat->id);

    // Outside the window without a template, the next channel is used.
    app(ContactConsentService::class)->choose($this->maya, ['whatsapp' => true, 'email' => true], ContactConsentService::BY_CUSTOMER);
    $this->travel(12)->days();
    expect(runFollowUps()[1])->toBe('15:sent:email');

    $template = MessageTemplate::query()->create(['workspace_id' => $this->store->id, 'provider' => 'whatsapp', 'name' => 'news', 'language' => 'en', 'category' => 'marketing', 'status' => 'approved', 'components' => [['type' => 'BODY', 'text' => 'News: {{1}} Thanks.']]]);
    MessageTemplateSubmission::query()->create(['workspace_id' => $this->store->id, 'message_template_id' => $template->id, 'channel_account_id' => $account->id, 'provider' => 'whatsapp', 'provider_account_id' => 'waba-1', 'status' => 'approved']);
    followUpsOn($this, ['first_channel' => 'whatsapp', 'whatsapp_template_id' => $template->id]);
    $this->travel(15)->days();
    expect(runFollowUps()[2])->toBe('30:sent:whatsapp')->and($sent[1][1]['template_name'])->toBe('news')
        ->and($sent[1][1]['components'][0]['parameters'][0]['text'])->not->toContain("\n");
});
