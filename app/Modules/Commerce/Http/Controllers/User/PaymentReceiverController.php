<?php

namespace App\Modules\Commerce\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\PaymentReceiverRequest;
use App\Modules\Commerce\Http\Requests\ReceiverAccountRequest;
use App\Modules\Commerce\Http\Requests\ReceiverEntryAssignRequest;
use App\Modules\Commerce\Http\Requests\ReceiverEntryDecisionRequest;
use App\Modules\Commerce\Models\PaymentReceiver;
use App\Modules\Commerce\Models\ReceiverAccount;
use App\Modules\Commerce\Models\ReceiverEntry;
use App\Modules\Commerce\Models\ReceiverSettlement;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\ReceiverLedgerService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Owner view of payment receivers: who collected how much, per service, and what they have handed over.
 */
class PaymentReceiverController extends Controller
{
    public function __construct(private WorkspaceResolver $workspaces, private ReceiverLedgerService $ledger) {}

    public function index(Request $request): View
    {
        $workspaceId = $this->workspaceId($request);
        $store = StoreOrderSetting::forWorkspace($workspaceId);
        $receiverFilter = $request->integer('receiver') ?: null;

        return view('commerce::user.payment-receivers', [
            'currency' => $store->currency,
            'precision' => $store->precision(),
            'totals' => $this->ledger->summary($workspaceId),
            'perReceiver' => $this->ledger->perReceiver($workspaceId),
            'perService' => $this->ledger->perService($workspaceId),
            'canManage' => $request->user()->can('commerce.orders.payments.manage'),
            'entries' => ReceiverEntry::query()->where('workspace_id', $workspaceId)->with(['receiver:id,name', 'order:id,number,total'])
                ->when($receiverFilter, fn (Builder $q, int $id) => $q->where('receiver_id', $id))
                ->when($request->query('status') === 'unassigned', fn (Builder $q) => $q->whereNull('receiver_id')->where('status', 'pending'))
                ->when(in_array($request->query('status'), ReceiverEntry::STATUSES, true), fn (Builder $q) => $q->where('status', $request->query('status')))
                ->when($request->date('from', null, display_timezone()), fn (Builder $q, $d) => $q->where('created_at', '>=', $d->startOfDay()->utc()))
                ->when($request->date('to', null, display_timezone()), fn (Builder $q, $d) => $q->where('created_at', '<=', $d->endOfDay()->utc()))
                ->latest('id')->paginate(25, ['*'], 'entries_page')->withQueryString(),
            'settlements' => ReceiverSettlement::query()->where('workspace_id', $workspaceId)->with('receiver:id,name')
                ->when($receiverFilter, fn (Builder $q, int $id) => $q->where('receiver_id', $id))
                ->latest('id')->paginate(25, ['*'], 'settlements_page')->withQueryString(),
        ]);
    }

    public function store(PaymentReceiverRequest $request): RedirectResponse
    {
        PaymentReceiver::query()->create([...$request->validated(), 'workspace_id' => $this->workspaceId($request)]);

        return $this->back('receivers', __('Receiver added. Share the username and password with them.'));
    }

    public function update(PaymentReceiverRequest $request, PaymentReceiver $receiver): RedirectResponse
    {
        $this->assertWorkspace($request, $receiver->workspace_id);
        $data = $request->validated();
        if (blank($data['password'] ?? null)) {
            unset($data['password']);
        } else {
            $receiver->tokens()->delete();
        }
        if (! $data['active']) {
            $receiver->tokens()->delete();
        }
        $receiver->update($data);

        return $this->back('receivers', __('Receiver updated.'));
    }

    public function destroy(Request $request, PaymentReceiver $receiver): RedirectResponse
    {
        abort_unless($request->user()->can('commerce.orders.payments.manage'), 403);
        $this->assertWorkspace($request, $receiver->workspace_id);
        abort_if($receiver->entries()->exists() || $receiver->settlements()->exists(), 422, __('This receiver has ledger history. Deactivate them instead.'));
        $receiver->tokens()->delete();
        $receiver->delete();

        return $this->back('receivers', __('Receiver removed.'));
    }

    public function storeAccount(ReceiverAccountRequest $request, PaymentReceiver $receiver): RedirectResponse
    {
        $this->assertWorkspace($request, $receiver->workspace_id);
        $receiver->accounts()->create([...$request->validated(), 'workspace_id' => $receiver->workspace_id]);

        return $this->back('receivers', __('Account added. Customer receipts with this receiver name now go to :name.', ['name' => $receiver->name]));
    }

    public function destroyAccount(Request $request, PaymentReceiver $receiver, ReceiverAccount $account): RedirectResponse
    {
        abort_unless($request->user()->can('commerce.orders.payments.manage'), 403);
        $this->assertWorkspace($request, $receiver->workspace_id);
        abort_unless($account->receiver_id === $receiver->id, 404);
        $account->delete();

        return $this->back('receivers', __('Account removed.'));
    }

    public function assign(ReceiverEntryAssignRequest $request, ReceiverEntry $entry): RedirectResponse
    {
        $this->assertWorkspace($request, $entry->workspace_id);
        $this->ledger->assign($entry, PaymentReceiver::query()->findOrFail($request->validated('receiver_id')));

        if ($request->validated('redirect_to') === 'order') {
            return redirect()->route('user.commerce.orders.show', $entry->order_id)->with('success', __('Payment assigned to the receiver.'));
        }

        return $this->back('entries', __('Payment assigned to the receiver.'));
    }

    public function decide(ReceiverEntryDecisionRequest $request, ReceiverEntry $entry): RedirectResponse
    {
        $this->assertWorkspace($request, $entry->workspace_id);
        $this->ledger->decide($entry, $request->validated('status'), 'user', $request->user()->id, $request->validated('note'));

        return $this->back('entries', __('Payment updated.'));
    }

    public function received(Request $request, ReceiverSettlement $settlement): RedirectResponse
    {
        abort_unless($request->user()->can('commerce.orders.payments.manage'), 403);
        $this->assertWorkspace($request, $settlement->workspace_id);
        $this->ledger->markReceived($settlement, $request->user()->id);

        return $this->back('settlements', __('Handover marked as received.'));
    }

    public function settlementProof(Request $request, ReceiverSettlement $settlement): BinaryFileResponse
    {
        $this->assertWorkspace($request, $settlement->workspace_id);
        abort_unless($settlement->proof_path && Storage::disk('local')->exists($settlement->proof_path), 404);

        return response()->file(Storage::disk('local')->path($settlement->proof_path), ['Content-Disposition' => 'inline', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function workspaceId(Request $request): int
    {
        return $this->workspaces->current($request->user())->id;
    }

    private function assertWorkspace(Request $request, int $workspaceId): void
    {
        abort_unless($workspaceId === $this->workspaceId($request), 404);
    }

    private function back(string $tab, string $message): RedirectResponse
    {
        return redirect()->to(route('user.commerce.receivers.index').'?tab='.$tab)->with('success', $message);
    }
}
