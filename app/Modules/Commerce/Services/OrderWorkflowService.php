<?php

namespace App\Modules\Commerce\Services;

use App\Modules\AuditLog\Services\AuditLogService;
use App\Modules\Commerce\Mail\OrderShippedMail;
use App\Modules\Commerce\Models\InventoryMovement;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderShipment;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Storefront\Jobs\RefreshCustomerBadges;
use App\Modules\Commerce\Storefront\Services\ReferralService;
use App\Modules\Commerce\Storefront\Services\RewardWalletService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class OrderWorkflowService
{
    private const TRANSITIONS = [
        'draft' => ['requested', 'awaiting_payment', 'cancelled'],
        'requested' => ['needs_details', 'quoted', 'cancelled'],
        'needs_details' => ['requested', 'quoted', 'cancelled'],
        'quoted' => ['awaiting_payment', 'cancelled'],
        'awaiting_payment' => ['paid', 'payment_declined', 'cancelled'],
        'paid' => ['processing', 'payment_declined', 'cancelled'],
        'processing' => ['packed', 'payment_declined', 'cancelled'],
        'packed' => ['shipped', 'payment_declined', 'cancelled'],
        'payment_declined' => ['awaiting_payment', 'paid', 'cancelled'],
        'shipped' => ['completed'],
        'completed' => [],
        'cancelled' => ['awaiting_payment', 'paid'],
    ];

    public function __construct(protected AuditLogService $audit) {}

    /**
     * The statuses an order can move to now, following the same rules as transition(). A step that
     * still needs something first carries the reason in "blocked".
     *
     * @return list<array{status: string, blocked: ?string}>
     */
    public function nextSteps(Order $order): array
    {
        $isPos = $order->source === 'pos';
        $unified = $order->source !== 'native_whatsapp' || $order->groups()->exists();
        $statuses = match (true) {
            $isPos => $this->nextPosStatuses($order),
            $order->status === 'cancelled' => $this->reopenStatuses($order),
            $order->status === 'draft' => [$order->shipping_quote_required ? 'requested' : 'awaiting_payment', 'cancelled'],
            ! $unified && $order->status === 'processing' => ['shipped', ...self::TRANSITIONS['processing']],
            default => self::TRANSITIONS[$order->status] ?? [],
        };
        $isPacked = array_intersect($statuses, ['packed', 'shipped']) !== [] && app(OrderPackingService::class)->complete($order);

        return array_map(fn (string $status): array => ['status' => $status, 'blocked' => match (true) {
            $status === 'paid' && ($order->shipping_quote_required || $order->total === null || ($order->issues ?? []) !== []) => __('Resolve order issues and prepare a total before confirming payment.'),
            $status === 'packed' && ! $isPacked => __('Pack every piece first.'),
            $status === 'shipped' && $unified && ! $isPacked => __('Pack every piece first.'),
            $status === 'shipped' && $unified && ! $isPos && $order->payment_state !== 'paid' => __('Confirm the payment first.'),
            default => null,
        }], array_values($statuses));
    }

    /** @return list<string> */
    private function nextPosStatuses(Order $order): array
    {
        $next = $order->fulfillment_type === 'delivery'
            ? match ($order->status) {
                'processing' => ['packed'], 'packed' => ['shipped'], 'shipped' => ['completed'], default => []
            }
        : [];
        $canCancel = ! $order->inventory_adjusted_at && $order->payments->isEmpty() && ! in_array($order->status, ['completed', 'cancelled'], true);

        return $canCancel ? [...$next, 'cancelled'] : $next;
    }

    /** @return list<string> */
    private function reopenStatuses(Order $order): array
    {
        if ($order->events->contains(fn ($event): bool => $event->key === 'cancelled' && $event->note !== null)) {
            return ['paid', 'awaiting_payment'];
        }

        return $order->events->contains('key', 'hold_expired') && ! $order->paid_at ? ['awaiting_payment'] : [];
    }

    /**
     * Update carrier, tracking details and the courier image after dispatch.
     *
     * @param  array{carrier?: ?string, tracking_number: string, tracking_url?: ?string, proof_image?: ?UploadedFile, remove_proof_image?: bool}  $data
     */
    public function updateShipment(Order $order, array $data): Order
    {
        return DB::transaction(function () use ($order, $data): Order {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['shipped', 'completed'], true)) {
                throw ValidationException::withMessages(['shipment' => 'Shipment details can be edited after the order is shipped.']);
            }
            $locked->forceFill([
                'tracking_number' => $data['tracking_number'],
                'tracking_url' => $data['tracking_url'] ?? null,
            ])->save();
            $shipment = $locked->shipment()->firstOrCreate([], ['carrier' => 'Carrier', 'tracking_number' => $locked->tracking_number, 'tracking_url' => $locked->tracking_url, 'shipped_at' => $locked->shipped_at ?? now()]);
            $this->fillShipment($shipment, $locked, $data);
            $this->audit->logCustom('commerce.order.shipment_updated', ['order_id' => $locked->id, 'number' => $locked->number]);

            return $locked->fresh(['items', 'shipment']);
        });
    }

    /**
     * Sync tracking fields onto the shipment and store, replace or remove its courier image.
     *
     * @param  array<string, mixed>  $data
     */
    private function fillShipment(OrderShipment $shipment, Order $order, array $data): void
    {
        $previousImage = $shipment->proof_image;
        $shipment->fill([
            'carrier' => filled($data['carrier'] ?? null) ? $data['carrier'] : $shipment->carrier,
            'tracking_number' => $order->tracking_number,
            'tracking_url' => $order->tracking_url,
        ]);
        if (($data['proof_image'] ?? null) instanceof UploadedFile) {
            $shipment->proof_image = $data['proof_image']->store("commerce/shipments/{$order->id}", 'public');
        } elseif (! empty($data['remove_proof_image'])) {
            $shipment->proof_image = null;
        }
        $shipment->save();
        if ($previousImage && $previousImage !== $shipment->proof_image) {
            Storage::disk('public')->delete($previousImage);
        }
    }

    public function quote(Order $order, array $data): Order
    {
        return DB::transaction(function () use ($order, $data): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->source === 'pos' && ($order->fulfillment_type === 'pickup' || $order->payments()->lockForUpdate()->get()->isNotEmpty())) {
                throw ValidationException::withMessages(['order' => 'Pickup totals and orders with confirmed payments cannot be requoted.']);
            }
            if (! in_array($order->status, ['requested', 'needs_details', 'quoted', 'awaiting_payment'], true)) {
                throw ValidationException::withMessages(['order' => "Order cannot be quoted while {$order->status}."]);
            }
            if ($order->issues === ['Delivery address required.']) {
                $order->issues = [];
            }
            if (($order->issues ?? []) !== []) {
                throw ValidationException::withMessages(['order' => 'Resolve catalog issues before quoting this order.']);
            }
            if ($order->hasFreeShipping()) {
                $data['shipping_amount'] = OrderMoney::decimal(0, $order->moneyPrecision());
            }
            $order->forceFill([
                'shipping_address' => $data['shipping_address'],
                'shipping_amount' => $data['shipping_amount'],
                'total' => OrderMoney::decimal(OrderMoney::minor($order->subtotal, (in_array($order->currency, ['JPY']) ? 0 : (in_array($order->currency, ['KWD', 'BHD', 'OMR']) ? 3 : 2))) + OrderMoney::minor($data['shipping_amount'], (in_array($order->currency, ['JPY']) ? 0 : (in_array($order->currency, ['KWD', 'BHD', 'OMR']) ? 3 : 2))) - OrderMoney::minor($order->discount_amount, (in_array($order->currency, ['JPY']) ? 0 : (in_array($order->currency, ['KWD', 'BHD', 'OMR']) ? 3 : 2))), (in_array($order->currency, ['JPY']) ? 0 : (in_array($order->currency, ['KWD', 'BHD', 'OMR']) ? 3 : 2))),
                'shipping_quote_required' => false,
                'delivery_method' => $data['delivery_method'] ?? null,
                'delivery_notes' => $data['delivery_notes'] ?? null,
                'duties_disclosure' => $data['duties_disclosure'] ?? 'Import duties and taxes, if any, are the buyer’s responsibility unless stated otherwise.',
                'payment_url' => $data['payment_url'] ?? null,
                'status' => ($order->source !== 'native_whatsapp' || $order->groups()->exists() || filled($data['payment_url'] ?? null)) ? 'awaiting_payment' : 'quoted',
            ])->save();
            if ($order->source === 'pos') {
                $order->update(['status' => 'processing']);
            }
            app(UnifiedOrderService::class)->event($order, 'quoted', 'Shipping quote prepared');
            $this->audit->logCustom('commerce.order.quoted', ['order_id' => $order->id, 'number' => $order->number]);

            return $order->fresh('items');
        });
    }

    public function transition(Order $order, string $to, array $data = []): Order
    {
        if ($order->source === 'pos') {
            return app(PosService::class)->transition($order, $to, $data);
        }

        return DB::transaction(function () use ($order, $to, $data): Order {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === $to) {
                return $locked->fresh('items');
            }
            $legacyDispatch = $locked->source === 'native_whatsapp' && ! $locked->groups()->exists() && $locked->status === 'processing' && $to === 'shipped';
            if (! $legacyDispatch && ! in_array($to, self::TRANSITIONS[$locked->status] ?? [], true)) {
                throw ValidationException::withMessages(['status' => "Order cannot move from {$locked->status} to {$to}."]);
            }
            $unified = $locked->source !== 'native_whatsapp' || $locked->groups()->exists();
            if ($locked->status === 'cancelled') {
                $paymentNotReceived = $locked->events()->where('key', 'cancelled')->whereNotNull('note')->exists();
                $holdExpired = $locked->events()->where('key', 'hold_expired')->exists() && ! $locked->paid_at;
                if (! $paymentNotReceived && ! $holdExpired) {
                    throw ValidationException::withMessages(['status' => 'Only orders cancelled because their payment window expired or the payment was not received can be reopened.']);
                }
                if ($to === 'paid' && ! $paymentNotReceived) {
                    throw ValidationException::withMessages(['status' => 'Only orders cancelled because the payment was not received can be marked paid again.']);
                }
                $locked->reservations()->where('state', 'released')->update(['state' => 'expired', 'expires_at' => now()]);
                app(OrderInventoryService::class)->reserve($locked->load('items'));
                app(RewardWalletService::class)->redeemOrderAgain($locked->workspace_id, $locked);
                app(ReferralService::class)->orderReopened($locked);
                $locked->inventory_restored_at = null;
                $locked->inventory_adjusted_at = null;
                $locked->events()->whereIn('key', ['hold_expired', 'reservation_expired', 'cancelled', 'paid'])->delete();
            }
            if ($locked->status === 'draft' && $to !== 'cancelled') {
                app(OrderInventoryService::class)->reserve($locked->load('items'));
                $to = $locked->shipping_quote_required ? 'requested' : 'awaiting_payment';
                app(UnifiedOrderService::class)->event($locked, 'placed', 'Order placed');
            }
            if ($to === 'paid') {
                if ($locked->shipping_quote_required || $locked->total === null || ($locked->issues ?? []) !== []) {
                    throw ValidationException::withMessages(['payment' => 'Resolve order issues and prepare a total before confirming payment.']);
                }
                $locked->payment_state = 'paid';
                if ($unified) {
                    app(OrderInventoryService::class)->pay($locked->load('items'));
                } else {
                    $this->deductInventory($locked);
                }
                $locked->paid_at = now();
            }
            if ($to === 'payment_declined') {
                // The bank rejected a manual payment: stock stays with the order until the owner cancels it or the customer pays again.
                $locked->payment_state = 'declined';
                $locked->paid_at = null;
            }
            if ($to === 'awaiting_payment' && $locked->status === 'payment_declined') {
                $locked->payment_state = 'unpaid';
            }
            $paymentNotReceived = $to === 'cancelled' && ($data['cancel_kind'] ?? null) === 'payment_not_received';
            $cancelProof = null;
            if ($paymentNotReceived) {
                if ($locked->payment_state !== 'paid') {
                    throw ValidationException::withMessages(['cancel_kind' => 'Only paid orders can be cancelled for a missing payment.']);
                }
                $locked->payment_state = 'unpaid';
                $locked->paid_at = null;
                if (($data['cancel_proof'] ?? null) instanceof UploadedFile) {
                    $cancelProof = $data['cancel_proof']->store("commerce/orders/{$locked->id}/cancellations", 'public');
                }
            }
            if ($to === 'cancelled' && $unified) {
                app(OrderInventoryService::class)->release($locked);
            }
            if ($to === 'cancelled' && ! $unified && $locked->inventory_adjusted_at && ! $locked->shipped_at) {
                $this->restoreInventory($locked);
            }
            if ($to === 'packed' && ! app(OrderPackingService::class)->complete($locked)) {
                throw ValidationException::withMessages(['packing' => 'Pack all ordered pieces before completing packing.']);
            }
            if ($to === 'shipped') {
                if ($unified && ($locked->payment_state !== 'paid' || ! app(OrderPackingService::class)->complete($locked))) {
                    throw ValidationException::withMessages(['shipping' => 'Confirm payment and pack every piece before shipping.']);
                }
                if ($unified && blank($data['tracking_number'] ?? null)) {
                    throw ValidationException::withMessages(['tracking_number' => 'A tracking number is required for dispatch.']);
                }
                $locked->tracking_number = $data['tracking_number'] ?? null;
                $locked->tracking_url = $data['tracking_url'] ?? null;
                $locked->shipped_at = now();
            }
            if ($to === 'completed') {
                $locked->delivered_at = now();
            }
            $locked->status = $to;
            $locked->save();
            if ($unified && $to === 'shipped') {
                $shipment = $locked->shipment()->firstOrCreate([], ['carrier' => $data['carrier'] ?? 'Carrier', 'tracking_number' => $locked->tracking_number, 'tracking_url' => $locked->tracking_url, 'shipped_at' => $locked->shipped_at]);
                $this->fillShipment($shipment, $locked, $data);
            }
            if ($to === 'completed') {
                $locked->shipment()->update(['delivered_at' => $locked->delivered_at]);
            }
            app(UnifiedOrderService::class)->event($locked, $to, match (true) {
                $paymentNotReceived => 'Order cancelled – payment not received',
                default => match ($to) {
                    'paid' => 'Payment confirmed', 'processing' => 'Preparing your order', 'packed' => 'Great news! Your order is packed and leaving our warehouse 📦', 'shipped' => 'Shipped / in transit', 'completed' => 'Delivered', 'cancelled' => 'Order cancelled', 'payment_declined' => 'Payment declined by the bank', default => ucfirst(str_replace('_', ' ', $to))
                },
            }, $paymentNotReceived ? $data['cancel_reason'] : null, $cancelProof);
            $this->audit->logCustom('commerce.order.status_changed', ['order_id' => $locked->id, 'status' => $to]);
            if (in_array($to, ['shipped', 'completed', 'cancelled'], true)) {
                app(ReferralService::class)->orderStatusChanged($locked);
            }
            if ($to === 'completed') {
                RefreshCustomerBadges::forOrder($locked);
            }

            if (! $unified && $to === 'shipped' && $locked->contact && $locked->contact->email) {
                Mail::to($locked->contact->email)
                    ->send(new OrderShippedMail($locked->fresh('items', 'contact')));
            }

            return $locked->fresh('items');
        });
    }

    protected function deductInventory(Order $order): void
    {
        if ($order->inventory_adjusted_at) {
            return;
        }
        $variants = [];
        $shortages = [];
        foreach ($order->items as $item) {
            if (! $item->variant_id) {
                throw ValidationException::withMessages(['inventory' => "Order item {$item->retailer_id} is not linked to inventory."]);
            }
            $variant = ProductVariant::query()->with('color')->whereKey($item->variant_id)->lockForUpdate()->firstOrFail();
            if ($variant->stock_quantity < $item->quantity) {
                $shortages[] = OrderInventoryService::shortageMessage($item, $variant, (int) $item->quantity, max(0, (int) $variant->stock_quantity));
            }
            $variants[$item->id] = $variant;
        }
        if ($shortages !== []) {
            throw ValidationException::withMessages(['inventory' => $shortages]);
        }
        foreach ($order->items as $item) {
            $variant = $variants[$item->id];
            $variant->decrement('stock_quantity', $item->quantity);
            InventoryMovement::query()->firstOrCreate(
                ['idempotency_key' => "order:{$order->id}:paid:{$variant->id}"],
                ['workspace_id' => $order->workspace_id, 'variant_id' => $variant->id, 'order_id' => $order->id, 'quantity_delta' => -$item->quantity, 'reason' => 'order_paid']
            );
        }
        $order->inventory_adjusted_at = now();
    }

    protected function restoreInventory(Order $order): void
    {
        if ($order->inventory_restored_at) {
            return;
        }
        foreach ($order->items as $item) {
            if (! $item->variant_id) {
                continue;
            }
            $variant = ProductVariant::query()->whereKey($item->variant_id)->lockForUpdate()->firstOrFail();
            $movement = InventoryMovement::query()->firstOrCreate(
                ['idempotency_key' => "order:{$order->id}:cancelled:{$variant->id}"],
                ['workspace_id' => $order->workspace_id, 'variant_id' => $variant->id, 'order_id' => $order->id, 'quantity_delta' => $item->quantity, 'reason' => 'order_cancelled']
            );
            if ($movement->wasRecentlyCreated) {
                $variant->increment('stock_quantity', $item->quantity);
            }
        }
        $order->inventory_restored_at = now();
    }

    /**
     * Soft-deletes an order after releasing any stock it still holds.
     */
    public function delete(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $order = Order::query()->with('items')->lockForUpdate()->findOrFail($order->id);
            if ($order->inventory_adjusted_at && ! $order->inventory_restored_at) {
                $this->restoreInventory($order);
                $order->save();
            }
            if (! $order->inventory_adjusted_at && $order->reservations()->where('state', 'reserved')->exists()) {
                app(OrderInventoryService::class)->release($order);
                $order->save();
            }
            app(ReferralService::class)->orderVoided($order, 'Order deleted');
            $order->events()->create(['key' => 'deleted', 'label' => 'Order deleted by owner', 'occurred_at' => now()]);
            $order->delete();
        });
    }
}
