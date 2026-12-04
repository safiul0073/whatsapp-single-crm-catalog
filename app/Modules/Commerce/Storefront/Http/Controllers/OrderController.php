<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Controllers\Api\StoreOrderController;
use App\Modules\Commerce\Http\Requests\PaymentEvidenceRequest;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Services\OrderInventoryService;
use App\Modules\Commerce\Services\OrderWorkflowService;
use App\Modules\Commerce\Services\UnifiedOrderService;
use App\Modules\Commerce\Storefront\Models\ProductReview;
use App\Modules\Commerce\Storefront\Services\InvoiceService;
use App\Modules\Commerce\Storefront\Services\OrderEditRequestService;
use App\Modules\Shipping\Models\Shipment;
use App\Modules\Shipping\Services\CustomerShipmentPresenter;
use App\Rules\InternationalPhone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    private function query(Request $r): Builder
    {
        $c = $r->attributes->get('store_customer');

        return Order::query()->where('workspace_id', $c->workspace_id)->where('contact_id', $c->contact_id);
    }

    private function find(Request $r, string $ref): Order
    {
        return $this->query($r)->where('submission_reference', $ref)->firstOrFail();
    }

    public function index(Request $r, UnifiedOrderService $s): JsonResponse
    {
        $p = $this->query($r)->latest()->paginate(20);
        $payloads = $p->getCollection()->map(fn (Order $o): array => $s->payload($o))->all();

        return response()->json(['data' => $this->withReviews($r, $payloads), 'meta' => ['last_page' => $p->lastPage(), 'current_page' => $p->currentPage()]]);
    }

    public function show(Request $r, string $ref, UnifiedOrderService $s, OrderEditRequestService $edits): JsonResponse
    {
        $order = $this->find($r, $ref);

        return response()->json(['data' => array_merge($this->withReviews($r, [$s->payload($order)])[0], $edits->customerPayload($order))]);
    }

    /**
     * Adds `can_review` and the customer's own `reviews` (product_slug => rating/status) to each order payload.
     *
     * @param  array<int, array<string, mixed>>  $payloads
     * @return array<int, array<string, mixed>>
     */
    private function withReviews(Request $r, array $payloads): array
    {
        $c = $r->attributes->get('store_customer');
        $slugs = collect($payloads)->flatMap(fn (array $o): array => array_column($o['items'] ?? [], 'product_slug'))->filter()->unique()->values();
        $reviews = $slugs->isEmpty() ? collect() : ProductReview::query()
            ->join('commerce_products', 'commerce_products.id', '=', 'commerce_product_reviews.product_id')
            ->where('commerce_product_reviews.workspace_id', $c->workspace_id)
            ->where('commerce_product_reviews.customer_id', $c->id)
            ->whereIn('commerce_products.slug', $slugs)
            ->get(['commerce_products.slug', 'commerce_product_reviews.rating', 'commerce_product_reviews.status'])
            ->keyBy('slug');

        return array_map(function (array $o) use ($reviews): array {
            $slugs = collect(array_column($o['items'] ?? [], 'product_slug'))->filter()->unique();
            $o['can_review'] = in_array($o['status'] ?? null, Order::REVIEWABLE_STATUSES, true);
            $o['reviews'] = (object) $slugs->filter(fn (string $slug): bool => $reviews->has($slug))
                ->mapWithKeys(fn (string $slug): array => [$slug => ['rating' => (int) $reviews[$slug]->rating, 'status' => (string) $reviews[$slug]->status]])
                ->all();

            return $o;
        }, $payloads);
    }

    public function cancel(Request $r, string $ref, OrderWorkflowService $workflow, UnifiedOrderService $s): JsonResponse
    {
        return DB::transaction(function () use ($r, $ref, $workflow, $s): JsonResponse {
            $order = $this->query($r)->where('submission_reference', $ref)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($order->status, ['requested', 'needs_details', 'quoted', 'awaiting_payment']) && $order->payment_state === 'unpaid', 422, 'Contact the store to cancel this order.');

            return response()->json(['data' => $s->payload($workflow->transition($order, 'cancelled'))]);
        });
    }

    public function evidence(PaymentEvidenceRequest $r, string $ref, StoreOrderController $legacy): JsonResponse
    {
        $this->find($r, $ref);

        return $legacy->evidence($r, $ref);
    }

    /**
     * Payment proof for a guest order, accepted only with the phone number the order was placed with.
     */
    public function guestEvidence(PaymentEvidenceRequest $r, string $ref, StoreOrderController $legacy): JsonResponse
    {
        $order = Order::query()->where('workspace_id', $r->attributes->get('store_workspace')->id)->where('submission_reference', $ref)->where('customer_reference', 'storefront:guest')->firstOrFail();
        $phone = InternationalPhone::normalize($r->input('phone'), $order->shipping_address['country'] ?? null);
        abort_unless($phone !== null && hash_equals((string) ($order->customer_snapshot['phone'] ?? ''), $phone), 404);

        return $legacy->evidence($r, $ref);
    }

    public function invoice(Request $r, string $ref, InvoiceService $invoice): Response
    {
        $order = $this->find($r, $ref);

        return response($invoice->pdf($order), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="invoice-'.$order->number.'.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    public function track(Request $r, OrderInventoryService $inventory): JsonResponse
    {
        $ref = trim((string) $r->query('ref'));
        abort_if($ref === '' || strlen($ref) > 100, 422, 'Tracking reference is required.');

        $order = Order::query()
            ->where('workspace_id', $r->attributes->get('store_workspace')->id)
            ->where(function ($q) use ($ref): void {
                $q->where('number', $ref)
                    ->orWhere('tracking_code', $ref)
                    ->orWhere('tracking_number', $ref)
                    ->orWhere('submission_reference', $ref)
                    ->orWhereIn('id', Shipment::query()->select('order_id')->where('tracking_number', $ref));
            })
            ->first();

        abort_unless($order, 404, 'No order or shipment found matching this tracking reference.');
        $awaitingGuestPayment = $order->customer_reference === 'storefront:guest' && $order->status === 'awaiting_payment' && $order->payment_state === 'unpaid' && ! $order->shipping_quote_required;

        return response()->json([
            'data' => [
                'awaiting_guest_payment' => $awaitingGuestPayment,
                'total' => $awaitingGuestPayment ? $order->total : null,
                'currency' => $awaitingGuestPayment ? $order->currency : null,
                'hold_expires_at' => $awaitingGuestPayment ? $inventory->holdExpiresAt($order)?->toIso8601String() : null,
                'number' => $order->number,
                'submission_reference' => $order->submission_reference,
                'status' => $order->status,
                'payment_state' => $order->payment_state,
                'tracking_code' => $order->tracking_code,
                'tracking_number' => $order->tracking_number,
                'tracking_url' => $order->tracking_url,
                'delivery_method' => $order->delivery_method,
                'timeline' => $order->trackingTimeline(),
                'shipments' => CustomerShipmentPresenter::forOrder($order),
            ],
        ]);
    }
}
