<?php

namespace App\Modules\Manufacturing\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Manufacturing\Http\Controllers\User\OrderController;
use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\Payment;
use App\Modules\Manufacturing\Services\CostingService;
use App\Modules\Manufacturing\Services\OwnerManufacturingPresenter;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OwnerManufacturingOrderController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(private OwnerManufacturingPresenter $present, private CostingService $costings) {}

    public function index(): JsonResponse
    {
        $page = $this->panelData([OrderController::class, 'index']);

        return $this->page($page['orders'], fn (ManufacturingOrder $order): array => [
            ...$this->present->orderRow($order, $this->costings->precision($order->inquiry)),
            'pending_payments' => (int) $order->pending_payments_count,
        ]);
    }

    public function show(Request $request, ManufacturingOrder $order): JsonResponse
    {
        $page = $this->panelData([OrderController::class, 'show'], ['order' => $order]);
        $precision = $page['precision'];
        $can = $this->present->abilities($request->user());

        return response()->json(['data' => [
            ...$this->present->orderRow($order, $precision),
            'advance' => $this->present->money($order->advance_minor, $precision),
            'paid' => $this->present->money($order->paid_minor, $precision),
            'stages' => $order->stages->map($this->present->stage(...))->values(),
            'shipments' => $order->shipments->map($this->present->shipment(...))->values(),
            'payments' => $order->payments->concat($page['samplePayments'])->unique('id')->map(fn (Payment $payment): array => $this->present->payment($payment, $precision))->values(),
            'payment_panel' => $this->present->paymentPanel($page, $precision),
            'customer_documents' => $page['customerPo']->map($this->present->media(...))->values(),
            'fabric_plan' => $page['fabricPlan'] ? $this->present->fabric($page['fabricPlan'], $page['fabricResult'], $precision, $can['see_costing']) : null,
            'can' => $can,
        ]]);
    }
}
