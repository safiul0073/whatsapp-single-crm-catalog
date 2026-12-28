<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\Api\Owner\OwnerOrderCustomerRequest;
use App\Modules\Commerce\Http\Requests\Api\Owner\OwnerOrderListRequest;
use App\Modules\Commerce\Http\Requests\BulkTransitionOrdersRequest;
use App\Modules\Commerce\Http\Requests\DeleteOrdersRequest;
use App\Modules\Commerce\Http\Requests\ExtendOrderHoldRequest;
use App\Modules\Commerce\Http\Requests\OrderEditDecisionRequest;
use App\Modules\Commerce\Http\Requests\QuoteOrderRequest;
use App\Modules\Commerce\Http\Requests\SendOrderMessageRequest;
use App\Modules\Commerce\Http\Requests\TransitionOrderRequest;
use App\Modules\Commerce\Http\Requests\UpdateShipmentRequest;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderCustomerService;
use App\Modules\Commerce\Services\OrderInventoryService;
use App\Modules\Commerce\Services\OrderListService;
use App\Modules\Commerce\Services\OrderMessageService;
use App\Modules\Commerce\Services\OrderWorkflowService;
use App\Modules\Commerce\Services\OwnerOrderPresenter;
use App\Modules\Commerce\Storefront\Models\OrderEditRequest;
use App\Modules\Commerce\Storefront\Services\OrderEditRequestService;
use App\Modules\Inbox\Services\InboxService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Order list, order page and order actions of the owner web app. */
class OwnerOrderController extends Controller
{
    public function __construct(
        protected WorkspaceResolver $workspaces,
        protected OrderWorkflowService $orders,
        protected OwnerOrderPresenter $presenter,
    ) {}

    public function index(OwnerOrderListRequest $request, OrderListService $list): JsonResponse
    {
        $user = $request->user();
        $store = $this->workspaces->current($user);
        $orders = $list->query($store->id, $request->filters(), $user->can('commerce.orders.customer.view'))
            ->with([
                'contact:id,name,phone,email', 'payments', 'receiverEntry.receiver:id,name', 'events:id,order_id,key,note',
                'items.variant.color.swatchMedia', 'items.variant.product.primaryMedia', 'items.variant.product.gallery.media',
            ])
            ->withExists(['editRequests as has_pending_edit_request' => fn ($query) => $query->where('status', 'pending')])
            ->latest()->latest('id')->paginate(25);
        $counts = $list->statusCounts($store->id);
        $canUpdate = $user->can('commerce.orders.update');

        return response()->json([
            'data' => $orders->getCollection()->map(fn (Order $order): array => $this->presenter->row($order, $user))->all(),
            'meta' => [
                'page' => $orders->currentPage(),
                'pages' => $orders->lastPage(),
                'total' => $orders->total(),
                'from' => $orders->firstItem(),
                'to' => $orders->lastItem(),
                'counts' => $counts,
                'all' => (int) $counts->sum(),
                'sources' => Order::query()->where('workspace_id', $store->id)->whereNotNull('source')->distinct()->pluck('source'),
                'slip_recipients' => $canUpdate ? array_values(StoreOrderSetting::forWorkspace($store->id)->packing_slip_recipients ?? []) : [],
                'can' => [
                    'create' => $user->can('commerce.orders.create'),
                    'update' => $canUpdate,
                    'delete' => $store->isOwner($user),
                    'settings' => $user->can('commerce.orders.settings'),
                    'chat' => $user->canAny(['inbox.view', 'inbox.assigned_only']),
                ],
            ],
        ]);
    }

    public function show(Request $request, string $workspace, Order $order): JsonResponse
    {
        return response()->json(['data' => $this->presenter->detail($order, $request->user())]);
    }

    public function transition(TransitionOrderRequest $request, string $workspace, Order $order): JsonResponse
    {
        $this->orders->transition($order, $request->string('status')->toString(), $request->validated());

        return $this->saved($request, $order, __('Order status updated.'));
    }

    public function bulkTransition(BulkTransitionOrdersRequest $request): JsonResponse
    {
        $orders = $this->selected($request, $request->validated('ids'));
        $skipped = [];
        foreach ($orders as $order) {
            try {
                $this->orders->transition($order, $request->validated('status'));
            } catch (ValidationException $exception) {
                $skipped[] = ['number' => $order->number, 'reason' => (string) collect($exception->errors())->flatten()->first()];
            }
        }
        $updated = $orders->count() - count($skipped);

        return response()->json([
            'message' => trans_choice(':count order updated.|:count orders updated.', $updated, ['count' => $updated]),
            'data' => ['updated' => $updated, 'skipped' => $skipped],
        ]);
    }

    public function destroy(Request $request, string $workspace, Order $order): JsonResponse
    {
        abort_unless($this->workspaces->current($request->user())->isOwner($request->user()), 403);
        $this->orders->delete($order);

        return response()->json(['message' => __('Order :number deleted.', ['number' => $order->number]), 'data' => null]);
    }

    public function bulkDestroy(DeleteOrdersRequest $request): JsonResponse
    {
        $orders = $this->selected($request, $request->validated('ids'));
        $orders->each(fn (Order $order) => $this->orders->delete($order));

        return response()->json(['message' => trans_choice(':count order deleted.|:count orders deleted.', $orders->count(), ['count' => $orders->count()]), 'data' => null]);
    }

    public function quote(QuoteOrderRequest $request, string $workspace, Order $order): JsonResponse
    {
        $this->orders->quote($order, $request->validated());

        return $this->saved($request, $order, __('Quote saved.'));
    }

    public function hold(ExtendOrderHoldRequest $request, string $workspace, Order $order, OrderInventoryService $inventory): JsonResponse
    {
        $expiresAt = $inventory->holdUntil($order, $request->filled('until') ? $request->date('until') : null, $request->integer('hours'));

        return $this->saved($request, $order, __('Stock is now held until :time.', ['time' => $expiresAt->local()->format('M j, Y · g:i A')]));
    }

    public function shipment(UpdateShipmentRequest $request, string $workspace, Order $order): JsonResponse
    {
        $this->orders->updateShipment($order, $request->validated());

        return $this->saved($request, $order, __('Shipment details updated.'));
    }

    public function customer(OwnerOrderCustomerRequest $request, string $workspace, Order $order, OrderCustomerService $customers): JsonResponse
    {
        $customers->update($order, $request->validated());

        return $this->saved($request, $order, __('Customer contact details updated.'));
    }

    public function decideEdit(OrderEditDecisionRequest $request, string $workspace, Order $order, OrderEditRequest $editRequest, OrderEditRequestService $edits): JsonResponse
    {
        abort_unless($editRequest->order_id === $order->id, 404);
        $decision = $request->string('decision')->toString();
        $edits->decide($order, $editRequest, $decision, $request->validated('owner_note'), $request->user());

        return $this->saved($request, $order, match ($decision) {
            'approve' => __('Edit approved. The customer can now change this order once.'),
            'reject' => __('Edit request declined.'),
            default => __('Edit permission withdrawn.'),
        });
    }

    public function message(SendOrderMessageRequest $request, string $workspace, Order $order, OrderMessageService $messages): JsonResponse
    {
        $result = $messages->send($request->user(), $order, $request->validated());
        if (! ($result['ok'] ?? false)) {
            throw ValidationException::withMessages(['body' => trim(($result['error'] ?? __('Message could not be sent.')).' '.($result['error_detail'] ?? ''))]);
        }

        return response()->json(['message' => $result['message'] ?? __('Message sent.'), 'data' => ['conversation_url' => $result['conversation_url'] ?? null]]);
    }

    /** Finds or starts the customer's WhatsApp chat and says where to open it. Nothing is sent. */
    public function chat(Request $request, string $workspace, Order $order, InboxService $inbox): JsonResponse
    {
        abort_unless($order->contact_id !== null, 404);
        $chat = $inbox->openForContact($request->user(), $order->contact_id, 'whatsapp');

        return response()->json(['message' => null, 'data' => ['url' => route('user.inbox.index', ['conversation' => $chat['conversation']['id']])]]);
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return Collection<int, Order>
     */
    protected function selected(Request $request, array $ids): Collection
    {
        $orders = Order::query()->where('workspace_id', $this->workspaces->current($request->user())->id)->whereKey($ids)->get();
        abort_unless($orders->count() === count($ids), 404);

        return $orders;
    }

    protected function saved(Request $request, Order $order, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'data' => $this->presenter->detail($order->refresh(), $request->user())]);
    }
}
