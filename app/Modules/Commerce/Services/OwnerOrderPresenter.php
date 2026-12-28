<?php

namespace App\Modules\Commerce\Services;

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderBox;
use App\Modules\Commerce\Models\OrderEvent;
use App\Modules\Commerce\Models\OrderPayment;
use App\Modules\Commerce\Models\PaymentReceiver;
use App\Modules\Commerce\Models\ReceiverEntry;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\CustomerAddress;
use App\Modules\Commerce\Storefront\Services\OrderEditRequestService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Orders as the owner web app shows them. Only chosen fields leave the server, and names, money and
 * payment details are left out for team members whose role does not include them.
 */
class OwnerOrderPresenter
{
    private const ADDRESS_FIELDS = ['line1', 'line2', 'city', 'state', 'postal_code', 'country'];

    public function __construct(
        protected UnifiedOrderService $orders,
        protected OrderWorkflowService $workflow,
        protected OrderInventoryService $inventory,
        protected OrderMessageService $messages,
        protected OrderEditRequestService $editRequests,
        protected WorkspaceResolver $workspaces,
    ) {}

    /** @return array<string, mixed> */
    public function row(Order $order, User $user): array
    {
        $showsPayments = $user->can('commerce.orders.payments.view');
        $showsCustomer = $user->can('commerce.orders.customer.view');
        $showsMoney = $user->can('commerce.orders.summary.view');
        $canUpdate = $user->can('commerce.orders.update');
        $customer = $this->customer($order);
        $first = $order->items->first();

        return [
            'id' => $order->id,
            'number' => $order->number,
            'tracking' => $order->tracking_number ?: $order->tracking_code,
            'status' => $order->status,
            'payment_state' => $showsPayments ? $order->payment_state : null,
            'source' => $order->source,
            'customer' => $showsCustomer ? ['name' => $customer['name'], 'contact' => $customer['phone'] ?: $customer['email']] : null,
            'product' => $first?->product_name,
            'image_url' => $first ? ($first->productImages()[0]['url'] ?? null) : null,
            'pieces' => (int) $order->items->sum('quantity'),
            'products_count' => $order->items->pluck('product_name')->unique()->count(),
            'currency' => $order->currency,
            'total' => $showsMoney ? $this->money($order, $order->total ?? $order->subtotal) : null,
            'balance_due' => $showsPayments && $order->source === 'pos' ? $order->balanceDue() : null,
            'receiver' => $showsPayments ? $order->receiverEntry?->receiver?->name : null,
            'has_edit_request' => (bool) $order->has_pending_edit_request,
            'has_contact' => $order->contact_id !== null,
            'created_at' => $order->created_at?->toIso8601String(),
            'can' => [
                'mark_paid' => $canUpdate && $order->payment_state !== 'paid' && $order->source !== 'pos'
                    && (in_array($order->status, ['awaiting_payment', 'payment_declined'], true) || ($order->status === 'cancelled' && filled($order->events->firstWhere('key', 'cancelled')?->note))),
                'cancel_unpaid' => $canUpdate && $this->canCancelUnpaid($order),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function detail(Order $order, User $user): array
    {
        $order->unsetRelations()->load(['contact.identities', 'conversation', 'payments.staff', 'groups', 'boxes.group', 'boxes.contents.item']);
        $payload = $this->orders->payload($order);
        $showsMoney = $user->can('commerce.orders.summary.view');
        $showsPayments = $user->can('commerce.orders.payments.view');
        $showsCustomer = $user->can('commerce.orders.customer.view');
        $canUpdate = $user->can('commerce.orders.update');
        $isOwner = $this->workspaces->current($user)?->isOwner($user) ?? false;
        $next = $canUpdate ? $this->workflow->nextSteps($order) : [];
        $cancelled = $order->status === 'cancelled' ? $order->events->firstWhere('key', 'cancelled') : null;
        $items = $this->items($order, $payload['items'], $showsMoney);

        return [
            'id' => $order->id,
            'number' => $order->number,
            'status' => $order->status,
            'source' => $order->source,
            'fulfillment_type' => $order->fulfillment_type,
            'payment_state' => $showsPayments ? $order->payment_state : null,
            'currency' => $order->currency,
            'created_at' => $order->created_at?->toIso8601String(),
            'tracking_code' => $order->tracking_code,
            'issues' => array_values($order->issues ?? []),
            'needs_quote' => (bool) $order->shipping_quote_required,
            'hold_expires_at' => $payload['hold_expires_at'],
            'hold_lapsed' => $payload['hold_lapsed'],
            'cancellation' => $cancelled ? [
                'reason' => $cancelled->note,
                'proof_url' => $this->publicUrl($cancelled->attachment),
            ] : null,
            'progress' => $this->progress($order),
            'next' => $next,
            'items' => $items,
            'boxes' => $order->boxes->map(fn (OrderBox $box): array => $this->box($box, collect($items)->keyBy('id')))->all(),
            'customer' => $showsCustomer ? $this->customer($order) + ['contact_id' => $order->contact_id, 'address' => $this->contactAddress($order)] : null,
            'delivery' => $order->source === 'pos' && $order->fulfillment_type !== 'delivery' ? null : $this->delivery($order, $showsCustomer),
            'summary' => $showsMoney ? $this->summary($order) : null,
            'payment' => $showsPayments ? $this->payment($order, $user->can('commerce.orders.payments.manage')) : null,
            'shipment' => $order->courierDetails(),
            'timeline' => $this->timeline($order, $payload['timeline']),
            'edit_request' => ($request = $this->editRequests->latest($order)) && in_array($request->status, ['pending', 'approved', 'used'], true)
                ? ['id' => $request->id] + ($showsMoney ? [] : ['previous_total' => null, 'new_total' => null, 'difference' => null]) + $this->editRequests->requestPayload($request, $order)
                : null,
            'invoice' => [
                'url' => $order->invoiceUrl(),
                'number' => $order->invoice_number,
                'sent_at' => $order->invoice_sent_at?->toIso8601String(),
            ],
            'message' => $canUpdate ? $this->message($order, $showsCustomer) : null,
            'conversation_url' => $order->conversation ? route('user.inbox.index', ['conversation' => $order->conversation->id]) : null,
            'slip_recipients' => $canUpdate ? array_values(StoreOrderSetting::forWorkspace($order->workspace_id)->packing_slip_recipients ?? []) : [],
            'links' => ['classic' => route('user.commerce.orders.show', $order)],
            'can' => $this->abilities($order, $user, $canUpdate, $isOwner, $items),
        ];
    }

    /**
     * Totals the server worked out for lines that are not saved yet: one per form row, then one per box.
     *
     * @param  array<string, mixed>  $preview  UnifiedOrderService::preview()
     * @param  list<int>  $rows  the form row each line belongs to, in line order
     * @return array<string, mixed>
     */
    public function preview(array $preview, array $rows, ?Order $original = null): array
    {
        $precision = $preview['precision'];
        $total = fn (iterable $groups): string => OrderMoney::decimal(
            (int) collect($groups)->flatMap(fn (array $group): array => $group['items'])->sum(fn (array $item): int => OrderMoney::minor($item['line_total'], $precision)),
            $precision,
        );
        $line = fn (iterable $groups): array => ['pieces' => (int) collect($groups)->sum('quantity'), 'total' => $total($groups)];
        $change = null;
        if ($original?->total !== null && $preview['total'] !== null) {
            $minor = OrderMoney::minor($preview['total'], $precision) - OrderMoney::minor($original->total, $precision);
            $change = ($minor < 0 ? '-' : '').OrderMoney::decimal(abs($minor), $precision);
        }

        return [
            'currency' => $preview['currency'],
            'lines' => collect(array_slice($preview['groups'], 0, count($rows)))->groupBy(fn (array $group, int $index): int => $rows[$index])->map($line)->all() ?: (object) [],
            'boxes' => collect(array_slice($preview['groups'], count($rows)))->groupBy(fn (array $group): string => (string) ($group['pack_snapshot']['pack_instance_id'] ?? ''))->map($line)->values()->all(),
            'subtotal' => $preview['subtotal'],
            'discount' => $preview['discount_amount'],
            'shipping' => $preview['shipping_amount'],
            'shipping_required' => $preview['shipping_required'],
            'needs_quote' => $preview['shipping_quote_required'],
            'total' => $preview['total'],
            'change' => $change,
            'shipping_method_id' => $preview['shipping_method_id'],
            'shipping_options' => array_map(fn (array $option): array => ['id' => $option['id'], 'name' => $option['name'], 'price' => $option['price']], $preview['shipping_options']),
            'short' => array_values(array_filter($preview['availability'], fn (array $stock): bool => $stock['required'] > $stock['available'])),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, bool>
     */
    protected function abilities(Order $order, User $user, bool $canUpdate, bool $isOwner, array $items): array
    {
        $isUnpaidCounterSale = $order->source !== 'pos' || ($order->fulfillment_type !== 'pickup' && $order->payments->isEmpty());

        return [
            'edit' => $canUpdate && $order->isEditable(),
            'confirm_details' => $user->can('commerce.orders.create') && $order->source === 'native_whatsapp' && $order->status === 'needs_details' && $order->groups->isEmpty(),
            'quote' => $canUpdate && $isUnpaidCounterSale && in_array($order->status, ['requested', 'needs_details', 'quoted', 'awaiting_payment'], true) && in_array($order->issues ?? [], [[], ['Delivery address required.']], true),
            'hold' => $canUpdate && $order->status === 'awaiting_payment' && $order->payment_state !== 'paid',
            'cancel_unpaid' => $canUpdate && $this->canCancelUnpaid($order),
            'shipment' => $canUpdate && in_array($order->status, ['shipped', 'completed'], true),
            'pack' => $canUpdate && in_array($order->status, ['paid', 'processing', 'packed'], true) && ($order->source !== 'pos' || $order->fulfillment_type === 'delivery'),
            'add_box' => $canUpdate && in_array($order->status, ['paid', 'processing'], true) && collect($items)->contains(fn (array $item): bool => $item['can_box']),
            'edit_customer' => $user->can('commerce.orders.customer.edit'),
            'manage_payment' => $user->can('commerce.orders.payments.manage') && $order->source !== 'pos',
            'pos_payment' => $order->source === 'pos' && $user->can('commerce.pos.use') && $user->can('commerce.orders.payments.manage') && $order->total !== null && ! $order->shipping_quote_required && (float) $order->balanceDue() > 0 && $order->status !== 'cancelled',
            'pos_pickup' => $order->source === 'pos' && $user->can('commerce.pos.use') && $user->can('commerce.orders.payments.manage') && $order->fulfillment_type === 'pickup' && ! in_array($order->status, ['completed', 'cancelled'], true),
            'send' => $canUpdate,
            'chat' => $order->contact_id !== null && $user->canAny(['inbox.view', 'inbox.assigned_only']),
            'delete' => $isOwner,
        ];
    }

    protected function canCancelUnpaid(Order $order): bool
    {
        return $order->source !== 'pos' && $order->payment_state === 'paid' && in_array($order->status, ['paid', 'processing', 'packed'], true);
    }

    /** @return array{name: ?string, phone: ?string, email: ?string} */
    protected function customer(Order $order): array
    {
        $read = fn (string $field): ?string => $order->contact?->{$field} ?: ($order->customer_snapshot[$field] ?? null) ?: ($order->shipping_address[$field] ?? null);

        return ['name' => $read('name'), 'phone' => $read('phone'), 'email' => $read('email')];
    }

    /** @return array<string, ?string>|null */
    protected function contactAddress(Order $order): ?array
    {
        $customer = $order->contact_id ? Customer::query()->where('workspace_id', $order->workspace_id)->where('contact_id', $order->contact_id)->first() : null;
        $saved = $customer ? CustomerAddress::query()->where('customer_id', $customer->id)->where('is_default', true)->first()?->address : null;

        return $this->address($saved ?? $order->contact?->custom_fields['address'] ?? $order->customer_snapshot['address'] ?? $order->shipping_address);
    }

    /**
     * @param  array<string, mixed>|null  $address
     * @return array<string, ?string>|null
     */
    protected function address(?array $address): ?array
    {
        $fields = collect(self::ADDRESS_FIELDS)->mapWithKeys(fn (string $field): array => [$field => $address[$field] ?? null])->all();

        return array_filter($fields) === [] ? null : $fields;
    }

    /** @return array<string, mixed> */
    protected function delivery(Order $order, bool $showsCustomer): array
    {
        return [
            'name' => $showsCustomer ? ($order->shipping_address['name'] ?? null) : null,
            'phone' => $showsCustomer ? ($order->shipping_address['phone'] ?? null) : null,
            'address' => $this->address($order->shipping_address),
            'locked' => $order->hasCompleteShippingAddress(),
            'method' => $order->delivery_method,
            'notes' => $order->delivery_notes,
            'duties' => $order->duties_disclosure,
        ];
    }

    /** @return array<string, mixed> */
    protected function summary(Order $order): array
    {
        $badge = $order->badgeDiscount();
        $reward = $order->rewardWalletAmount();

        return [
            'subtotal' => $this->money($order, $order->subtotal),
            'discount' => $order->priceDiscountAmount(),
            'badge' => $badge ? ['name' => $badge['name'], 'amount' => $this->money($order, $badge['amount'])] : null,
            'reward' => (float) $reward > 0 ? $reward : null,
            'shipping' => $order->shipping_quote_required ? null : $this->money($order, $order->shipping_amount),
            'free_shipping' => $order->hasFreeShipping(),
            'total' => $this->money($order, $order->total),
        ];
    }

    /** @return array<string, mixed> */
    protected function payment(Order $order, bool $canManage): array
    {
        $entries = ReceiverEntry::query()->where('order_id', $order->id)->with('receiver')->latest()->get();
        $evidence = $order->payment_evidence;
        $receipts = $evidence['receipts'] ?? (filled($evidence['receipt_path'] ?? null) ? [['path' => $evidence['receipt_path']]] : []);
        $balance = $order->balanceDue();
        $methods = $order->source === 'pos'
            ? app(PosService::class)->paymentMethods($order->workspace_id)
            : array_map(fn (array $method): array => ['id' => $method['id'], 'name' => $method['name']], StoreOrderSetting::paymentMethods($order->workspace_id, true));
        $methodNames = array_column($methods, 'name', 'id');

        return [
            'total' => $this->money($order, $order->total),
            'paid' => $order->paidAmount(),
            'balance_due' => $balance,
            'has_balance' => $balance !== null && (float) $balance > 0 && $order->status !== 'cancelled',
            'url' => $order->payment_url,
            'instructions' => $order->payment_instructions,
            'evidence' => $evidence ? [
                'method_id' => $evidence['method']['id'] ?? null,
                'method' => $evidence['method']['name'] ?? null,
                'transaction_id' => $evidence['transaction_id'] ?? null,
                'amount' => $evidence['amount'] ?? null,
                'note' => $evidence['note'] ?? null,
                'fields' => collect($evidence['fields'] ?? [])->filter(fn (mixed $value): bool => is_scalar($value))->map(fn (mixed $value, string|int $name): array => ['label' => (string) str((string) $name)->replace('_', ' ')->title(), 'value' => (string) $value])->values()->all(),
                'receipts' => collect($receipts)->keys()->map(fn (int $index): string => route('api.v1.owner.commerce.orders.receipt', ['workspace' => $order->workspace_id, 'order' => $order->id, 'index' => $index, 'preview' => 1], false))->all(),
            ] : null,
            'records' => $order->payments->map(fn (OrderPayment $payment): array => [
                'id' => $payment->id,
                'amount' => $this->money($order, $payment->amount),
                'method' => $methodNames[$payment->method] ?? str($payment->method)->headline()->toString(),
                'reference' => $payment->reference,
                'staff' => $payment->staff?->name,
                'recorded_at' => $payment->recorded_at?->toIso8601String(),
            ])->all(),
            'receivers' => $entries->map(fn (ReceiverEntry $entry): array => [
                'id' => $entry->id,
                'receiver' => $entry->receiver?->name,
                'method' => $entry->payment_method_name,
                'currency' => $entry->currency,
                'amount' => OrderMoney::decimal($entry->amount_minor, $order->moneyPrecision()),
                'typed_name' => $entry->receiver_name,
                'status' => $entry->status,
            ])->all(),
            'receiver_options' => $canManage && $entries->contains('status', 'pending')
                ? PaymentReceiver::query()->where('workspace_id', $order->workspace_id)->orderBy('name')->get(['id', 'name'])->map(fn (PaymentReceiver $receiver): array => ['id' => $receiver->id, 'name' => $receiver->name])->all()
                : [],
            'methods' => $canManage ? $methods : [],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines  item lines of UnifiedOrderService::payload()
     * @return list<array<string, mixed>>
     */
    protected function items(Order $order, array $lines, bool $showsMoney): array
    {
        $boxed = $order->boxes->flatMap->contents->groupBy('order_item_id')->map(fn (Collection $contents): int => (int) $contents->sum('quantity'));
        $modes = $order->groups->pluck('mode', 'id');

        return array_map(function (array $item) use ($order, $boxed, $modes, $showsMoney): array {
            $loose = max(0, $item['quantity'] - ($boxed[$item['id']] ?? 0));

            return [
                'id' => $item['id'],
                'name' => $item['product_name'],
                'sku' => $item['sku'],
                'color' => $item['color_name'],
                'color_hex' => $item['color_hex'],
                'size' => $item['size'],
                'image_url' => $item['image_url'],
                'quantity' => $item['quantity'],
                'loose' => $loose,
                'can_box' => $loose > 0 && ($modes[$item['group_id'] ?? null] ?? null) !== 'wholesale',
                'unit_price' => $showsMoney ? $item['unit_price'] : null,
                'total' => $showsMoney ? $item['line_total'] : null,
                'loose_total' => $showsMoney ? ($loose === $item['quantity'] ? $item['line_total'] : OrderMoney::decimal(OrderMoney::minor($item['unit_price'], $order->moneyPrecision()) * $loose, $order->moneyPrecision())) : null,
            ];
        }, $lines);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    protected function box(OrderBox $box, Collection $items): array
    {
        return [
            'id' => $box->id,
            'label' => $box->label,
            'name' => $box->group?->pack_snapshot['name'] ?? null,
            'packed_at' => $box->packed_at?->toIso8601String(),
            'pieces' => (int) $box->contents->sum('quantity'),
            'contents' => $box->contents->map(fn ($content): array => ['item_id' => $content->order_item_id, 'quantity' => $content->quantity]
                + collect($items->get($content->order_item_id, []))->only(['name', 'color', 'color_hex', 'size', 'image_url'])->all())->all(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return list<array<string, mixed>>
     */
    protected function timeline(Order $order, array $steps): array
    {
        if ($order->events->isEmpty()) {
            return array_map(fn (array $step): array => ['key' => $step['key'], 'label' => $step['label'], 'at' => $step['date'], 'note' => null, 'attachment_url' => null, 'done' => $step['state'] === 'complete'], $steps);
        }

        return $order->events->map(fn (OrderEvent $event): array => [
            'key' => (string) $event->key,
            'label' => $event->label,
            'at' => $event->occurred_at?->toIso8601String(),
            'note' => $event->note,
            'attachment_url' => $this->publicUrl($event->attachment),
            'done' => true,
        ])->values()->all();
    }

    /** @return list<string> */
    protected function progress(Order $order): array
    {
        return match (true) {
            $order->source !== 'pos' => ['requested', 'quoted', 'awaiting_payment', 'paid', 'processing', 'packed', 'shipped', 'completed'],
            $order->fulfillment_type === 'pickup' => ['processing', 'completed'],
            default => ['requested', 'processing', 'packed', 'shipped', 'completed'],
        };
    }

    /** @return array<string, mixed> */
    protected function message(Order $order, bool $showsCustomer): array
    {
        $payload = $this->messages->orderModalPayload($order);

        return [
            'has_store_channels' => $payload['has_workspace_channels'],
            'subject' => $payload['default_subject'],
            'channels' => array_map(fn (array $channel): array => [
                'id' => $channel['channel_account_id'],
                'provider' => $channel['provider_label'],
                'account' => $channel['account_name'],
                'recipient' => $showsCustomer ? $channel['recipient'] : null,
                'needs_subject' => (bool) $channel['requires_subject'],
            ], $payload['channels']),
        ];
    }

    protected function money(Order $order, string|int|float|null $amount): ?string
    {
        return $amount === null ? null : OrderMoney::decimal(OrderMoney::minor($amount, $order->moneyPrecision()), $order->moneyPrecision());
    }

    protected function publicUrl(?string $path): ?string
    {
        return $path ? Storage::disk('public')->url($path) : null;
    }
}
