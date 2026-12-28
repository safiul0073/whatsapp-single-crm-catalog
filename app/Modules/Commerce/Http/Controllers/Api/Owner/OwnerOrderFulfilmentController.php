<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\PackOrderRequest;
use App\Modules\Commerce\Http\Requests\ReceiverEntryAssignRequest;
use App\Modules\Commerce\Http\Requests\SharePackingSlipRequest;
use App\Modules\Commerce\Http\Requests\UpdateOrderPaymentEvidenceRequest;
use App\Modules\Commerce\Jobs\SendPackingSlipWhatsApp;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\PaymentReceiver;
use App\Modules\Commerce\Models\ReceiverEntry;
use App\Modules\Commerce\Services\OrderInvoiceWhatsAppService;
use App\Modules\Commerce\Services\OrderPackingService;
use App\Modules\Commerce\Services\OrderPackingSlipShareService;
use App\Modules\Commerce\Services\OrderPaymentProofService;
use App\Modules\Commerce\Services\OwnerOrderPresenter;
use App\Modules\Commerce\Services\ReceiverLedgerService;
use App\Modules\Commerce\Storefront\Services\InvoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Packing, documents and payment proof of one order in the owner web app. */
class OwnerOrderFulfilmentController extends Controller
{
    public function __construct(protected OwnerOrderPresenter $presenter) {}

    public function addBox(PackOrderRequest $request, string $workspace, Order $order, OrderPackingService $packing): JsonResponse
    {
        $packing->addRetailBox($order, $request->validated('quantities'));

        return $this->saved($request, $order, __('Box created.'));
    }

    public function packBox(Request $request, string $workspace, Order $order, int $box, OrderPackingService $packing): JsonResponse
    {
        $isPacked = $request->boolean('packed', true);
        $packing->setBoxPacked($order, $box, $isPacked);

        return $this->saved($request, $order, $isPacked ? __('Box marked packed.') : __('Box unmarked.'));
    }

    public function packAll(Request $request, string $workspace, Order $order, OrderPackingService $packing): JsonResponse
    {
        $packing->markAllPacked($order);

        return $this->saved($request, $order, __('All boxes marked packed.'));
    }

    public function invoice(Request $request, string $workspace, Order $order, InvoiceService $invoices): Response
    {
        $order->ensureInvoice();

        return $this->pdf($invoices->pdf($order), $order->invoice_number, $request->boolean('download'));
    }

    public function packingSlip(Request $request, string $workspace, Order $order, InvoiceService $invoices): Response
    {
        return $this->pdf($invoices->packingSlipPdf($order), $order->number.'-packing-slip', $request->boolean('download'));
    }

    public function sendInvoice(Request $request, string $workspace, Order $order, OrderInvoiceWhatsAppService $invoices): JsonResponse
    {
        $result = $invoices->send($order->loadMissing('contact'), manual: true);
        if ($result['status'] !== OrderInvoiceWhatsAppService::SENT) {
            throw ValidationException::withMessages(['invoice' => $result['message']]);
        }

        return $this->saved($request, $order, $result['message']);
    }

    public function newInvoiceLink(Request $request, string $workspace, Order $order): JsonResponse
    {
        $order->ensureInvoice()->regenerateInvoiceToken();

        return $this->saved($request, $order, __('A new invoice link was created. The old link no longer works.'));
    }

    public function shareSlip(SharePackingSlipRequest $request, string $workspace, Order $order, OrderPackingSlipShareService $share): JsonResponse
    {
        $result = $share->share($order, $this->recipients($request, $order->workspace_id, $share));
        $summary = $result['sent'] > 0
            ? trans_choice('Packing slip sent to :count person on WhatsApp.|Packing slip sent to :count people on WhatsApp.', $result['sent'], ['count' => $result['sent']])
            : null;
        if ($result['problems'] !== [] && $summary === null) {
            throw ValidationException::withMessages(['recipients' => array_values($result['problems'])]);
        }

        return response()->json(['message' => $summary, 'data' => ['problems' => array_values($result['problems'])]]);
    }

    /** Queues the packing slips of the selected orders for every picked person. */
    public function bulkShareSlips(SharePackingSlipRequest $request, OrderPackingSlipShareService $share): JsonResponse
    {
        $storeId = (int) $request->attributes->get('mobile_workspace_id');
        $recipients = $this->recipients($request, $storeId, $share);
        $orderIds = Order::query()->where('workspace_id', $storeId)->whereKey($request->validated('order_ids'))->pluck('id');
        abort_unless($orderIds->count() === count($request->validated('order_ids')), 404);
        foreach ($orderIds as $orderId) {
            foreach ($recipients as $recipient) {
                SendPackingSlipWhatsApp::dispatch($orderId, $recipient);
            }
        }

        return response()->json(['message' => __('Sending :orders packing slips to :people on WhatsApp.', [
            'orders' => $orderIds->count(),
            'people' => trans_choice(':count person|:count people', count($recipients), ['count' => count($recipients)]),
        ]), 'data' => ['problems' => []]]);
    }

    public function paymentProof(UpdateOrderPaymentEvidenceRequest $request, string $workspace, Order $order, OrderPaymentProofService $proofs): JsonResponse
    {
        $proofs->update($order, $request->validated());

        return $this->saved($request, $order, __('Payment proof updated.'));
    }

    public function receipt(Request $request, string $workspace, Order $order): BinaryFileResponse
    {
        $index = max(0, $request->integer('index'));
        $path = $order->payment_evidence['receipts'][$index]['path'] ?? ($index === 0 ? ($order->payment_evidence['receipt_path'] ?? null) : null);
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Disposition' => $request->boolean('preview') ? 'inline' : 'attachment',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function assignReceiver(ReceiverEntryAssignRequest $request, string $workspace, ReceiverEntry $entry, ReceiverLedgerService $ledger): JsonResponse
    {
        abort_unless($entry->workspace_id === (int) $request->attributes->get('mobile_workspace_id'), 404);
        $ledger->assign($entry, PaymentReceiver::query()->where('workspace_id', $entry->workspace_id)->findOrFail($request->validated('receiver_id')));

        return response()->json(['message' => __('Payment assigned to the receiver.'), 'data' => null]);
    }

    /** @return list<array{name: ?string, phone: string}> */
    protected function recipients(SharePackingSlipRequest $request, int $storeId, OrderPackingSlipShareService $share): array
    {
        return $share->recipients($storeId, $request->validated('recipients') ?? [], $request->validated('extra_phone'));
    }

    protected function pdf(string $contents, string $name, bool $isDownload): Response
    {
        return response($contents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($isDownload ? 'attachment' : 'inline').'; filename="'.$name.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    protected function saved(Request $request, Order $order, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'data' => $this->presenter->detail($order->refresh(), $request->user())]);
    }
}
