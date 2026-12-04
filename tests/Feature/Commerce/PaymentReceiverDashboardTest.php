<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\PaymentReceiver;
use App\Modules\Commerce\Models\ReceiverEntry;
use App\Modules\Commerce\Models\ReceiverSettlement;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->owner = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->owner);
    StoreOrderSetting::forWorkspace($this->workspace->id);
});

function receiverDashboardEntry($test, PaymentReceiver $receiver, int $amountMinor, string $service): ReceiverEntry
{
    $order = Order::query()->create(['workspace_id' => $test->workspace->id, 'number' => 'R-'.Str::random(6), 'status' => 'awaiting_payment', 'currency' => 'USD', 'subtotal' => 0, 'total' => $amountMinor / 100]);

    return ReceiverEntry::query()->create(['workspace_id' => $test->workspace->id, 'receiver_id' => $receiver->id, 'order_id' => $order->id, 'payment_method_id' => Str::slug($service), 'payment_method_name' => $service, 'amount_minor' => $amountMinor, 'currency' => 'USD', 'status' => 'pending']);
}

it('lets the owner add and update receivers with their own password', function (): void {
    $this->actingAs($this->owner)->post(route('user.commerce.receivers.store'), ['name' => 'Rahim', 'username' => 'Rahim', 'password' => 'short'])->assertSessionHasErrors('password');
    $this->actingAs($this->owner)->post(route('user.commerce.receivers.store'), ['name' => 'Rahim', 'username' => 'Rahim', 'password' => 'secret-pass-1', 'active' => '1'])->assertSessionHasNoErrors();
    $receiver = PaymentReceiver::query()->sole();
    expect($receiver->username)->toBe('rahim')->and(Hash::check('secret-pass-1', $receiver->password))->toBeTrue();

    $this->actingAs($this->owner)->post(route('user.commerce.receivers.store'), ['name' => 'Other', 'username' => 'rahim', 'password' => 'secret-pass-2'])->assertSessionHasErrors('username');
    $this->actingAs($this->owner)->put(route('user.commerce.receivers.update', $receiver), ['name' => 'Rahim Uddin', 'username' => 'rahim', 'password' => ''])->assertSessionHasNoErrors();
    expect($receiver->fresh())->name->toBe('Rahim Uddin')->active->toBeFalse()
        ->and(Hash::check('secret-pass-1', $receiver->fresh()->password))->toBeTrue();
});

it('lets the owner add receiver accounts, assign unmatched payments and turn on a service without account details', function (): void {
    $rahim = PaymentReceiver::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Rahim', 'username' => 'rahim', 'password' => 'secret-pass-1']);
    $this->actingAs($this->owner)->post(route('user.commerce.receivers.accounts.store', $rahim), ['service' => 'Cash App', 'account_name' => '...'])->assertSessionHasErrors('account_name');
    $this->actingAs($this->owner)->post(route('user.commerce.receivers.accounts.store', $rahim), ['service' => 'Cash App', 'account_name' => 'Rahim  Khan'])->assertSessionHasNoErrors();
    $account = $rahim->accounts()->sole();
    expect($account->normalized_name)->toBe('rahim khan');

    $entry = receiverDashboardEntry($this, $rahim, 5000, 'Cash App');
    $entry->update(['receiver_id' => null, 'receiver_name' => 'R. Khan']);
    $this->actingAs($this->owner)->get(route('user.commerce.receivers.index', ['tab' => 'entries', 'status' => 'unassigned']))->assertOk()
        ->assertSee('Unassigned')->assertSee('Customer typed: R. Khan')->assertSee('Rahim Khan');
    $this->actingAs($this->owner)->put(route('user.commerce.receivers.entries.decide', $entry), ['status' => 'confirmed'])->assertStatus(422);
    $this->actingAs($this->owner)->put(route('user.commerce.receivers.entries.assign', $entry), ['receiver_id' => $rahim->id])->assertRedirect();
    expect($entry->fresh()->receiver_id)->toBe($rahim->id);

    $method = ['id' => 'cash-app', 'name' => 'Cash App', 'recipient_details' => '', 'instructions' => 'Message us on WhatsApp for today\'s account.', 'active' => '1', 'sort_order' => 0];
    $this->actingAs($this->owner)->put(route('user.commerce.payment-services.update'), ['payment_methods' => [$method]])->assertSessionHasNoErrors();
    expect(StoreOrderSetting::paymentMethods($this->workspace->id, true))->toHaveCount(1);

    $this->actingAs($this->owner)->delete(route('user.commerce.receivers.accounts.destroy', [$rahim, $account]))->assertRedirect();
    expect($rahim->accounts()->count())->toBe(0);
});

it('shows owner totals per receiver and service, confirms payments and marks handovers received', function (): void {
    $rahim = PaymentReceiver::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Rahim', 'username' => 'rahim', 'password' => 'secret-pass-1']);
    $karim = PaymentReceiver::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Karim', 'username' => 'karim', 'password' => 'secret-pass-1']);
    $zelle = receiverDashboardEntry($this, $rahim, 10000, 'Zelle');
    receiverDashboardEntry($this, $karim, 2500, 'Cash App');

    $this->actingAs($this->owner)->put(route('user.commerce.receivers.entries.decide', $zelle), ['status' => 'confirmed'])->assertRedirect();
    expect($zelle->fresh())->status->toBe('confirmed')->decided_by_type->toBe('user');
    $settlement = ReceiverSettlement::query()->create(['workspace_id' => $this->workspace->id, 'receiver_id' => $rahim->id, 'amount_minor' => 4000, 'currency' => 'USD', 'method' => 'Bank', 'status' => 'sent']);

    $this->actingAs($this->owner)->get(route('user.commerce.receivers.index'))->assertOk()
        ->assertSee('Rahim')->assertSee('Karim')->assertSee('Zelle')->assertSee('Cash App')->assertSee('60.00')->assertSee('25.00');

    $this->actingAs($this->owner)->put(route('user.commerce.receivers.settlements.received', $settlement))->assertRedirect();
    expect($settlement->fresh())->status->toBe('received')->received_by->toBe($this->owner->id);
});

it('hides other stores receivers from the owner', function (): void {
    $other = User::factory()->create();
    $otherWorkspace = app(WorkspaceResolver::class)->current($other);
    $receiver = PaymentReceiver::query()->create(['workspace_id' => $otherWorkspace->id, 'name' => 'Stranger', 'username' => 'stranger', 'password' => 'secret-pass-1']);

    $this->actingAs($this->owner)->put(route('user.commerce.receivers.update', $receiver), ['name' => 'Hacked', 'username' => 'stranger'])->assertNotFound();
    $this->actingAs($this->owner)->delete(route('user.commerce.receivers.destroy', $receiver))->assertNotFound();
    $account = $receiver->accounts()->create(['workspace_id' => $otherWorkspace->id, 'service' => 'Zelle', 'account_name' => 'Stranger']);
    $this->actingAs($this->owner)->post(route('user.commerce.receivers.accounts.store', $receiver), ['service' => 'Zelle', 'account_name' => 'Mine'])->assertNotFound();
    $this->actingAs($this->owner)->delete(route('user.commerce.receivers.accounts.destroy', [$receiver, $account]))->assertNotFound();
    $entry = ReceiverEntry::query()->create(['workspace_id' => $this->workspace->id, 'order_id' => Order::query()->create(['workspace_id' => $this->workspace->id, 'number' => 'X-1', 'status' => 'awaiting_payment', 'currency' => 'USD', 'subtotal' => 0, 'total' => 1])->id, 'payment_method_id' => 'zelle', 'payment_method_name' => 'Zelle', 'amount_minor' => 100, 'currency' => 'USD']);
    $this->actingAs($this->owner)->put(route('user.commerce.receivers.entries.assign', $entry), ['receiver_id' => $receiver->id])->assertSessionHasErrors('receiver_id');
    $this->actingAs($this->owner)->get(route('user.commerce.receivers.index'))->assertOk()->assertDontSee('Stranger');
});

it('lets the owner assign an unmatched payment from the order page', function (): void {
    $rahim = PaymentReceiver::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Rahim', 'username' => 'rahim', 'password' => 'secret-pass-1']);
    $entry = receiverDashboardEntry($this, $rahim, 7800, 'Cash App');
    $entry->update(['receiver_id' => null, 'receiver_name' => 'R. Khan']);

    $this->actingAs($this->owner)->get(route('user.commerce.orders.show', $entry->order_id))->assertOk()
        ->assertSee('Unassigned')->assertSee('Customer typed: R. Khan')->assertSee(route('user.commerce.receivers.entries.assign', $entry), false);

    $this->actingAs($this->owner)->put(route('user.commerce.receivers.entries.assign', $entry), ['receiver_id' => $rahim->id, 'redirect_to' => 'order'])
        ->assertRedirect(route('user.commerce.orders.show', $entry->order_id));
    expect($entry->fresh()->receiver_id)->toBe($rahim->id);
});
