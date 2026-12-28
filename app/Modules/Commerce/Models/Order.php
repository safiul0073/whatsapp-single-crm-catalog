<?php

namespace App\Modules\Commerce\Models;

use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Storefront\Models\OrderEditRequest;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class Order extends Model
{
    use SoftDeletes;

    protected $table = 'commerce_orders';

    /** Confirmed or delivered orders whose buyers may rate the products. */
    public const REVIEWABLE_STATUSES = ['paid', 'processing', 'packed', 'shipped', 'completed'];

    public const DELIVERY_CONFIRMED_EVENT = 'delivery_confirmed';

    public const EDITABLE_STATUSES = ['draft', 'needs_details', 'requested', 'quoted', 'awaiting_payment', 'paid', 'processing', 'packed'];

    protected $fillable = ['fulfillment_type', 'shipping_method_id', 'customer_snapshot', 'source', 'submission_reference', 'payload_hash', 'customer_reference', 'tracking_code', 'payment_state', 'payment_instructions', 'payment_evidence', 'discount_amount', 'adjustments', 'shipping_quote_required', 'packed_at', 'delivered_at', 'workspace_id', 'contact_id', 'conversation_id', 'channel_account_id', 'catalog_id', 'number', 'provider_message_id', 'provider_catalog_id', 'status', 'currency', 'subtotal', 'shipping_amount', 'total', 'shipping_address', 'delivery_method', 'delivery_notes', 'duties_disclosure', 'payment_url', 'tracking_number', 'tracking_url', 'inventory_adjusted_at', 'inventory_restored_at', 'paid_at', 'shipped_at', 'issues', 'provider_payload', 'invoice_number', 'invoice_token', 'invoice_sent_at', 'review_request_sent_at', 'refunded_amount', 'refunded_at'];

    protected function casts(): array
    {
        return ['customer_snapshot' => 'array', 'packed_at' => 'datetime', 'delivered_at' => 'datetime', 'payment_evidence' => 'array', 'adjustments' => 'array', 'shipping_quote_required' => 'boolean', 'discount_amount' => 'decimal:4', 'shipping_address' => 'array', 'issues' => 'array', 'provider_payload' => 'array', 'subtotal' => 'decimal:4', 'shipping_amount' => 'decimal:4', 'total' => 'decimal:4', 'inventory_adjusted_at' => 'datetime', 'inventory_restored_at' => 'datetime', 'paid_at' => 'datetime', 'shipped_at' => 'datetime', 'invoice_sent_at' => 'datetime', 'review_request_sent_at' => 'datetime', 'refunded_amount' => 'decimal:4', 'refunded_at' => 'datetime'];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class)->orderBy('recorded_at')->orderBy('id');
    }

    /**
     * Gives the order a customer-facing invoice number and a private link token
     * the first time an invoice is needed.
     */
    public function ensureInvoice(): static
    {
        if ($this->invoice_number && $this->invoice_token) {
            return $this;
        }

        $this->forceFill([
            'invoice_number' => $this->invoice_number ?: 'INV-'.$this->number,
            'invoice_token' => $this->invoice_token ?: Str::random(40),
        ])->save();

        return $this;
    }

    public function regenerateInvoiceToken(): static
    {
        $this->forceFill(['invoice_token' => Str::random(40)])->save();

        return $this;
    }

    public function invoiceUrl(bool $download = false): string
    {
        $this->ensureInvoice();
        $url = rtrim((string) config('app.url'), '/').'/invoices/'.$this->invoice_token;

        return $download ? $url.'?download=1' : $url;
    }

    /**
     * Private link to the packing slip PDF, valid for 30 days, for sharing on WhatsApp.
     */
    public function packingSlipUrl(bool $download = false): string
    {
        return URL::temporarySignedRoute('commerce.packing-slips.show', now()->addDays(30), ['order' => $this->id] + ($download ? ['download' => 1] : []));
    }

    /**
     * Whether the customer or the courier confirmed the parcel arrived. Staff marking the order
     * completed is not enough; pickup orders were handed over at the counter.
     */
    public function deliveryConfirmed(): bool
    {
        return $this->fulfillment_type === 'pickup' || $this->events()->where('key', self::DELIVERY_CONFIRMED_EVENT)->exists();
    }

    /**
     * Records who confirmed the delivery (customer or courier) without sending another notification.
     */
    public function confirmDelivery(string $source): void
    {
        $this->events()->firstOrCreate(['key' => self::DELIVERY_CONFIRMED_EVENT], [
            'label' => 'Delivery confirmed', 'note' => $source, 'occurred_at' => now(),
            'staff_notified_at' => now(), 'customer_notified_at' => now(), 'whatsapp_notified_at' => now(), 'owner_whatsapp_notified_at' => now(),
        ]);
    }

    public function moneyPrecision(): int
    {
        return (new StoreOrderSetting(['currency' => $this->currency]))->precision();
    }

    /**
     * The part of the discount the customer paid from their reward balance.
     */
    public function rewardWalletAmount(): string
    {
        $precision = $this->moneyPrecision();
        $minor = (int) collect($this->adjustments ?? [])
            ->filter(fn (mixed $a): bool => is_array($a) && ($a['type'] ?? null) === 'reward_wallet')
            ->sum(fn (array $a): int => OrderMoney::minor((string) ($a['amount'] ?? '0'), $precision));

        return OrderMoney::decimal($minor, $precision);
    }

    /**
     * The customer badge discount on this order, if any.
     *
     * @return array{name: string, amount: string}|null
     */
    public function badgeDiscount(): ?array
    {
        $badge = collect($this->adjustments ?? [])->first(fn (mixed $a): bool => is_array($a) && ($a['type'] ?? null) === 'customer_badge');

        return $badge ? ['name' => (string) ($badge['reference'] ?? ''), 'amount' => (string) ($badge['amount'] ?? '0')] : null;
    }

    /**
     * Whether a customer badge waived shipping on this order (a zero-amount `free_shipping` adjustment).
     */
    public function hasFreeShipping(): bool
    {
        return self::adjustmentsWaiveShipping($this->adjustments ?? []);
    }

    /**
     * @param  array<int, mixed>  $adjustments
     */
    public static function adjustmentsWaiveShipping(array $adjustments): bool
    {
        return collect($adjustments)->contains(fn (mixed $a): bool => is_array($a) && ($a['type'] ?? null) === 'free_shipping');
    }

    public function priceDiscountAmount(): string
    {
        $precision = $this->moneyPrecision();

        return OrderMoney::decimal(max(0, OrderMoney::minor((string) $this->discount_amount, $precision) - OrderMoney::minor($this->rewardWalletAmount(), $precision)), $precision);
    }

    public function paidAmount(): string
    {
        $minor = $this->payments->sum(fn (OrderPayment $payment): int => OrderMoney::minor($payment->amount, $this->moneyPrecision()));

        return OrderMoney::decimal($minor, $this->moneyPrecision());
    }

    public function balanceDue(): ?string
    {
        if ($this->total === null) {
            return null;
        }

        if ($this->payment_state === 'paid') {
            return OrderMoney::decimal(0, $this->moneyPrecision());
        }

        return OrderMoney::decimal(max(0, OrderMoney::minor($this->total, $this->moneyPrecision()) - OrderMoney::minor($this->paidAmount(), $this->moneyPrecision())), $this->moneyPrecision());
    }

    /**
     * Customer-facing progress steps. The shipped step carries courier details when available.
     *
     * @return list<array{key: string, label: string, date: ?string, state: string, shipment?: array{carrier: ?string, tracking_number: ?string, tracking_url: ?string, proof_image_url: ?string, proof_is_pdf?: bool}}>
     */
    public function trackingTimeline(): array
    {
        if ($this->events()->exists()) {
            $steps = $this->events->map(fn ($event): array => ['key' => (string) $event->key, 'label' => $event->label, 'date' => $event->occurred_at->toIso8601String(), 'state' => 'complete'])->all();
        } else {
            $current = match ($this->status) {
                'paid' => 1,
                'processing' => 2,
                'shipped' => 3,
                'completed' => 4,
                default => 0,
            };

            $steps = [
                ['key' => 'placed', 'label' => 'Order placed', 'date' => $this->created_at?->toIso8601String()],
                ['key' => 'paid', 'label' => 'Payment confirmed', 'date' => $this->paid_at?->toIso8601String()],
                ['key' => 'processing', 'label' => 'Preparing your order', 'date' => null],
                ['key' => 'shipped', 'label' => 'Shipped / in transit', 'date' => $this->shipped_at?->toIso8601String()],
                ['key' => 'completed', 'label' => 'Delivered', 'date' => null],
            ];

            foreach ($steps as $index => &$step) {
                if ($this->status === 'cancelled') {
                    $step['state'] = $index === 0 || filled($step['date']) ? 'complete' : 'stopped';
                } else {
                    $step['state'] = $index < $current || $this->status === 'completed'
                        ? 'complete' : ($index === $current ? 'current' : 'upcoming');
                }
            }
            unset($step);
        }

        $shipment = $this->courierDetails();
        if ($shipment !== null) {
            $shippedIndex = null;
            foreach ($steps as $index => $step) {
                if ($step['key'] === 'shipped' && $step['state'] !== 'upcoming' && $step['state'] !== 'stopped') {
                    $shippedIndex = $index;
                }
            }
            if ($shippedIndex !== null) {
                $steps[$shippedIndex]['shipment'] = $shipment;
            }
        }

        return $steps;
    }

    /**
     * @return array{carrier: ?string, tracking_number: ?string, tracking_url: ?string, proof_image_url: ?string, proof_is_pdf?: bool}|null
     */
    public function courierDetails(): ?array
    {
        $shipment = $this->shipment;
        $details = [
            'carrier' => $shipment?->carrier && $shipment->carrier !== 'Carrier' ? $shipment->carrier : null,
            'tracking_number' => $shipment?->tracking_number ?: $this->tracking_number,
            'tracking_url' => $shipment?->tracking_url ?: $this->tracking_url,
            'proof_image_url' => $shipment?->proofImageUrl(),
        ];

        if (array_filter($details) === []) {
            return null;
        }

        if ($details['proof_image_url'] !== null) {
            $details['proof_is_pdf'] = $shipment->proofIsPdf();
        }

        return $details;
    }

    public function groups(): HasMany
    {
        return $this->hasMany(OrderGroup::class);
    }

    public function boxes(): HasMany
    {
        return $this->hasMany(OrderBox::class)->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class)->orderBy('occurred_at')->orderBy('id');
    }

    public function editRequests(): HasMany
    {
        return $this->hasMany(OrderEditRequest::class)->orderByDesc('id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(OrderReservation::class);
    }

    public function receiverEntry(): HasOne
    {
        return $this->hasOne(ReceiverEntry::class);
    }

    public function shipment(): HasOne
    {
        return $this->hasOne(OrderShipment::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function channelAccount(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class);
    }

    /**
     * Owners may change an order's lines, customer and address until it ships.
     * POS sales and legacy WhatsApp requests without groups are excluded.
     */
    public function isEditable(): bool
    {
        return in_array($this->status, self::EDITABLE_STATUSES, true)
            && $this->shipped_at === null
            && $this->source !== 'pos'
            && $this->groups()->exists();
    }

    public function hasCompleteShippingAddress(): bool
    {
        return collect(['name', 'phone', 'line1', 'city', 'country'])
            ->every(fn (string $field): bool => filled($this->shipping_address[$field] ?? null));
    }
}
