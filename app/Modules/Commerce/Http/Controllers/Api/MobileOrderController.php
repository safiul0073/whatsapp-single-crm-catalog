<?php

namespace App\Modules\Commerce\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\ExtendOrderHoldRequest;
use App\Modules\Commerce\Http\Requests\MobilePackingPhotoRequest;
use App\Modules\Commerce\Http\Requests\TransitionOrderRequest;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderBoxItem;
use App\Modules\Commerce\Models\OrderEvent;
use App\Modules\Commerce\Services\OrderInventoryService;
use App\Modules\Commerce\Services\OrderInvoiceWhatsAppService;
use App\Modules\Commerce\Services\OrderPackingService;
use App\Modules\Commerce\Services\OrderWorkflowService;
use App\Modules\Commerce\Services\UnifiedOrderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;

class MobileOrderController extends Controller
{
    private const PACKING_PHOTO = 'packing_photo';

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('commerce.orders.view'), 403);
        $workspaceId = (int) $request->attributes->get('mobile_workspace_id');
        $status = trim((string) $request->query('status', ''));
        $search = trim((string) $request->query('q', ''));

        $orders = Order::query()
            ->where('workspace_id', $workspaceId)
            ->with([
                'contact:id,name,phone,email',
                'items:id,order_id,variant_id,product_name,attributes,quantity',
                'items.variant:id,product_id,color_id',
                'items.variant.color.swatchMedia',
                'items.variant.product:id,primary_media_id',
                'items.variant.product.primaryMedia',
                'items.variant.product.gallery.media',
            ])
            ->when($status !== '' && $status !== 'all', function (Builder $query) use ($status): void {
                if ($status === 'new') {
                    $query->whereIn('status', ['requested', 'needs_details', 'quoted', 'awaiting_payment']);

                    return;
                }

                if ($status === 'active_fulfillment') {
                    $query->whereIn('status', ['paid', 'processing', 'packed']);

                    return;
                }

                $query->where('status', $status);
            })
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $nested) use ($search): void {
                    $nested->where('number', 'like', "%{$search}%")
                        ->orWhere('tracking_code', 'like', "%{$search}%")
                        ->orWhere('tracking_number', 'like', "%{$search}%")
                        ->orWhere('submission_reference', 'like', "%{$search}%")
                        ->orWhereHas('contact', function (Builder $contactQuery) use ($search): void {
                            $contactQuery->where('name', 'like', "%{$search}%")
                                ->orWhere('phone', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%");
                        });
                });
            })
            ->latest()
            ->paginate(25);

        $rawCounts = Order::query()
            ->where('workspace_id', $workspaceId)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $countFor = static fn (array $statuses): int => collect($statuses)
            ->sum(static fn (string $key): int => (int) ($rawCounts[$key] ?? 0));

        $summaries = $orders->getCollection()->mapWithKeys(fn (Order $order): array => [$order->id => $this->listSummary($order)]);
        $orders->getCollection()->each(fn (Order $order) => $order->unsetRelation('items'));
        $payload = $orders->toArray();
        $payload['data'] = array_map(fn (array $row): array => $this->redact($request, $row + $summaries[$row['id']]), $payload['data']);
        $payload['counts'] = [
            'all' => (int) $rawCounts->sum(),
            'new' => $countFor(['requested', 'needs_details', 'quoted', 'awaiting_payment']),
            'awaiting_payment' => (int) ($rawCounts['awaiting_payment'] ?? 0),
            'paid' => (int) ($rawCounts['paid'] ?? 0),
            'processing' => (int) ($rawCounts['processing'] ?? 0),
            'packed' => (int) ($rawCounts['packed'] ?? 0),
            'active_fulfillment' => $countFor(['paid', 'processing', 'packed']),
            'shipped' => (int) ($rawCounts['shipped'] ?? 0),
            'completed' => (int) ($rawCounts['completed'] ?? 0),
            'cancelled' => (int) ($rawCounts['cancelled'] ?? 0),
        ];

        return response()->json($payload);
    }

    public function show(Request $request, string $workspace, string $order, UnifiedOrderService $orders): JsonResponse
    {
        abort_unless($request->user()->can('commerce.orders.view'), 403);
        $orderId = (string) ($request->route('order') ?? $order);
        $model = Order::query()->where('workspace_id', $request->attributes->get('mobile_workspace_id'))->findOrFail($orderId);

        return response()->json(['data' => $this->redact($request, $this->detail($orders->payload($model), $model))]);
    }

    /** Keeps a photo of the packed parcel on the order, for the team and as proof for the customer. */
    public function packingPhoto(MobilePackingPhotoRequest $request, string $workspace, string $order, UnifiedOrderService $orders): JsonResponse
    {
        $model = $this->ownedOrder($request, $order);
        $model->events()->create([
            'key' => self::PACKING_PHOTO,
            'label' => 'Packing photo added',
            'note' => $request->validated('note'),
            'attachment' => $request->file('photo')->store("commerce/orders/{$model->id}/packing", 'public'),
            'occurred_at' => now(),
        ]);
        $model->unsetRelation('events');

        return response()->json(['data' => $this->redact($request, $this->detail($orders->payload($model), $model))], 201);
    }

    /**
     * Adds what the order screen needs on top of the shared payload: the status history for the
     * timeline, packing photos and the first item's picture.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function detail(array $payload, Order $order): array
    {
        $order->loadMissing('events');
        $firstItem = $payload['items'][0] ?? null;

        return $payload + [
            'status_history' => $order->events->map(fn (OrderEvent $event): array => [
                'key' => (string) $event->key,
                'label' => $event->label,
                'note' => $event->note,
                'at' => $event->occurred_at?->toIso8601String(),
                'attachment_url' => $event->attachment ? Storage::disk('public')->url($event->attachment) : null,
            ])->values()->all(),
            'packing_photos' => $order->events->where('key', self::PACKING_PHOTO)->filter(fn (OrderEvent $event): bool => filled($event->attachment))
                ->map(fn (OrderEvent $event): array => ['url' => Storage::disk('public')->url($event->attachment), 'note' => $event->note, 'at' => $event->occurred_at?->toIso8601String()])
                ->values()->all(),
            'first_item_image' => $firstItem ? ($firstItem['image_url'] ?? $firstItem['product_image_url'] ?? null) : null,
        ];
    }

    public function invoice(Request $request, string $workspace, string $order): JsonResponse
    {
        abort_unless($request->user()->can('commerce.orders.view'), 403);
        $model = $this->ownedOrder($request, $order)->ensureInvoice();

        return response()->json(['data' => $this->invoicePayload($model)]);
    }

    public function sendInvoice(Request $request, string $workspace, string $order, OrderInvoiceWhatsAppService $invoices): JsonResponse
    {
        abort_unless($request->user()->can('commerce.orders.update'), 403);
        $model = $this->ownedOrder($request, $order)->loadMissing('contact');
        $result = $invoices->send($model, manual: true);

        return response()->json([
            'sent' => $result['status'] === OrderInvoiceWhatsAppService::SENT,
            'message' => $result['message'],
            'data' => $this->invoicePayload($model->refresh()),
        ]);
    }

    private function ownedOrder(Request $request, string $order): Order
    {
        $orderId = (string) ($request->route('order') ?? $order);

        return Order::query()->where('workspace_id', $request->attributes->get('mobile_workspace_id'))->findOrFail($orderId);
    }

    /**
     * @return array{number: ?string, url: string, download_url: string, sent_at: ?string}
     */
    private function invoicePayload(Order $order): array
    {
        return [
            'number' => $order->invoice_number,
            'url' => $order->invoiceUrl(),
            'download_url' => $order->invoiceUrl(download: true),
            'sent_at' => $order->invoice_sent_at?->toIso8601String(),
        ];
    }

    public function transition(
        TransitionOrderRequest $request,
        string $workspace,
        string $order,
        OrderWorkflowService $workflow,
        UnifiedOrderService $orders,
        OrderPackingService $packing
    ): JsonResponse {
        $orderId = (string) ($request->route('order') ?? $order);
        $model = Order::query()->where('workspace_id', $request->attributes->get('mobile_workspace_id'))->findOrFail($orderId);
        $targetStatus = (string) $request->validated('status');

        if ($targetStatus === 'packed' && in_array($model->status, ['paid', 'processing'], true)) {
            $this->autoPackOrderForMobile($model, $packing);
            $model = $model->fresh();
        }

        $updated = $workflow->transition($model, $targetStatus, $request->safe()->except('status'));

        return response()->json(['data' => $orders->payload($updated)]);
    }

    public function extendHold(ExtendOrderHoldRequest $request, string $workspace, string $order, OrderInventoryService $inventory, UnifiedOrderService $orders): JsonResponse
    {
        $model = Order::query()->where('workspace_id', $request->attributes->get('mobile_workspace_id'))->findOrFail((string) ($request->route('order') ?? $order));
        $inventory->holdUntil($model, $request->filled('until') ? $request->date('until') : null, $request->integer('hours'));

        return response()->json(['data' => $orders->payload($model->fresh())]);
    }

    /**
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    /**
     * What an order card shows besides the order itself: the first item's picture and name,
     * how many pieces and lines it holds, and the delivery city.
     *
     * @return array{first_item_image: ?string, first_item_name: ?string, item_count: int, pieces: int, city: ?string}
     */
    private function listSummary(Order $order): array
    {
        $first = $order->items->first();

        return [
            'first_item_image' => $first ? ($first->productImages()[0]['url'] ?? null) : null,
            'first_item_name' => $first?->product_name,
            'item_count' => $order->items->count(),
            'pieces' => (int) $order->items->sum('quantity'),
            'city' => filled($order->shipping_address['city'] ?? null) ? (string) $order->shipping_address['city'] : null,
        ];
    }

    private function redact(Request $request, array $order): array
    {
        $user = $request->user();
        $hidden = [];

        if (! $user->can('commerce.orders.customer.view')) {
            $hidden = [...$hidden, 'contact', 'customer_snapshot', 'shipping_address', 'customer', 'city'];
        }

        if (! $user->can('commerce.orders.summary.view')) {
            $hidden = [...$hidden, 'subtotal', 'shipping_amount', 'discount_amount', 'total'];
        }

        if (! $user->can('commerce.orders.payments.view')) {
            $hidden = [...$hidden, 'payment_evidence', 'payment_url', 'payment_instructions', 'payment_state'];
        }

        return Arr::except($order, $hidden);
    }

    private function autoPackOrderForMobile(Order $order, OrderPackingService $packing): void
    {
        $order->loadMissing(['items', 'groups', 'boxes']);
        $unallocatedRetail = [];

        foreach ($order->items as $item) {
            $group = $order->groups->firstWhere('id', $item->group_id);
            if ($group && $group->mode === 'wholesale') {
                continue;
            }

            $allocated = (int) OrderBoxItem::query()->where('order_item_id', $item->id)->sum('quantity');
            $remaining = $item->quantity - $allocated;
            if ($remaining > 0) {
                $unallocatedRetail[$item->id] = $remaining;
            }
        }

        if ($unallocatedRetail !== []) {
            $packing->addRetailBox($order, $unallocatedRetail);
        }

        foreach ($order->boxes()->whereNull('packed_at')->pluck('id') as $boxId) {
            $packing->markPacked($order, (int) $boxId);
        }
    }
}
