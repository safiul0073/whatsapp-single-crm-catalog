<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Models\CashinRequest;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\ReferralSetting;
use App\Modules\Commerce\Storefront\Models\RefundRequest;
use App\Modules\Commerce\Storefront\Models\RewardLedgerEntry;
use App\Modules\Commerce\Storefront\Services\RefundRequestService;
use App\Modules\Commerce\Storefront\Services\RewardWalletService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->owner = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->owner);
    StoreOrderSetting::forWorkspace($this->workspace->id);
});

function makeReferralWorkspace($test): void
{
    $test->workspace->update(['settings' => [...(array) $test->workspace->settings, 'business_type' => 'referral']]);
    StoreFeatures::flush();
}

it('treats every store as traditional until the owner picks another type', function (): void {
    expect(StoreFeatures::type($this->workspace->id))->toBe('traditional')
        ->and(StoreFeatures::typeHas($this->workspace->id, 'referral'))->toBeFalse();

    $this->actingAs($this->owner)->get(route('user.commerce.refunds.index'))->assertNotFound();
    $this->actingAs($this->owner)->get(route('user.commerce.withdrawals.index'))->assertNotFound();
});

it('lets the owner pick the store type from storefront settings without losing other settings', function (): void {
    $this->workspace->update(['settings' => ['commerce' => ['currency' => 'BDT']]]);
    $config = ['name' => 'Shop', 'primary' => '#0866FF', 'hover' => '#0055D4', 'footer_color' => '#0A2540'];

    $this->actingAs($this->owner)->put(route('user.commerce.storefront.settings'), ['config' => $config, 'business_type' => 'spaceship'])->assertSessionHasErrors('business_type');
    $this->actingAs($this->owner)->put(route('user.commerce.storefront.settings'), ['config' => $config, 'business_type' => 'referral'])->assertSessionHasNoErrors();

    expect($this->workspace->fresh()->settings)->toMatchArray(['commerce' => ['currency' => 'BDT'], 'business_type' => 'referral'])
        ->and(StoreFeatures::typeHas($this->workspace->id, 'referral'))->toBeTrue();
    $this->actingAs($this->owner)->get(route('user.commerce.refunds.index'))->assertOk();
    $this->actingAs($this->owner)->get(route('user.commerce.withdrawals.index'))->assertOk()->assertSee('Asia/Dhaka');
});

it('saves the withdrawal schedule and rejects a window that closes before it opens', function (): void {
    makeReferralWorkspace($this);
    $schedule = ['cashin_enabled' => '1', 'withdrawal_frequency' => 'weekly', 'withdrawal_weekly_day' => 4, 'withdrawal_monthly_day' => 10, 'withdrawal_opens_at' => '10:00', 'withdrawal_closes_at' => '16:00', 'min_cashin_balance' => 100, 'max_cashin_amount' => 5000, 'cashin_methods' => ['bkash', 'bank']];

    $this->actingAs($this->owner)->put(route('user.commerce.withdrawals.schedule'), [...$schedule, 'withdrawal_closes_at' => '09:00'])->assertSessionHasErrors('withdrawal_closes_at');
    $this->actingAs($this->owner)->put(route('user.commerce.withdrawals.schedule'), [...$schedule, 'cashin_methods' => ['paypal']])->assertSessionHasErrors('cashin_methods.0');
    $this->actingAs($this->owner)->put(route('user.commerce.withdrawals.schedule'), $schedule)->assertSessionHasNoErrors();

    $settings = ReferralSetting::query()->where('workspace_id', $this->workspace->id)->firstOrFail();
    expect($settings->cashin_enabled)->toBeTrue()
        ->and($settings->withdrawal_frequency)->toBe('weekly')
        ->and($settings->withdrawal_weekly_day)->toBe(4)
        ->and($settings->withdrawal_closes_at)->toBe('16:00')
        ->and($settings->cashin_methods)->toBe(['bkash', 'bank']);
});

it('lets the owner settle a withdrawal and shows only this store\'s refund requests', function (): void {
    makeReferralWorkspace($this);
    ReferralSetting::query()->create(['workspace_id' => $this->workspace->id, 'enabled' => true, 'cashin_enabled' => true, 'refunds_enabled' => true]);
    $contact = Contact::withoutEvents(fn () => Contact::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Rahim', 'phone' => '+8801700000001', 'source' => 'website', 'opt_in_status' => 'unknown']));
    $customer = Customer::query()->create(['workspace_id' => $this->workspace->id, 'contact_id' => $contact->id, 'verified_phone' => '+8801700000001', 'verified_at' => now(), 'registered_at' => now()]);
    $wallet = app(RewardWalletService::class);
    $wallet->post($this->workspace->id, $customer->id, 5000, 'adjustment');
    $request = CashinRequest::query()->create(['workspace_id' => $this->workspace->id, 'customer_id' => $customer->id, 'amount_minor' => 2000, 'currency' => 'USD', 'method' => 'bkash', 'account_details' => '01700000001', 'status' => 'pending']);
    $wallet->post($this->workspace->id, $customer->id, -2000, 'cashin_hold', 'cashin-hold:'.$request->id, $request);

    $this->actingAs($this->owner)->put(route('user.commerce.withdrawals.update', $request->id), ['status' => 'paid', 'payout_reference' => 'TX-1'])->assertSessionHasNoErrors();
    expect($request->fresh()->status)->toBe('paid')
        ->and($request->fresh()->payout_reference)->toBe('TX-1')
        ->and($wallet->balance($this->workspace->id, $customer->id))->toBe(3000);
    $this->actingAs($this->owner)->put(route('user.commerce.withdrawals.update', $request->id), ['status' => 'rejected'])->assertStatus(422);
    expect($wallet->balance($this->workspace->id, $customer->id))->toBe(3000);
    $this->actingAs($this->owner)->get(route('user.commerce.withdrawals.export'))->assertOk();

    $stranger = User::factory()->create();
    app(WorkspaceResolver::class)->current($stranger)->update(['settings' => ['business_type' => 'referral']]);
    StoreFeatures::flush();
    $this->actingAs($stranger)->put(route('user.commerce.withdrawals.update', $request->id), ['status' => 'approved'])->assertNotFound();
    $this->actingAs($stranger)->get(route('user.commerce.refunds.show', 999))->assertNotFound();
    expect(RefundRequest::query()->count())->toBe(0);
});

it('shows a refund request to the owner and completes it by manual payout', function (): void {
    makeReferralWorkspace($this);
    ReferralSetting::query()->create(['workspace_id' => $this->workspace->id, 'enabled' => true, 'refunds_enabled' => true]);
    $contact = Contact::withoutEvents(fn () => Contact::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Rahim', 'phone' => '+8801700000001', 'source' => 'website', 'opt_in_status' => 'unknown']));
    $customer = Customer::query()->create(['workspace_id' => $this->workspace->id, 'contact_id' => $contact->id, 'verified_phone' => '+8801700000001', 'verified_at' => now(), 'registered_at' => now()]);
    $order = Order::query()->create(['workspace_id' => $this->workspace->id, 'contact_id' => $contact->id, 'number' => 'ORD-1', 'status' => 'completed', 'payment_state' => 'paid', 'currency' => 'USD', 'subtotal' => 100, 'total' => 100, 'submission_reference' => (string) Str::uuid()]);
    $refund = app(RefundRequestService::class)->submit($customer, $order, ['amount' => '40', 'reason' => 'damaged', 'details' => 'Broken zip'], (string) Str::uuid());
    expect($refund->status)->toBe('awaiting_admin');

    $this->actingAs($this->owner)->get(route('user.commerce.refunds.index'))->assertOk()->assertSee($refund->reference);
    $this->actingAs($this->owner)->get(route('user.commerce.refunds.show', $refund->id))->assertOk()->assertSee('Broken zip')->assertSee('Approve refund');
    $this->actingAs($this->owner)->put(route('user.commerce.refunds.transition', $refund->id), ['status' => 'completed', 'payout_method' => 'wallet'])->assertStatus(422);
    $this->actingAs($this->owner)->put(route('user.commerce.refunds.transition', $refund->id), ['status' => 'processing'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->put(route('user.commerce.refunds.transition', $refund->id), ['status' => 'completed', 'payout_method' => 'manual'])->assertSessionHasErrors(['payout_channel', 'payout_reference']);
    $this->actingAs($this->owner)->put(route('user.commerce.refunds.transition', $refund->id), ['status' => 'completed', 'payout_method' => 'manual', 'payout_channel' => 'nagad', 'payout_reference' => 'NG-7'])->assertSessionHasNoErrors();

    expect($refund->fresh()->status)->toBe('completed')
        ->and($order->fresh()->payment_state)->toBe('partially_refunded')
        ->and($order->fresh()->refunded_amount)->toEqual('40.0000')
        ->and(app(RewardWalletService::class)->balance($this->workspace->id, $customer->id))->toBe(0);
    $this->actingAs($this->owner)->get(route('user.commerce.refunds.show', $refund->id))->assertOk()->assertSee('NG-7')->assertSee('This request is closed.');
    $this->actingAs($this->owner)->get(route('user.commerce.refunds.index', ['tab' => 'completed']))->assertOk()->assertSee($refund->reference);

    $member = User::factory()->create();
    $this->actingAs($member)->get(route('user.commerce.refunds.show', $refund->id))->assertNotFound();
});

it('saves the sign-up milestone bonus and the shipped-order trigger from referral settings', function (): void {
    $settings = ['enabled' => '1', 'reward_trigger' => 'shipped_order', 'reward_scope' => 'first_order', 'reward_type' => 'percent', 'reward_value' => 10, 'min_order_amount' => 0, 'referee_discount_type' => 'none', 'referee_discount_value' => 0, 'referee_min_order' => 0, 'max_redeem_percent' => 50, 'min_spend_balance' => 0, 'signup_milestone_tiers' => [['count' => 15, 'reward' => 10], ['count' => '', 'reward' => ''], ['count' => 10, 'reward' => 5]]];

    $this->actingAs($this->owner)->put(route('user.commerce.referrals.settings'), [...$settings, 'signup_milestone_tiers' => [['count' => 0, 'reward' => 5]]])->assertSessionHasErrors('signup_milestone_tiers.0.count');
    $this->actingAs($this->owner)->put(route('user.commerce.referrals.settings'), [...$settings, 'signup_milestone_tiers' => [['count' => 10, 'reward' => 5], ['count' => 10, 'reward' => 6]]])->assertSessionHasErrors('signup_milestone_tiers.0.count');
    $this->actingAs($this->owner)->put(route('user.commerce.referrals.settings'), [...$settings, 'reward_trigger' => 'never'])->assertSessionHasErrors('reward_trigger');
    $this->actingAs($this->owner)->put(route('user.commerce.referrals.settings'), [...$settings, 'reward_trigger' => 'signup'])->assertSessionHasErrors('reward_trigger');
    $this->actingAs($this->owner)->put(route('user.commerce.referrals.settings'), $settings)->assertSessionHasNoErrors();

    $saved = ReferralSetting::query()->where('workspace_id', $this->workspace->id)->firstOrFail();
    expect($saved->reward_trigger)->toBe('shipped_order')
        ->and($saved->milestoneTiers())->toBe([['count' => 10, 'reward' => '5'], ['count' => 15, 'reward' => '10']]);
    $this->actingAs($this->owner)->get(route('user.commerce.referrals.index'))->assertOk()->assertSee('Bonus 1: Friends who log in')->assertSee('Bonus 2: Friend places an order');
});

it('lists bonus payouts in tracking and shows one customer\'s reward history', function (): void {
    $contact = Contact::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Rina', 'phone' => '+8801700000009']);
    $customer = Customer::query()->create(['workspace_id' => $this->workspace->id, 'contact_id' => $contact->id, 'verified_phone' => '+8801700000009', 'verified_at' => now(), 'registered_at' => now()]);
    $wallet = app(RewardWalletService::class);
    $wallet->post($this->workspace->id, $customer->id, 20000, 'signup_milestone', 'milestone:50:'.$customer->id.':1', null, 'Bonus: 50 invited friends logged in');
    $wallet->post($this->workspace->id, $customer->id, -5000, 'redeem', null, null, 'Used on order A-1');

    $this->actingAs($this->owner)->get(route('user.commerce.referrals.index', ['tab' => 'tracking']))->assertOk()
        ->assertSee('Bonuses paid')->assertSee('Bonus 1: friends logged in')->assertSee('Bonus: 50 invited friends logged in')
        ->assertSee('Extra: Top Referrer Bonus')->assertDontSee('Reward history');

    $this->actingAs($this->owner)->get(route('user.commerce.referrals.index', ['tab' => 'wallets', 'wallet' => $customer->id]))->assertOk()
        ->assertSee('Reward history')->assertSee('Rina')->assertSee('Spent on an order')->assertSee('Used on order A-1');
});

it('refreshes the storefront referral page when the owner saves referral settings', function (): void {
    Queue::fake();
    $settings = ['enabled' => '1', 'reward_trigger' => 'shipped_order', 'reward_scope' => 'first_order', 'reward_type' => 'fixed', 'reward_value' => 5, 'min_order_amount' => 0, 'referee_discount_type' => 'none', 'referee_discount_value' => 0, 'referee_min_order' => 0, 'max_redeem_percent' => 100, 'min_spend_balance' => 0, 'signup_milestone_count' => 50, 'signup_milestone_reward' => 5];

    $this->actingAs($this->owner)->put(route('user.commerce.referrals.settings'), $settings)->assertSessionHasNoErrors();

    Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->workspace === $this->workspace->id && $job->tags === ['referral/program']);
});

function makeWalletCustomer(int $workspace, int $balance = 12000): Customer
{
    $contact = Contact::withoutEvents(fn () => Contact::query()->create(['workspace_id' => $workspace, 'name' => 'Mina', 'phone' => '+8801700000021', 'source' => 'website', 'opt_in_status' => 'unknown']));
    $customer = Customer::query()->create(['workspace_id' => $workspace, 'contact_id' => $contact->id, 'verified_phone' => '+8801700000021', 'verified_at' => now(), 'registered_at' => now()]);
    app(RewardWalletService::class)->post($workspace, $customer->id, $balance, 'signup_milestone');

    return $customer;
}

it('lets the owner add to, deduct from or set a customer\'s reward balance', function (string $direction, string $amount, int $change, int $balance): void {
    $customer = makeWalletCustomer($this->workspace->id);

    $this->actingAs($this->owner)->get(route('user.commerce.referrals.index', ['tab' => 'wallets']))->assertOk()
        ->assertSee('Edit balance')->assertSee('data-balance="120.00"', false);
    $this->actingAs($this->owner)->post(route('user.commerce.referrals.wallets.adjust'), ['customer_id' => $customer->id, 'direction' => $direction, 'amount' => $amount, 'expected_balance' => '120.00', 'note' => 'Loyal customer'])
        ->assertSessionHasNoErrors()->assertRedirect(route('user.commerce.referrals.index', ['tab' => 'wallets']));

    $entry = RewardLedgerEntry::query()->where('customer_id', $customer->id)->latest('id')->firstOrFail();
    expect($entry->only(['type', 'amount_minor', 'balance_after_minor', 'note', 'created_by']))
        ->toBe(['type' => 'adjustment', 'amount_minor' => $change, 'balance_after_minor' => $balance, 'note' => 'Loyal customer', 'created_by' => $this->owner->id])
        ->and(app(RewardWalletService::class)->balance($this->workspace->id, $customer->id))->toBe($balance);
})->with([
    'add' => ['credit', '30', 3000, 15000],
    'deduct' => ['debit', '20.50', -2050, 9950],
    'set higher' => ['set', '150', 3000, 15000],
    'set lower' => ['set', '50', -7000, 5000],
    'clear' => ['set', '0', -12000, 0],
]);

it('refuses a reward balance change that is not possible', function (array $data, string $field): void {
    $customer = makeWalletCustomer($this->workspace->id);

    $this->actingAs($this->owner)->post(route('user.commerce.referrals.wallets.adjust'), ['customer_id' => $customer->id, 'direction' => 'set', 'amount' => '150', 'note' => 'Bonus', ...$data])
        ->assertSessionHasErrors($field)->assertRedirect(route('user.commerce.referrals.index', ['tab' => 'wallets']));

    expect(RewardLedgerEntry::query()->where('customer_id', $customer->id)->count())->toBe(1);
})->with([
    'no reason' => [['note' => ''], 'note'],
    'unknown action' => [['direction' => 'double'], 'direction'],
    'adding zero' => [['direction' => 'credit', 'amount' => '0'], 'amount'],
    'deducting too much' => [['direction' => 'debit', 'amount' => '120.01'], 'amount'],
    'same balance' => [['amount' => '120'], 'amount'],
    'balance moved since the page loaded' => [['expected_balance' => '100.00'], 'amount'],
]);

it('keeps reward balance changes inside the store and behind the manage permission', function (): void {
    $customer = makeWalletCustomer($this->workspace->id);
    $change = ['customer_id' => $customer->id, 'direction' => 'credit', 'amount' => '10', 'note' => 'Bonus'];

    $stranger = User::factory()->create();
    app(WorkspaceResolver::class)->current($stranger);
    $this->actingAs($stranger)->post(route('user.commerce.referrals.wallets.adjust'), $change)->assertNotFound();

    $role = WorkspaceRole::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Referral viewer', 'is_system' => false]);
    foreach (['workspace.view', 'commerce.referrals.view'] as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $this->workspace->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $viewer = User::factory()->create();
    $this->workspace->members()->attach($viewer, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);
    $this->withSession(['active_workspace_id' => $this->workspace->id]);
    $this->actingAs($viewer)->get(route('user.commerce.referrals.index', ['tab' => 'wallets']))->assertOk()->assertSee('Mina')->assertDontSee('Edit balance');
    $this->actingAs($viewer)->post(route('user.commerce.referrals.wallets.adjust'), $change)->assertForbidden();

    expect(app(RewardWalletService::class)->balance($this->workspace->id, $customer->id))->toBe(12000);
});
