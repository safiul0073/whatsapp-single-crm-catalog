<?php

use App\Models\User;
use App\Modules\Commerce\Jobs\SendOrderTemplateFallback;
use App\Modules\Commerce\Models\CommerceMessageAttempt;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderWhatsAppTemplateFallbackService;
use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Services\CustomerService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Inbox\Models\Message;
use App\Modules\Manufacturing\AiTools\InquiryStatusTool;
use App\Modules\Manufacturing\AiTools\ManufacturingGuideTool;
use App\Modules\Manufacturing\Jobs\NotifyManufacturingEvent;
use App\Modules\Manufacturing\Jobs\SendManufacturingWhatsApp;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\InquiryEvent;
use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\Manufacturing\Models\Payment;
use App\Modules\Manufacturing\Models\ProductType;
use App\Modules\Manufacturing\Services\CostingService;
use App\Modules\Manufacturing\Services\InquiryService;
use App\Modules\Manufacturing\Services\ManufacturingReportService;
use App\Modules\Manufacturing\Services\ManufacturingWhatsAppService;
use App\Modules\Manufacturing\Services\PaymentService;
use App\Modules\Manufacturing\Services\ProductionService;
use App\Modules\Manufacturing\Services\QuotationService;
use App\Modules\Manufacturing\Services\ShipmentService;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MarketingChannels\Services\ChannelManager;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use App\Modules\MessageTemplates\Models\MessageTemplateSubmission;
use App\Modules\SystemNotifications\Services\SystemNotificationService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\Tools\Request as ToolRequest;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'storefront.platform_secret' => str_repeat('p', 40), 'cache.default' => 'array', 'storefront.url' => 'https://shop.test']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Schema::table('users', function (Blueprint $table): void {
        $table->string('first_name')->nullable();
        $table->string('last_name')->nullable();
        $table->softDeletes();
    });
    foreach (glob(app_path('Modules/Manufacturing/Database/Migrations/*.php')) as $migration) {
        (require $migration)->up();
    }
    Queue::fake();
    Storage::fake('local');

    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'settings' => ['commerce' => ['currency' => 'USD']]]);
    StoreDomain::query()->create(['workspace_id' => $this->store->id, 'host' => 'one.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    ManufacturingSetting::forWorkspace($this->store->id)->update(['enabled' => true, 'default_min_qty' => 10, 'options' => ['advance_percent' => 40]]);
    $this->contact = Contact::withoutEvents(fn () => Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Buyer', 'phone' => '+8801700000000', 'source' => 'website', 'opt_in_status' => 'unknown']));
    $customer = app(CustomerService::class)->enroll($this->contact, true);
    $this->auth = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost', 'Accept' => 'application/json', 'Authorization' => 'Bearer '.$customer->createToken('test', ['storefront'], now()->addDay())->plainTextToken];
    $this->account = app(StorefrontUrl::class)->path($this->store->id, 'account/manufacturing/MFG-00001');
    $this->staff = (new User)->forceFill(['id' => DB::table('users')->insertGetId(['name' => 'Merch', 'first_name' => 'Merch'])]);

    $this->post('/api/storefront/v1/me/manufacturing/inquiries', [
        'product_name' => 'Hoodie',
        'size_breakdown' => [['color' => 'Navy', 'size' => 'M', 'qty' => 100]],
    ], [...$this->auth, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $this->inquiry = Inquiry::query()->sole();

    $this->whatsapp = function (): ChannelAccount {
        $channel = ChannelAccount::query()->create(['workspace_id' => $this->store->id, 'provider' => 'whatsapp', 'name' => 'Sales', 'status' => 'connected', 'provider_account_id' => 'waba-test', 'provider_phone_id' => 'phone-test']);
        $template = MessageTemplate::query()->create(['workspace_id' => $this->store->id, 'provider' => 'whatsapp', 'name' => 'order_update', 'language' => 'en_US', 'category' => 'utility', 'status' => 'approved', 'components' => [['type' => 'BODY', 'text' => 'Update: {{1}}. Reply for help.']]]);
        MessageTemplateSubmission::query()->create(['workspace_id' => $this->store->id, 'message_template_id' => $template->id, 'channel_account_id' => $channel->id, 'provider' => 'whatsapp', 'provider_account_id' => 'waba-test', 'whatsapp_template_id' => 'meta-order-update', 'status' => 'approved', 'submission_payload' => [], 'meta_response' => [], 'synced_at' => now()]);
        StoreOrderSetting::forWorkspace($this->store->id)->update(['whatsapp_channel_id' => $channel->id, 'whatsapp_template_id' => $template->id]);

        return $channel;
    };
    $this->quoteAndAccept = function (): ManufacturingOrder {
        $costing = app(CostingService::class)->save($this->inquiry->refresh(), ['margin_percent' => 25, 'lines' => [['category' => 'fabric', 'basis' => 'per_piece', 'qty' => 1, 'unit_cost' => '6.00']]], $this->staff);
        $quotations = app(QuotationService::class);
        $quotation = $quotations->send($quotations->saveDraft($this->inquiry->refresh(), ['costing_id' => $costing->id, 'items' => [['description' => 'Hoodie navy', 'quantity' => 100, 'unit_price' => '10.00']]], $this->staff), $this->staff);
        $this->postJson("/api/storefront/v1/me/manufacturing/inquiries/{$this->inquiry->number}/quotations/{$quotation->id}/respond", ['response' => 'accept'], $this->auth)->assertOk();

        return ManufacturingOrder::query()->sole();
    };
});
afterEach(function (): void {
    DB::disconnect('sqlite');
});

it('picks only customer-facing staff updates for WhatsApp', function (): void {
    $service = app(ManufacturingWhatsAppService::class);
    $event = fn (string $key, string $visibility = 'customer', string $actor = 'staff'): InquiryEvent => new InquiryEvent(['key' => $key, 'visibility' => $visibility, 'actor_type' => $actor]);

    expect($service->shouldSend($event('submitted', 'customer', 'customer')))->toBeTrue()
        ->and($service->shouldSend($event('quotation_sent')))->toBeTrue()
        ->and($service->shouldSend($event('order_shipped')))->toBeTrue()
        ->and($service->shouldSend($event('stage_sewing_done')))->toBeTrue()
        ->and($service->shouldSend($event('stage_sewing_in_progress')))->toBeFalse()
        ->and($service->shouldSend($event('stage_sewing_media')))->toBeFalse()
        ->and($service->shouldSend($event('costing_saved', 'internal')))->toBeFalse()
        ->and($service->shouldSend($event('customer_files_added', 'customer', 'customer')))->toBeFalse();
});

it('queues the WhatsApp update from the event notifier only for picked events', function (): void {
    $sent = $this->inquiry->events()->create(['key' => 'quotation_sent', 'label' => 'Quotation QT-00001 is ready for your review', 'visibility' => 'customer', 'actor_type' => 'staff', 'actor_id' => $this->staff->id]);
    $files = $this->inquiry->events()->create(['key' => 'customer_files_added', 'label' => '1 file added', 'visibility' => 'customer', 'actor_type' => 'customer']);

    (new NotifyManufacturingEvent($sent->id))->handle(app(SystemNotificationService::class), app(ManufacturingWhatsAppService::class));
    (new NotifyManufacturingEvent($files->id))->handle(app(SystemNotificationService::class), app(ManufacturingWhatsAppService::class));

    Queue::assertPushed(SendManufacturingWhatsApp::class, 1);
    Queue::assertPushed(SendManufacturingWhatsApp::class, fn (SendManufacturingWhatsApp $job): bool => $job->eventId === $sent->id);
});

it('sends an inquiry update once on WhatsApp with the account link and falls back to the approved template', function (): void {
    $channel = ($this->whatsapp)();
    $types = [];
    $this->mock(ChannelManager::class)->shouldReceive('sendMessage')->twice()
        ->andReturnUsing(function ($account, $recipient, $payload) use (&$types): array {
            $types[] = $recipient['to'].' '.$payload['type'];

            return $payload['type'] === 'text'
                ? ['ok' => false, 'error_code' => '131047', 'error' => 'The 24-hour reply window has closed']
                : ['ok' => true, 'provider_message_id' => 'wamid.template'];
        });
    $event = app(InquiryService::class)->event($this->inquiry, 'quotation_sent', "Quotation QT-00001\nis ready", 'customer', 'staff', $this->staff->id);
    $service = app(ManufacturingWhatsAppService::class);

    expect($service->send($event->load('inquiry.contact')))->toBeTrue()
        ->and($service->send($event))->toBeTrue();
    $text = Message::query()->where('type', 'text')->sole();
    expect($text->body)->toBe('Quotation QT-00001 is ready · Inquiry MFG-00001 · '.$this->account)
        ->and($text->payload['mfg_event_id'])->toBe($event->id)
        ->and($text->channel_account_id)->toBe($channel->id)
        ->and(CommerceMessageAttempt::query()->count())->toBe(1);
    Queue::assertPushed(SendOrderTemplateFallback::class, fn (SendOrderTemplateFallback $job): bool => $job->messageId === $text->id);

    app(OrderWhatsAppTemplateFallbackService::class)->resend($text->id);
    $template = Message::query()->where('type', 'template')->sole();
    expect($types)->toBe(['+8801700000000 text', '+8801700000000 template'])
        ->and($template->payload['mfg_event_id'])->toBe($event->id)
        ->and($template->payload['request']['components'][0]['parameters'][0]['text'])->toContain('MFG-00001');
});

it('skips WhatsApp when the store turned it off or the customer opted out', function (): void {
    ($this->whatsapp)();
    $this->mock(ChannelManager::class)->shouldNotReceive('sendMessage');
    $event = app(InquiryService::class)->event($this->inquiry, 'quotation_sent', 'Quotation ready', 'customer', 'staff', $this->staff->id);
    $service = app(ManufacturingWhatsAppService::class);

    ManufacturingSetting::forWorkspace($this->store->id)->update(['options' => ['advance_percent' => 40, 'whatsapp_notifications' => false]]);
    expect($service->send($event->fresh('inquiry.contact')))->toBeTrue();
    ManufacturingSetting::forWorkspace($this->store->id)->update(['options' => ['advance_percent' => 40, 'whatsapp_notifications' => true]]);
    $this->contact->update(['opt_out_at' => now()]);
    expect($service->send($event->fresh('inquiry.contact')))->toBeTrue()
        ->and(Message::query()->count())->toBe(0);
});

it('lets the chatbot explain the custom manufacturing offer without prices', function (): void {
    ProductType::query()->create(['workspace_id' => $this->store->id, 'name' => 'Hoodie', 'min_qty' => 50, 'active' => true, 'position' => 1]);
    ProductType::query()->create(['workspace_id' => $this->store->id, 'name' => 'Polo', 'min_qty' => 100, 'active' => true, 'position' => 2]);

    expect(ManufacturingGuideTool::availableFor($this->store->id))->toBeTrue();
    $guide = json_decode((new ManufacturingGuideTool($this->store->id))->handle(new ToolRequest(['product' => 'hoodies'])), true);
    expect($guide['available'])->toBeTrue()
        ->and(collect($guide['product_types'])->pluck('minimum_order_pcs', 'name')->all())->toBe(['Hoodie' => 50])
        ->and($guide['start_inquiry'])->toEndWith('.localhost/custom-manufacturing/inquiry')
        ->and($guide['process'][4])->toContain('40% advance');

    ManufacturingSetting::forWorkspace($this->store->id)->update(['enabled' => false]);
    expect(ManufacturingGuideTool::availableFor($this->store->id))->toBeFalse()
        ->and(json_decode((new ManufacturingGuideTool($this->store->id))->handle(new ToolRequest([])), true)['available'])->toBeFalse();
});

it('gives inquiry status only to the contact who owns it and never internal costing', function (): void {
    ($this->quoteAndAccept)();
    $stranger = Contact::withoutEvents(fn () => Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Other', 'phone' => '+8801800000000', 'source' => 'website', 'opt_in_status' => 'unknown']));

    $anonymous = json_decode((new InquiryStatusTool($this->store->id, null))->handle(new ToolRequest(['number' => 'MFG-00001'])), true);
    expect($anonymous['verified'])->toBeFalse()->and($anonymous)->not->toHaveKey('inquiries');

    $other = json_decode((new InquiryStatusTool($this->store->id, $stranger->id))->handle(new ToolRequest(['number' => 'MFG-00001'])), true);
    expect($other['found'])->toBeFalse();

    $raw = (new InquiryStatusTool($this->store->id, $this->contact->id))->handle(new ToolRequest(['number' => 'mo-00001']));
    $mine = json_decode($raw, true);
    expect($mine['found'])->toBeTrue()
        ->and($mine['inquiries'][0]['number'])->toBe('MFG-00001')
        ->and($mine['inquiries'][0]['order']['number'])->toBe('MO-00001')
        ->and($mine['inquiries'][0]['payment_due_now'][0])->toBe(['purpose' => 'advance', 'amount' => '400.00'])
        ->and($mine['inquiries'][0]['details_link'])->toBe($this->account)
        ->and(Str::contains(strtolower($raw), ['cost', 'margin', '600.00']))->toBeFalse();
});

it('reports the funnel, merchandiser results, revenue versus cost and on-time shipment', function (): void {
    $this->inquiry->update(['assigned_to' => $this->staff->id, 'assigned_at' => now()->subHours(3)]);
    $order = ($this->quoteAndAccept)();
    $order->update(['expected_ship_date' => now()->addDays(10)->toDateString()]);
    $pay = fn (string $purpose, string $amount) => $this->post('/api/storefront/v1/me/manufacturing/inquiries/MFG-00001/payments', ['purpose' => $purpose, 'amount' => $amount, 'method' => 'bKash', 'reference' => 'TX'.Str::random(4), 'proof' => UploadedFile::fake()->image('proof.jpg')], [...$this->auth, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $pay('advance', '400');
    app(PaymentService::class)->confirm(Payment::query()->sole(), $this->staff);
    foreach ($order->stages()->where('key', '!=', 'shipment')->where('status', '!=', 'skipped')->get() as $stage) {
        app(ProductionService::class)->update($stage, ['status' => 'done'], [], true, $this->staff);
    }
    $pay('balance', '600');
    app(PaymentService::class)->confirm(Payment::query()->where('purpose', 'balance')->sole(), $this->staff);
    app(ShipmentService::class)->ship($order->refresh(), ['carrier' => 'DHL'], [], $this->staff);

    $reports = app(ManufacturingReportService::class);
    [$from, $to] = [now()->subDay(), now()->addDay()];

    $funnel = $reports->funnel($this->store->id, $from, $to);
    expect($funnel['total'])->toBe(1)->and($funnel['quoted'])->toBe(1)->and($funnel['accepted'])->toBe(1)->and($funnel['conversion'])->toBe(100);
    expect($reports->quotations($this->store->id, $from, $to))->toMatchArray(['sent' => 1, 'accepted' => 1, 'win_rate' => 100, 'accepted_value' => ['USD' => 100000]]);
    expect($reports->merchandisers($this->store->id, $from, $to)->sole())->toMatchArray(['name' => 'Merch', 'assigned' => 1, 'accepted' => 1, 'win_rate' => 100]);
    expect($reports->profitability($this->store->id, $from, $to)->sole())->toMatchArray(['order' => 'MO-00001', 'revenue_minor' => 100000, 'cost_minor' => 60000, 'margin_minor' => 40000, 'margin_percent' => 40.0, 'paid_minor' => 100000]);
    $delivery = $reports->delivery($this->store->id, $from, $to);
    expect($delivery['shipped'])->toBe(1)->and($delivery['on_time_rate'])->toBe(100)->and($delivery['rows']->sole()['on_time'])->toBeTrue();

    expect($reports->funnel($this->store->id, now()->subDays(10), now()->subDays(5))['total'])->toBe(0);
    $other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active']);
    expect($reports->profitability($other->id, $from, $to))->toBeEmpty()
        ->and($reports->delivery($other->id, $from, $to)['shipped'])->toBe(0);
});
