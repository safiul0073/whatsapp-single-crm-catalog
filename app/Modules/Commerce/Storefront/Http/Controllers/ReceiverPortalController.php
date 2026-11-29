<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\ReceiverEntryDecisionRequest;
use App\Modules\Commerce\Models\PaymentReceiver;
use App\Modules\Commerce\Models\ReceiverEntry;
use App\Modules\Commerce\Models\ReceiverSettlement;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Services\ReceiverLedgerService;
use App\Modules\Commerce\Storefront\Http\Requests\ReceiverLoginRequest;
use App\Modules\Commerce\Storefront\Http\Requests\ReceiverSettlementRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Storefront API for payment receivers: sign in, confirm customer payments, see their balance and record handovers.
 */
class ReceiverPortalController extends Controller
{
    public function __construct(private ReceiverLedgerService $ledger) {}

    public function login(ReceiverLoginRequest $r): JsonResponse
    {
        $workspaceId = $r->attributes->get('store_workspace')->id;
        $key = 'storefront:receiver:'.$workspaceId.':'.hash('sha256', $r->validated('username'));
        abort_if(RateLimiter::tooManyAttempts($key, 5), 429, 'Too many attempts. Try again in a few minutes.');
        RateLimiter::hit($key, 300);
        $receiver = PaymentReceiver::query()->where('workspace_id', $workspaceId)->where('username', $r->validated('username'))->first();
        $valid = Hash::check($r->validated('password'), $receiver?->password ?: '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
        abort_unless($valid && $receiver && $receiver->active, 422, 'Invalid login details.');
        RateLimiter::clear($key);
        $receiver->update(['last_login_at' => now()]);

        return response()->json(['data' => ['token' => $receiver->createToken('receiver', ['receiver'], now()->addDays(14))->plainTextToken, 'receiver' => $this->profile($receiver)]]);
    }

    public function logout(Request $r): JsonResponse
    {
        $this->receiver($r)->currentAccessToken()->delete();

        return response()->json(['success' => true]);
    }

    public function me(Request $r): JsonResponse
    {
        $receiver = $this->receiver($r);
        $precision = $this->precision($receiver);
        $summary = $this->ledger->summary($receiver->workspace_id, $receiver->id);

        return response()->json(['data' => [
            'receiver' => $this->profile($receiver),
            'currency' => StoreOrderSetting::forWorkspace($receiver->workspace_id)->currency,
            'summary' => collect($summary)->mapWithKeys(fn (int $value, string $key): array => [str_replace('_minor', '', $key) => str_ends_with($key, '_minor') ? OrderMoney::decimal($value, $precision) : $value])->all(),
            'accounts' => $receiver->accounts()->where('active', true)->orderBy('service')->get(['service', 'account_name'])->toArray(),
        ]]);
    }

    public function entries(Request $r): JsonResponse
    {
        $receiver = $this->receiver($r);
        $precision = $this->precision($receiver);
        $page = ReceiverEntry::query()->where('receiver_id', $receiver->id)->with('order:id,number,total,customer_snapshot,payment_evidence')
            ->when(in_array($r->query('status'), ReceiverEntry::STATUSES, true), fn ($q) => $q->where('status', $r->query('status')))
            ->latest('id')->paginate(20);

        return response()->json([
            'data' => $page->getCollection()->map(fn (ReceiverEntry $entry): array => [
                'id' => $entry->id,
                'order_number' => $entry->order?->number,
                'customer_name' => $entry->order?->customer_snapshot['name'] ?? null,
                'service' => $entry->payment_method_name,
                'receiver_name' => $entry->receiver_name,
                'amount' => OrderMoney::decimal($entry->amount_minor, $precision),
                'currency' => $entry->currency,
                'order_total' => $entry->order ? OrderMoney::decimal(OrderMoney::minor($entry->order->total, $precision), $precision) : null,
                'transaction_id' => $entry->transaction_id,
                'sender' => $entry->order?->payment_evidence['fields'] ?? [],
                'receipts' => count($entry->order?->payment_evidence['receipts'] ?? []),
                'status' => $entry->status,
                'note' => $entry->note,
                'created_at' => $entry->created_at?->toIso8601String(),
                'decided_at' => $entry->decided_at?->toIso8601String(),
            ])->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function decide(ReceiverEntryDecisionRequest $r, int $id): JsonResponse
    {
        $receiver = $this->receiver($r);
        $entry = ReceiverEntry::query()->where('receiver_id', $receiver->id)->findOrFail($id);
        abort_unless($entry->status === 'pending', 422, 'This payment was already handled.');
        $this->ledger->decide($entry, $r->validated('status'), 'receiver', $receiver->id, $r->validated('note'));

        return response()->json(['success' => true]);
    }

    public function receipt(Request $r, int $id, int $index): BinaryFileResponse
    {
        $entry = ReceiverEntry::query()->where('receiver_id', $this->receiver($r)->id)->with('order:id,payment_evidence')->findOrFail($id);
        $path = $entry->order?->payment_evidence['receipts'][$index]['path'] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), ['Content-Disposition' => 'inline', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function settlements(Request $r): JsonResponse
    {
        $receiver = $this->receiver($r);
        $precision = $this->precision($receiver);

        return response()->json(['data' => ReceiverSettlement::query()->where('receiver_id', $receiver->id)->latest('id')->limit(100)->get()->map(fn (ReceiverSettlement $s): array => [
            'id' => $s->id,
            'amount' => OrderMoney::decimal($s->amount_minor, $precision),
            'currency' => $s->currency,
            'method' => $s->method,
            'reference' => $s->reference,
            'note' => $s->note,
            'status' => $s->status,
            'created_at' => $s->created_at?->toIso8601String(),
            'received_at' => $s->received_at?->toIso8601String(),
        ])->all()]);
    }

    public function storeSettlement(ReceiverSettlementRequest $r): JsonResponse
    {
        $settlement = $this->ledger->settle($this->receiver($r), $r->safe()->except('proof'), $r->file('proof'));

        return response()->json(['data' => ['id' => $settlement->id]], 201);
    }

    private function receiver(Request $r): PaymentReceiver
    {
        return $r->attributes->get('store_receiver');
    }

    private function precision(PaymentReceiver $receiver): int
    {
        return StoreOrderSetting::forWorkspace($receiver->workspace_id)->precision();
    }

    /**
     * @return array{id: int, name: string, username: string}
     */
    private function profile(PaymentReceiver $receiver): array
    {
        return ['id' => $receiver->id, 'name' => $receiver->name, 'username' => $receiver->username];
    }
}
