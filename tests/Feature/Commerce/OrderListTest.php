<?php

use App\Models\User;
use App\Modules\Commerce\Jobs\NotifyOrderEvent;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\PaymentReceiver;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ReceiverEntry;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\UnifiedOrderService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake([NotifyOrderEvent::class]);
    $this->staff = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->staff);
    StoreOrderSetting::forWorkspace($this->workspace->id);

    $this->product = Product::query()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Classic Polo',
        'slug' => 'classic-polo',
        'sku' => 'POLO-001',
        'status' => 'active',
        'visibility' => 'published',
        'selling_mode' => 'both',
        'single_piece_price' => 25,
        'wholesale_price' => 15,
        'ws_enabled' => true,
    ]);

    $this->color = $this->product->colors()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Navy Blue',
    ]);

    $this->variant = $this->product->variants()->create([
        'workspace_id' => $this->workspace->id,
        'color_id' => $this->color->id,
        'sku' => 'POLO-001-M',
        'meta_retailer_id' => 'POLO-001-M',
        'size' => 'M',
        'price' => 25,
        'stock_quantity' => 50,
        'status' => 'active',
    ]);

    $this->actingAs($this->staff);
});

it('renders orders list without help banner and with formatted currency', function () {
    $order = app(UnifiedOrderService::class)->create($this->workspace, [
        'submission_reference' => (string) Str::uuid(),
        'source' => 'storefront',
        'customer' => ['name' => 'Alice Walker', 'phone' => '+15551234567'],
        'shipping_address' => ['name' => 'Alice Walker', 'phone' => '+15551234567', 'line1' => '123 Main St', 'city' => 'Austin', 'country' => 'US'],
        'groups' => [
            ['product_id' => $this->product->id, 'mode' => 'retail', 'variant_id' => $this->variant->id, 'quantity' => 2],
        ],
    ]);

    $response = $this->get(route('user.commerce.orders.index'))->assertOk();

    // Verify help banner is removed
    $response->assertDontSee('Commerce orders help');

    // Verify order number and buyer
    $response->assertSee($order->number);
    $response->assertSee('Alice Walker');

    // Verify formatted price does NOT show 4 decimal places like 50.0000
    $response->assertDontSee('50.0000');
    $response->assertSee('50.00');

    // Verify top action buttons
    $response->assertSee('POS');
    $response->assertSee('Payment Services');
    $response->assertSee('Order settings');
    $response->assertSee('Products');

    // Verify quick status tabs
    $response->assertSee('All Orders');
    $response->assertSee('Awaiting Payment');
});

it('filters orders by search query and status', function () {
    $order1 = app(UnifiedOrderService::class)->create($this->workspace, [
        'submission_reference' => (string) Str::uuid(),
        'source' => 'storefront',
        'customer' => ['name' => 'Bob Marley', 'phone' => '+15559876543'],
        'shipping_address' => ['name' => 'Bob Marley', 'phone' => '+15559876543', 'line1' => '456 Reggae Way', 'city' => 'Miami', 'country' => 'US'],
        'groups' => [
            ['product_id' => $this->product->id, 'mode' => 'retail', 'variant_id' => $this->variant->id, 'quantity' => 1],
        ],
    ]);

    $order2 = app(UnifiedOrderService::class)->create($this->workspace, [
        'submission_reference' => (string) Str::uuid(),
        'source' => 'storefront',
        'customer' => ['name' => 'Charlie Brown', 'phone' => '+15553334444'],
        'shipping_address' => ['name' => 'Charlie Brown', 'phone' => '+15553334444', 'line1' => '789 Peanuts Rd', 'city' => 'Chicago', 'country' => 'US'],
        'groups' => [
            ['product_id' => $this->product->id, 'mode' => 'retail', 'variant_id' => $this->variant->id, 'quantity' => 1],
        ],
    ]);

    // Search for Bob
    $responseBob = $this->get(route('user.commerce.orders.index', ['search' => 'Bob']))->assertOk();
    $responseBob->assertSee('Bob Marley');
    $responseBob->assertDontSee('Charlie Brown');

    // Search by order number
    $responseOrder = $this->get(route('user.commerce.orders.index', ['search' => $order2->number]))->assertOk();
    $responseOrder->assertSee('Charlie Brown');
    $responseOrder->assertDontSee('Bob Marley');
});

it('marks an awaiting payment order paid straight from the orders list', function () {
    $order = app(UnifiedOrderService::class)->create($this->workspace, [
        'submission_reference' => (string) Str::uuid(),
        'source' => 'storefront',
        'customer' => ['name' => 'Alice Walker', 'phone' => '+15551234567'],
        'shipping_address' => ['name' => 'Alice Walker', 'phone' => '+15551234567', 'line1' => '123 Main St', 'city' => 'Austin', 'country' => 'US'],
        'groups' => [
            ['product_id' => $this->product->id, 'mode' => 'retail', 'variant_id' => $this->variant->id, 'quantity' => 1],
        ],
    ]);
    $order->update(['status' => 'awaiting_payment', 'payment_state' => 'unpaid', 'issues' => [], 'shipping_quote_required' => false, 'total' => '25.00']);

    $this->get(route('user.commerce.orders.index'))
        ->assertOk()
        ->assertSee('data-mark-paid', false)
        ->assertSee(route('user.commerce.orders.transition', $order), false);

    $this->from(route('user.commerce.orders.index'))
        ->put(route('user.commerce.orders.transition', $order), ['status' => 'paid'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('user.commerce.orders.index'));

    expect($order->fresh()->payment_state)->toBe('paid');

    $this->get(route('user.commerce.orders.index'))
        ->assertOk()
        ->assertDontSee('data-mark-paid', false);
});

it('shows the assigned payment receiver with a link to the receivers page', function () {
    $order = app(UnifiedOrderService::class)->create($this->workspace, [
        'submission_reference' => (string) Str::uuid(),
        'source' => 'storefront',
        'customer' => ['name' => 'Alice Walker', 'phone' => '+15551234567'],
        'shipping_address' => ['name' => 'Alice Walker', 'phone' => '+15551234567', 'line1' => '123 Main St', 'city' => 'Austin', 'country' => 'US'],
        'groups' => [
            ['product_id' => $this->product->id, 'mode' => 'retail', 'variant_id' => $this->variant->id, 'quantity' => 1],
        ],
    ]);
    $receiver = PaymentReceiver::query()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Rahim Collector',
        'username' => 'rahim',
        'password' => 'secret-password',
    ]);
    ReceiverEntry::query()->create([
        'workspace_id' => $this->workspace->id,
        'receiver_id' => $receiver->id,
        'order_id' => $order->id,
        'payment_method_id' => 'bkash',
        'payment_method_name' => 'bKash',
        'amount_minor' => 2500,
        'currency' => 'USD',
    ]);

    $this->get(route('user.commerce.orders.index'))
        ->assertOk()
        ->assertSee('data-order-receiver', false)
        ->assertSee('Rahim Collector')
        ->assertSee(route('user.commerce.receivers.index', ['receiver' => $receiver->id]), false);
});

function paidListOrder(object $test): Order
{
    $order = app(UnifiedOrderService::class)->create($test->workspace, [
        'submission_reference' => (string) Str::uuid(),
        'source' => 'storefront',
        'customer' => ['name' => 'Alice Walker', 'phone' => '+15551234567'],
        'shipping_address' => ['name' => 'Alice Walker', 'phone' => '+15551234567', 'line1' => '123 Main St', 'city' => 'Austin', 'country' => 'US'],
        'groups' => [
            ['product_id' => $test->product->id, 'mode' => 'retail', 'variant_id' => $test->variant->id, 'quantity' => 2],
        ],
    ]);
    $order->update(['status' => 'awaiting_payment', 'payment_state' => 'unpaid', 'issues' => [], 'shipping_quote_required' => false, 'total' => '50.00']);
    $test->put(route('user.commerce.orders.transition', $order), ['status' => 'paid'])->assertSessionHasNoErrors();

    return $order->fresh();
}

it('cancels a paid order whose payment never arrived with a reason and proof', function () {
    Storage::fake('public');
    $order = paidListOrder($this);
    expect($order->payment_state)->toBe('paid')->and($this->variant->fresh()->stock_quantity)->toBe(48);

    $this->get(route('user.commerce.orders.index'))->assertOk()->assertSee('data-cancel-unpaid', false);

    $this->from(route('user.commerce.orders.index'))
        ->put(route('user.commerce.orders.transition', $order), [
            'status' => 'cancelled',
            'cancel_kind' => 'payment_not_received',
            'cancel_reason' => 'We could not find your bKash payment.',
            'cancel_proof' => UploadedFile::fake()->image('statement.jpg'),
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('user.commerce.orders.index'));

    $order->refresh();
    $event = $order->events()->where('key', 'cancelled')->first();
    expect($order->status)->toBe('cancelled')
        ->and($order->payment_state)->toBe('unpaid')
        ->and($order->paid_at)->toBeNull()
        ->and($this->variant->fresh()->stock_quantity)->toBe(50)
        ->and($event->label)->toBe('Order cancelled – payment not received')
        ->and($event->note)->toBe('We could not find your bKash payment.');
    Storage::disk('public')->assertExists($event->attachment);

    $payload = app(UnifiedOrderService::class)->payload($order);
    expect($payload['cancellation']['reason'])->toBe('We could not find your bKash payment.')
        ->and($payload['cancellation']['proof_url'])->toContain($event->attachment);

    $this->get(route('user.commerce.orders.show', $order))->assertOk()->assertSee('We could not find your bKash payment.');
});

it('requires a reason when cancelling for a missing payment', function () {
    $order = paidListOrder($this);

    $this->put(route('user.commerce.orders.transition', $order), ['status' => 'cancelled', 'cancel_kind' => 'payment_not_received'])
        ->assertSessionHasErrors('cancel_reason');

    expect($order->fresh()->status)->toBe('paid');
});

it('reopens an order cancelled for a missing payment as paid and can cancel it again', function () {
    Storage::fake('public');
    $order = paidListOrder($this);
    $cancel = ['status' => 'cancelled', 'cancel_kind' => 'payment_not_received', 'cancel_reason' => 'Payment not found.'];
    $this->put(route('user.commerce.orders.transition', $order), $cancel)->assertSessionHasNoErrors();
    expect($this->variant->fresh()->stock_quantity)->toBe(50);

    $this->get(route('user.commerce.orders.index'))->assertOk()->assertSee('data-mark-paid', false);
    $this->get(route('user.commerce.orders.show', $order))->assertOk()->assertSee('data-reopen-paid', false);

    $this->put(route('user.commerce.orders.transition', $order), ['status' => 'paid'])->assertSessionHasNoErrors();

    $order->refresh();
    expect($order->status)->toBe('paid')
        ->and($order->payment_state)->toBe('paid')
        ->and($this->variant->fresh()->stock_quantity)->toBe(48)
        ->and($order->events()->where('key', 'paid')->exists())->toBeTrue()
        ->and($order->events()->where('key', 'cancelled')->exists())->toBeFalse()
        ->and(app(UnifiedOrderService::class)->payload($order)['cancellation'])->toBeNull();

    $this->put(route('user.commerce.orders.transition', $order), $cancel)->assertSessionHasNoErrors();
    expect($order->fresh()->status)->toBe('cancelled')->and($this->variant->fresh()->stock_quantity)->toBe(50);
});

it('does not mark a normally cancelled order paid', function () {
    $order = paidListOrder($this);
    $this->put(route('user.commerce.orders.transition', $order), ['status' => 'cancelled'])->assertSessionHasNoErrors();

    $this->put(route('user.commerce.orders.transition', $order), ['status' => 'paid'])->assertSessionHasErrors('status');

    expect($order->fresh()->status)->toBe('cancelled');
});
