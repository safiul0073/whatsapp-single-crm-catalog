<?php

namespace App\Modules\Manufacturing\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Modules\Manufacturing\Http\Requests\OrderActionRequest;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\Media;
use App\Modules\Manufacturing\Models\Payment;
use App\Modules\Manufacturing\Models\PaymentRequest;
use App\Modules\Manufacturing\Models\ProductionStage;
use App\Modules\Manufacturing\Services\CostingService;
use App\Modules\Manufacturing\Services\FabricConsumptionService;
use App\Modules\Manufacturing\Services\ManufacturingOrderService;
use App\Modules\Manufacturing\Services\PaymentService;
use App\Modules\Manufacturing\Services\ProductionService;
use App\Modules\Manufacturing\Services\ShipmentService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Manufacturing orders: payments, production tracking, shipment and documents.
 */
class OrderController extends Controller
{
    public function __construct(
        private WorkspaceResolver $workspaces,
        private ManufacturingOrderService $orders,
        private PaymentService $payments,
        private ProductionService $production,
        private ShipmentService $shipments,
        private CostingService $costings,
        private FabricConsumptionService $fabric,
    ) {}

    /**
     * Order list with a stage-by-stage production board.
     */
    public function index(Request $request): View
    {
        $status = in_array($request->query('status'), ManufacturingOrder::STATUSES, true) ? $request->query('status') : null;
        $orders = $this->visible($request)
            ->with(['inquiry:id,number,product_name,total_qty,assigned_to,contact_id', 'inquiry.contact:id,name', 'inquiry.assignee:id,name,first_name,last_name', 'stages'])
            ->withCount(['payments as pending_payments_count' => fn ($query) => $query->where('status', Payment::SUBMITTED)])
            ->when($status, fn ($query) => $query->where('status', $status), fn ($query) => $query->whereNotIn('status', [ManufacturingOrder::DELIVERED, ManufacturingOrder::CANCELLED]))
            ->orderBy('expected_ship_date')
            ->latest('id')
            ->paginate(30)
            ->withQueryString();

        return view('manufacturing::user.orders.index', [
            'orders' => $orders,
            'status' => $status,
            'stageLabels' => ProductionStage::DEFAULTS,
            'production' => $this->production,
        ]);
    }

    public function show(Request $request, ManufacturingOrder $order): View
    {
        $this->authorizeOrder($request, $order);
        $order->load(['inquiry.contact', 'inquiry.fabricPlan', 'inquiry.assignee:id,name,first_name,last_name', 'stages.media', 'payments' => fn ($query) => $query->with(['media', 'reviewer:id,name,first_name,last_name', 'sample:id,number'])->latest('id'), 'shipments.media']);
        $inquiry = $order->inquiry;
        $inquiry->setRelation('order', $order);

        return view('manufacturing::user.orders.show', [
            'order' => $order,
            'inquiry' => $inquiry,
            'precision' => $this->costings->precision($inquiry),
            ...$this->payments->panel($inquiry),
            'samplePayments' => Payment::query()->where('inquiry_id', $inquiry->id)->whereNull('order_id')->with(['media', 'sample:id,number', 'reviewer:id,name,first_name,last_name'])->latest('id')->get(),
            'customerPo' => Media::query()->where('inquiry_id', $inquiry->id)->where('owner_type', 'order')->where('owner_id', $order->id)->get(),
            'percent' => $this->production->percentComplete($order),
            'fabricPlan' => $inquiry->fabricPlan,
            'fabricResult' => $inquiry->fabricPlan ? $this->fabric->calculate($inquiry->fabricPlan, $inquiry) : null,
        ]);
    }

    public function status(OrderActionRequest $request, ManufacturingOrder $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        $this->orders->setStatus($order, $request->validated('status'), $request->user());

        return back()->with('success', __('Order updated.'));
    }

    public function confirmPayment(OrderActionRequest $request, Inquiry $inquiry, Payment $payment): RedirectResponse
    {
        $this->authorizePayment($request, $inquiry, $payment);
        $this->payments->confirm($payment, $request->user(), $request->validated('note'));

        return back()->with('success', __('Payment confirmed.'));
    }

    public function rejectPayment(OrderActionRequest $request, Inquiry $inquiry, Payment $payment): RedirectResponse
    {
        $this->authorizePayment($request, $inquiry, $payment);
        $this->payments->reject($payment, $request->user(), $request->validated('reason'));

        return back()->with('success', __('Payment rejected and the customer told why.'));
    }

    /**
     * Staff record a payment received outside the storefront (cash, bank). It is confirmed at once.
     */
    public function recordPayment(OrderActionRequest $request, Inquiry $inquiry): RedirectResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        $payment = $this->payments->submit($inquiry, $request->safe()->except('proof'), $request->file('proof'), (string) Str::uuid(), 'staff', $request->user()->id);
        $this->payments->confirm($payment, $request->user());

        return back()->withFragment('payments')->with('success', __('Payment recorded.'));
    }

    public function requestPayment(OrderActionRequest $request, Inquiry $inquiry): RedirectResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        $this->payments->request($inquiry, $request->validated(), $request->user());

        return back()->withFragment('payments')->with('success', __('Payment request sent to the customer.'));
    }

    public function cancelPaymentRequest(OrderActionRequest $request, Inquiry $inquiry, PaymentRequest $paymentRequest): RedirectResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        abort_unless($paymentRequest->inquiry_id === $inquiry->id, 404);
        $this->payments->cancelRequest($paymentRequest, $request->user());

        return back()->withFragment('payments')->with('success', __('Payment request cancelled.'));
    }

    public function recordFabric(OrderActionRequest $request, ManufacturingOrder $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        $plan = $order->inquiry->fabricPlan;
        abort_unless($plan, 404);
        $this->fabric->recordActuals($plan, $order->inquiry, $request->validated('rows'), $request->user());

        return redirect()->route('user.manufacturing.orders.show', $order)->withFragment('fabric')->with('success', __('Fabric updated.'));
    }

    public function updateStage(OrderActionRequest $request, ManufacturingOrder $order, ProductionStage $stage): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless($stage->order_id === $order->id, 404);
        $this->production->update($stage, [...$request->safe()->except(['media', 'media_visible']), 'customer_visible' => $request->boolean('customer_visible')], $request->file('media', []), $request->boolean('media_visible', true), $request->user());

        return redirect()->to(route('user.manufacturing.orders.show', $order).'#stage-'.$stage->key)->with('success', __(':stage updated.', ['stage' => $stage->label]));
    }

    public function ship(OrderActionRequest $request, ManufacturingOrder $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        $this->shipments->ship($order, $request->safe()->except('documents'), $request->file('documents', []), $request->user());

        return back()->with('success', __('Shipment recorded and the customer notified.'));
    }

    public function proforma(Request $request, ManufacturingOrder $order): Response
    {
        $this->authorizeOrder($request, $order);

        return $this->pdf($this->orders->proformaPdf($order), $order->proforma_number);
    }

    public function purchaseOrder(Request $request, ManufacturingOrder $order): Response
    {
        $this->authorizeOrder($request, $order);

        return $this->pdf($this->orders->purchaseOrderPdf($order), $order->po_number);
    }

    private function pdf(string $content, string $name): Response
    {
        return response($content, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$name.'.pdf"']);
    }

    private function visible(Request $request): Builder
    {
        $workspace = $this->workspace($request);

        return ManufacturingOrder::query()->where('workspace_id', $workspace->id)
            ->whereIn('inquiry_id', Inquiry::query()->visibleTo($request->user(), $workspace->id)->select('id'));
    }

    private function authorizeOrder(Request $request, ManufacturingOrder $order): void
    {
        abort_unless($this->visible($request)->whereKey($order->id)->exists(), 404);
    }

    private function authorizePayment(Request $request, Inquiry $inquiry, Payment $payment): void
    {
        abort_unless($payment->inquiry_id === $inquiry->id, 404);
        $this->authorizeInquiry($request, $inquiry);
    }

    private function authorizeInquiry(Request $request, Inquiry $inquiry): void
    {
        abort_unless(Inquiry::query()->visibleTo($request->user(), $this->workspace($request)->id)->whereKey($inquiry->id)->exists(), 404);
    }

    private function workspace(Request $request): Workspace
    {
        $workspace = $this->workspaces->current($request->user());
        abort_unless($workspace, 404);

        return $workspace;
    }
}
