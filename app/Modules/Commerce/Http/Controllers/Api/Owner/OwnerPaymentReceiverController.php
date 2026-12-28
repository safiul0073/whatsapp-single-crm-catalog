<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\PaymentReceiverRequest;
use App\Modules\Commerce\Http\Requests\ReceiverAccountRequest;
use App\Modules\Commerce\Http\Requests\ReceiverEntryDecisionRequest;
use App\Modules\Commerce\Models\PaymentReceiver;
use App\Modules\Commerce\Models\ReceiverAccount;
use App\Modules\Commerce\Models\ReceiverEntry;
use App\Modules\Commerce\Models\ReceiverSettlement;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Services\ReceiverLedgerService;
use App\Modules\Commerce\Services\StorefrontUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** People who collect customer payments for the store: what they hold, and what they handed over. */
class OwnerPaymentReceiverController extends Controller
{
    private const TOTALS = ['pending_minor' => 'pending', 'confirmed_minor' => 'confirmed', 'settled_minor' => 'handed_over', 'in_transit_minor' => 'on_the_way', 'balance_minor' => 'balance'];

    public function __construct(protected ReceiverLedgerService $ledger) {}

    public function index(Request $request, StorefrontUrl $storefront): JsonResponse
    {
        $storeId = $this->storeId($request);
        $settings = StoreOrderSetting::forWorkspace($storeId);
        $precision = $settings->precision();
        $totals = $this->ledger->summary($storeId);

        return response()->json(['data' => [
            'currency' => $settings->currency,
            'sign_in_url' => $storefront->path($storeId, 'receiver'),
            'totals' => $this->totals($totals, $precision) + ['pending_count' => $totals['pending_count'], 'unassigned_count' => $totals['unassigned_count']],
            'receivers' => $this->ledger->perReceiver($storeId)->map(fn (array $row): array => $this->receiver($row['receiver']) + $this->totals($row['summary'], $precision))->all(),
            'services' => $this->ledger->perService($storeId)->groupBy('payment_method_name')->map(fn (Collection $rows, string $name): array => [
                'name' => $name,
                'payments' => (int) $rows->sum('entries'),
                'pending' => $this->money((int) $rows->where('status', 'pending')->sum('amount_minor'), $precision),
                'confirmed' => $this->money((int) $rows->where('status', 'confirmed')->sum('amount_minor'), $precision),
            ])->values()->all(),
            'service_names' => array_values(array_unique([...array_column(StoreOrderSetting::paymentMethods($storeId), 'name'), 'Zelle', 'Venmo', 'Cash App', 'Chime', 'Remitly', 'Western Union', 'MoneyGram'])),
        ]]);
    }

    public function entries(Request $request): JsonResponse
    {
        $storeId = $this->storeId($request);
        $precision = StoreOrderSetting::forWorkspace($storeId)->precision();
        $entries = $this->ledger->entries($storeId, [
            'receiver' => $request->integer('receiver') ?: null,
            'status' => $request->string('status')->toString(),
            'from' => $request->date('from', null, display_timezone()),
            'to' => $request->date('to', null, display_timezone()),
        ])->paginate(25);

        return $this->page($entries, fn (ReceiverEntry $entry): array => [
            'id' => $entry->id,
            'order' => $entry->order ? [
                'id' => $entry->order->id,
                'number' => $entry->order->number,
                'total' => $entry->order->total === null ? null : $this->money(OrderMoney::minor($entry->order->total, $precision), $precision),
                'receipt_url' => route('api.v1.owner.commerce.orders.receipt', ['workspace' => $storeId, 'order' => $entry->order->id, 'preview' => 1], false),
            ] : null,
            'differs' => $entry->order?->total !== null && OrderMoney::minor($entry->order->total, $precision) !== $entry->amount_minor,
            'receiver' => $entry->receiver ? ['id' => $entry->receiver->id, 'name' => $entry->receiver->name] : null,
            'typed_name' => $entry->receiver_name,
            'service' => $entry->payment_method_name,
            'currency' => $entry->currency,
            'amount' => $this->money($entry->amount_minor, $precision),
            'transaction_id' => $entry->transaction_id,
            'status' => $entry->status,
            'decided_by' => $entry->decided_by_type === null ? null : ($entry->decided_by_type === 'receiver' ? 'receiver' : 'store'),
            'note' => $entry->note,
            'created_at' => $entry->created_at?->toIso8601String(),
        ]);
    }

    public function settlements(Request $request): JsonResponse
    {
        $storeId = $this->storeId($request);
        $precision = StoreOrderSetting::forWorkspace($storeId)->precision();
        $settlements = ReceiverSettlement::query()->where('workspace_id', $storeId)->with('receiver:id,name')
            ->when($request->integer('receiver'), fn ($query, int $id) => $query->where('receiver_id', $id))
            ->latest('id')->paginate(25);

        return $this->page($settlements, fn (ReceiverSettlement $settlement): array => [
            'id' => $settlement->id,
            'receiver' => $settlement->receiver?->name,
            'currency' => $settlement->currency,
            'amount' => $this->money($settlement->amount_minor, $precision),
            'method' => $settlement->method,
            'reference' => $settlement->reference,
            'note' => $settlement->note,
            'proof_url' => $settlement->proof_path ? route('api.v1.owner.commerce.receivers.settlements.proof', ['workspace' => $storeId, 'settlement' => $settlement->id], false) : null,
            'status' => $settlement->status,
            'created_at' => $settlement->created_at?->toIso8601String(),
            'received_at' => $settlement->received_at?->toIso8601String(),
        ]);
    }

    public function store(PaymentReceiverRequest $request): JsonResponse
    {
        $receiver = PaymentReceiver::query()->create([...$request->validated(), 'workspace_id' => $this->storeId($request)]);

        return response()->json(['message' => __('Receiver added. Share the username and password with them.'), 'data' => ['id' => $receiver->id]], 201);
    }

    public function update(PaymentReceiverRequest $request, string $workspace, PaymentReceiver $receiver): JsonResponse
    {
        $this->ledger->updateReceiver($receiver, $request->validated());

        return $this->done(__('Receiver updated.'));
    }

    public function destroy(string $workspace, PaymentReceiver $receiver): JsonResponse
    {
        $this->ledger->removeReceiver($receiver);

        return $this->done(__('Receiver removed.'));
    }

    public function storeAccount(ReceiverAccountRequest $request, string $workspace, PaymentReceiver $receiver): JsonResponse
    {
        $receiver->accounts()->create([...$request->validated(), 'workspace_id' => $receiver->workspace_id]);

        return $this->done(__('Account added. Payments sent to this name now go to :name.', ['name' => $receiver->name]));
    }

    public function destroyAccount(string $workspace, PaymentReceiver $receiver, ReceiverAccount $account): JsonResponse
    {
        abort_unless($account->receiver_id === $receiver->id, 404);
        $account->delete();

        return $this->done(__('Account removed.'));
    }

    public function decide(ReceiverEntryDecisionRequest $request, string $workspace, ReceiverEntry $entry): JsonResponse
    {
        abort_unless($entry->status === 'pending', 422, __('This payment was already checked.'));
        $this->ledger->decide($entry, $request->validated('status'), 'user', $request->user()->id, $request->validated('note'));

        return $this->done($request->validated('status') === 'confirmed' ? __('Payment confirmed.') : __('Payment rejected.'));
    }

    public function received(Request $request, string $workspace, ReceiverSettlement $settlement): JsonResponse
    {
        abort_unless($settlement->status === 'sent', 422, __('This handover was already marked as received.'));
        $this->ledger->markReceived($settlement, $request->user()->id);

        return $this->done(__('Handover marked as received.'));
    }

    public function settlementProof(string $workspace, ReceiverSettlement $settlement): BinaryFileResponse
    {
        abort_unless($settlement->proof_path && Storage::disk('local')->exists($settlement->proof_path), 404);

        return response()->file(Storage::disk('local')->path($settlement->proof_path), ['Content-Disposition' => 'inline', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** @return array<string, mixed> */
    protected function receiver(PaymentReceiver $receiver): array
    {
        return [
            ...$receiver->only(['id', 'name', 'username', 'phone', 'active']),
            'last_login_at' => $receiver->last_login_at?->toIso8601String(),
            'accounts' => $receiver->accounts->map->only(['id', 'service', 'account_name'])->values()->all(),
        ];
    }

    /**
     * @param  array<string, int>  $summary
     * @return array<string, string>
     */
    protected function totals(array $summary, int $precision): array
    {
        return collect(self::TOTALS)->mapWithKeys(fn (string $name, string $key): array => [$name => $this->money($summary[$key], $precision)])->all();
    }

    /** A balance can be below zero when a customer sends new proof for a payment whose money was already handed over. */
    protected function money(int $minor, int $precision): string
    {
        return ($minor < 0 ? '-' : '').OrderMoney::decimal(abs($minor), $precision);
    }

    protected function storeId(Request $request): int
    {
        return (int) $request->attributes->get('mobile_workspace_id');
    }

    protected function page(LengthAwarePaginator $page, callable $row): JsonResponse
    {
        return response()->json([
            'data' => $page->getCollection()->map($row)->all(),
            'meta' => ['page' => $page->currentPage(), 'pages' => $page->lastPage(), 'from' => $page->firstItem(), 'to' => $page->lastItem(), 'total' => $page->total()],
        ]);
    }

    protected function done(string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'data' => null]);
    }
}
