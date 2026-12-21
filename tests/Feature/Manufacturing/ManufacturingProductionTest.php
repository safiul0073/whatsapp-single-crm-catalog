<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Services\CustomerService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\Manufacturing\Models\Media;
use App\Modules\Manufacturing\Models\Payment;
use App\Modules\Manufacturing\Models\Sample;
use App\Modules\Manufacturing\Services\MessageService;
use App\Modules\Manufacturing\Services\PaymentService;
use App\Modules\Manufacturing\Services\ProductionService;
use App\Modules\Manufacturing\Services\QuotationService;
use App\Modules\Manufacturing\Services\SampleService;
use App\Modules\Manufacturing\Services\ShipmentService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'storefront.platform_secret' => str_repeat('p', 40), 'cache.default' => 'array']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    foreach (glob(app_path('Modules/Manufacturing/Database/Migrations/*.php')) as $migration) {
        (require $migration)->up();
    }
    Queue::fake();
    Storage::fake('local');

    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'settings' => ['commerce' => ['currency' => 'USD']]]);
    StoreDomain::query()->create(['workspace_id' => $this->store->id, 'host' => 'one.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    ManufacturingSetting::forWorkspace($this->store->id)->update(['enabled' => true, 'default_min_qty' => 10, 'options' => ['advance_percent' => 40]]);
    $contact = Contact::withoutEvents(fn () => Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Buyer', 'phone' => '+8801700000000', 'source' => 'website', 'opt_in_status' => 'unknown']));
    $this->customer = app(CustomerService::class)->enroll($contact, true);
    $this->auth = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost', 'Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->customer->createToken('test', ['storefront'], now()->addDay())->plainTextToken];
    $this->staff = (new User)->forceFill(['id' => DB::table('users')->insertGetId(['name' => 'Merch'])]);
    $this->base = '/api/storefront/v1/me/manufacturing/inquiries/MFG-00001';

    $this->post('/api/storefront/v1/me/manufacturing/inquiries', [
        'product_name' => 'Hoodie',
        'size_breakdown' => [['color' => 'Navy', 'size' => 'M', 'qty' => 100]],
        'customization' => [['type' => 'embroidery', 'placement' => 'Chest']],
    ], [...$this->auth, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $this->inquiry = Inquiry::query()->sole();
    $this->accept = function (): ManufacturingOrder {
        $quotations = app(QuotationService::class);
        $quotation = $quotations->send($quotations->saveDraft($this->inquiry->refresh(), ['items' => [['description' => 'Hoodie navy', 'quantity' => 100, 'unit_price' => '10.00']], 'lead_time_days' => 30], $this->staff), $this->staff);
        $this->postJson("{$this->base}/quotations/{$quotation->id}/respond", ['response' => 'accept'], $this->auth)->assertOk();

        return ManufacturingOrder::query()->sole();
    };
    $this->pay = fn (string $purpose, string $amount) => $this->post("{$this->base}/payments", [
        'purpose' => $purpose, 'amount' => $amount, 'method' => 'bKash', 'reference' => 'TX'.Str::random(4), 'proof' => UploadedFile::fake()->image('proof.jpg'),
    ], [...$this->auth, 'Idempotency-Key' => (string) Str::uuid()]);
});
afterEach(function (): void {
    DB::disconnect('sqlite');
});

it('turns an accepted quotation into an order with documents, an advance split and tailored stages', function (): void {
    $order = ($this->accept)();

    expect($order->number)->toBe('MO-00001')
        ->and($order->proforma_number)->toBe('PI-00001')
        ->and($order->po_number)->toBe('PO-00001')
        ->and($order->total_minor)->toBe(100000)
        ->and($order->advance_minor)->toBe(40000)
        ->and($order->status)->toBe('awaiting_advance')
        ->and($order->stages->pluck('status', 'key')->all())->toMatchArray(['printing' => 'skipped', 'embroidery' => 'pending', 'sewing' => 'pending'])
        ->and(Order::query()->count())->toBe(0);

    $this->getJson($this->base, $this->auth)->assertOk()
        ->assertJsonPath('data.order.number', 'MO-00001')
        ->assertJsonPath('data.order.advance', '400.00')
        ->assertJsonPath('data.dues.0.purpose', 'advance')
        ->assertJsonPath('data.dues.0.amount', '400.00')
        ->assertJsonCount(8, 'data.order.stages');
    $this->get("{$this->base}/documents/proforma", $this->auth)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get("{$this->base}/documents/purchase-order", $this->auth)->assertOk();
});

it('takes advance proof, starts production on confirmation, tracks stages and ships only when fully paid', function (): void {
    $order = ($this->accept)();
    ($this->pay)('balance', '100')->assertUnprocessable()->assertJsonValidationErrors('purpose');
    ($this->pay)('advance', '500')->assertUnprocessable()->assertJsonValidationErrors('amount');
    ($this->pay)('advance', '400')->assertCreated()->assertJsonPath('data.payments.0.status', 'submitted')
        ->assertJsonPath('data.dues.0.purpose', 'balance')->assertJsonPath('data.dues.0.amount', '600.00');
    $payment = Payment::query()->sole();
    expect(Media::query()->where('owner_type', 'payment')->where('owner_id', $payment->id)->count())->toBe(1);

    $production = app(ProductionService::class);
    $cutting = $order->stages()->where('key', 'cutting')->sole();
    expect(fn () => $production->update($cutting, ['status' => 'in_progress'], [], true, $this->staff))->toThrow(ValidationException::class);

    app(PaymentService::class)->confirm($payment, $this->staff);
    expect($order->refresh()->status)->toBe('in_production')->and($order->paid_minor)->toBe(40000);

    $production->update($cutting, ['status' => 'in_progress', 'progress' => 40, 'planned_end' => now()->addDays(3)->toDateString()], [UploadedFile::fake()->image('cut.jpg')], true, $this->staff);
    $hidden = $order->stages()->where('key', 'quality_control')->sole();
    $production->update($hidden, ['status' => 'in_progress', 'customer_visible' => false], [UploadedFile::fake()->image('qc.jpg')], true, $this->staff);

    $detail = $this->getJson($this->base, $this->auth)->assertOk();
    $stages = collect($detail->json('data.order.stages'))->keyBy('key');
    expect($stages['cutting']['status'])->toBe('in_progress')
        ->and($stages['cutting']['progress'])->toBe(40)
        ->and($stages['cutting']['media'])->toHaveCount(1)
        ->and($stages->has('quality_control'))->toBeFalse();
    $cutPhoto = $stages['cutting']['media'][0]['id'];
    $qcPhoto = Media::query()->where('owner_type', 'stage')->where('owner_id', $hidden->id)->sole();
    $this->get("{$this->base}/media/{$cutPhoto}", $this->auth)->assertOk();
    $this->get("{$this->base}/media/{$qcPhoto->id}", $this->auth)->assertNotFound();

    foreach ($order->stages()->whereNotIn('key', ['shipment'])->where('status', '!=', 'skipped')->get() as $stage) {
        $production->update($stage, ['status' => 'done', 'customer_visible' => true], [], true, $this->staff);
    }
    expect($order->refresh()->status)->toBe('ready_to_ship');
    expect(fn () => app(ShipmentService::class)->ship($order, ['carrier' => 'DHL'], [], $this->staff))->toThrow(ValidationException::class);

    ($this->pay)('balance', '600')->assertCreated();
    app(PaymentService::class)->confirm(Payment::query()->where('purpose', 'balance')->sole(), $this->staff);
    $shipment = app(ShipmentService::class)->ship($order->refresh(), ['carrier' => 'DHL', 'tracking_number' => 'DHL123'], [], $this->staff);

    $this->getJson($this->base, $this->auth)->assertOk()
        ->assertJsonPath('data.order.status', 'shipped')
        ->assertJsonPath('data.order.balance', '0.00')
        ->assertJsonPath('data.order.shipments.0.tracking_number', 'DHL123')
        ->assertJsonPath('data.order.percent_complete', 100);
    expect($shipment->order->stages()->where('key', 'shipment')->value('status'))->toBe('done');
});

it('lets the customer pay an exact amount staff asked for, once, with the chosen services', function (): void {
    $this->store->update(['settings' => ['commerce' => ['currency' => 'USD', 'payment_methods' => [
        ['id' => 'bkash', 'name' => 'bKash', 'active' => '1', 'sort_order' => 0], ['id' => 'bank', 'name' => 'Bank', 'active' => '1', 'sort_order' => 1], ['id' => 'old', 'name' => 'Old', 'active' => '0', 'sort_order' => 2],
    ]]]]);
    $order = ($this->accept)();
    $payments = app(PaymentService::class);
    $ask = fn (array $data) => $payments->request($this->inquiry->refresh(), [...['purpose' => 'advance', 'amount' => '150', 'method_ids' => ['bkash']], ...$data], $this->staff);
    $payRequest = fn (int $id, array $extra = []) => $this->post("{$this->base}/payments", ['request_id' => $id, 'method' => 'bKash', 'proof' => UploadedFile::fake()->image('p.jpg'), ...$extra], [...$this->auth, 'Idempotency-Key' => (string) Str::uuid()]);

    expect(fn () => $ask(['method_ids' => ['old']]))->toThrow(ValidationException::class);
    $request = $ask(['note' => 'Books the fabric', 'due_date' => now()->addWeek()->toDateString()]);
    expect(fn () => $ask(['amount' => '300']))->toThrow(ValidationException::class);
    expect($this->inquiry->events()->where('key', 'payment_requested')->sole()->label)->toContain('150.00 USD')->toContain('Books the fabric');
    $this->getJson($this->base, $this->auth)->assertOk()->assertJsonPath('data.payment_requests.0.amount', '150.00')
        ->assertJsonPath('data.payment_requests.0.method_ids', ['bkash'])->assertJsonCount(2, 'data.payment_methods');

    // The amount comes from the request, whatever the form says, and it can be paid only once.
    $payRequest($request->id, ['amount' => '1', 'purpose' => 'balance'])->assertCreated()->assertJsonPath('data.payments.0.amount', '150.00')
        ->assertJsonPath('data.payments.0.purpose', 'advance')->assertJsonCount(0, 'data.payment_requests');
    $payRequest($request->id)->assertUnprocessable()->assertJsonValidationErrors('request_id');
    expect(fn () => $payments->cancelRequest($request, $this->staff))->toThrow(ValidationException::class);

    // A rejected payment opens the request again.
    $payments->reject(Payment::query()->sole(), $this->staff, 'Not found');
    $payRequest($request->id)->assertCreated();
    $payments->confirm(Payment::query()->latest('id')->first(), $this->staff);
    expect($order->refresh()->paid_minor)->toBe(15000);

    // An extra charge never counts towards the order.
    $extra = $ask(['purpose' => 'extra', 'amount' => '35', 'note' => 'Express courier']);
    $payRequest($extra->id)->assertCreated();
    $payments->confirm(Payment::query()->where('purpose', 'extra')->sole(), $this->staff);
    expect($order->refresh()->paid_minor)->toBe(15000);

    // Cancelled requests, and ones overtaken by another payment, can no longer be paid.
    $cancelled = $ask(['purpose' => 'extra', 'amount' => '5', 'note' => 'Mistake']);
    $payments->cancelRequest($cancelled, $this->staff);
    $payRequest($cancelled->id)->assertUnprocessable();
    $overtaken = $ask(['amount' => '250']);
    ($this->pay)('advance', '250')->assertCreated()->assertJsonCount(0, 'data.payment_requests');
    $payRequest($overtaken->id)->assertUnprocessable();
});

it('runs a paid sample from request to approval', function (): void {
    $this->postJson("{$this->base}/samples", ['notes' => 'Navy, size M'], $this->auth)->assertCreated()
        ->assertJsonPath('data.samples.0.number', 'SMP-00001')
        ->assertJsonPath('data.can_request_sample', false);
    $this->postJson("{$this->base}/samples", [], $this->auth)->assertUnprocessable();
    $sample = Sample::query()->sole();
    $samples = app(SampleService::class);
    $samples->price($sample, '25', 'Ships in 5 days', $this->staff);
    expect($sample->refresh()->status)->toBe('fee_pending');

    ($this->pay)('sample', '25')->assertCreated();
    app(PaymentService::class)->confirm(Payment::query()->sole(), $this->staff);
    expect($sample->refresh()->status)->toBe('in_progress');

    $samples->dispatch($sample, 'Pathao', 'P-1', [UploadedFile::fake()->image('front.jpg')], $this->staff);
    $this->postJson("{$this->base}/samples/{$sample->id}/respond", ['decision' => 'changes'], $this->auth)->assertUnprocessable()->assertJsonValidationErrors('feedback');
    $this->postJson("{$this->base}/samples/{$sample->id}/respond", ['decision' => 'approve'], $this->auth)->assertOk()
        ->assertJsonPath('data.samples.0.status', 'approved')
        ->assertJsonCount(1, 'data.samples.0.media');
});

it('keeps internal notes away from the customer and polls new messages', function (): void {
    $messages = app(MessageService::class);
    $this->post("{$this->base}/messages", ['body' => 'Can you use YKK zips?', 'attachments' => [UploadedFile::fake()->image('zip.jpg')]], $this->auth)->assertCreated()->assertJsonPath('data.from', 'customer');
    $messages->post($this->inquiry, 'staff', $this->staff->id, 'Customer is price sensitive', [UploadedFile::fake()->image('note.jpg')], true);
    $reply = $messages->post($this->inquiry, 'staff', $this->staff->id, 'Yes, YKK is fine.', []);

    $thread = $this->getJson("{$this->base}/messages", $this->auth)->assertOk()->assertJsonCount(2, 'data');
    expect(collect($thread->json('data'))->pluck('body')->all())->toBe(['Can you use YKK zips?', 'Yes, YKK is fine.']);
    $this->getJson("{$this->base}/messages?after={$reply->id}", $this->auth)->assertOk()->assertJsonCount(0, 'data');
    $internalFile = Media::query()->where('owner_type', 'message')->where('customer_visible', false)->sole();
    $this->get("{$this->base}/media/{$internalFile->id}", $this->auth)->assertNotFound();
    $this->postJson("{$this->base}/messages", ['body' => ' '], $this->auth)->assertUnprocessable();
    expect($reply->refresh()->read_at)->not->toBeNull();
});

it('records the customer purchase order', function (): void {
    ($this->accept)();
    $this->post("{$this->base}/order/po", ['po_number' => 'ACME-778', 'file' => UploadedFile::fake()->create('po.pdf', 40, 'application/pdf')], $this->auth)->assertOk()
        ->assertJsonPath('data.order.customer_po_number', 'ACME-778');
    expect(Media::query()->where('owner_type', 'order')->count())->toBe(1);
});
