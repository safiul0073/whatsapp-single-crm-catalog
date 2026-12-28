<?php

namespace App\Modules\Commerce\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\CreateUnifiedOrderRequest;
use App\Modules\Commerce\Http\Requests\PackOrderRequest;
use App\Modules\Commerce\Http\Requests\SharePackingSlipRequest;
use App\Modules\Commerce\Http\Requests\StoreCustomerAuthSettingsRequest;
use App\Modules\Commerce\Http\Requests\StoreOrderSettingsRequest;
use App\Modules\Commerce\Http\Requests\StorePaymentServicesRequest;
use App\Modules\Commerce\Http\Requests\UpdateOrderPaymentEvidenceRequest;
use App\Modules\Commerce\Http\Requests\UpdateOrderRequest;
use App\Modules\Commerce\Jobs\SendPackingSlipWhatsApp;
use App\Modules\Commerce\Models\CustomerAuthSetting;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Models\WhatsAppAuthChallenge;
use App\Modules\Commerce\Models\WhatsAppCustomerRegistration;
use App\Modules\Commerce\Services\OrderDocumentPresenter;
use App\Modules\Commerce\Services\OrderFormService;
use App\Modules\Commerce\Services\OrderInvoiceWhatsAppService;
use App\Modules\Commerce\Services\OrderPackingService;
use App\Modules\Commerce\Services\OrderPackingSlipShareService;
use App\Modules\Commerce\Services\OrderPaymentProofService;
use App\Modules\Commerce\Services\OrderSettingsService;
use App\Modules\Commerce\Services\OrderWhatsAppTemplateFallbackService;
use App\Modules\Commerce\Services\PaymentServicesService;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Services\UnifiedOrderService;
use App\Modules\Commerce\Services\WhatsAppCustomerAuthService;
use App\Modules\Commerce\Storefront\Services\InvoiceService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use App\Modules\MessageTemplates\Services\MessageTemplateService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

class OrderManagementController extends Controller
{
    public function __construct(protected WorkspaceResolver $workspaces, protected OrderFormService $forms) {}

    public function create(Request $request, ?Order $order = null): View
    {
        $workspace = $this->workspaces->current($request->user());
        if ($order) {
            $this->assertOrder($request, $order);
            abort_unless($order->status === 'needs_details' && ! $order->groups()->exists(), 422);
        }

        return view('commerce::user.create-order', array_merge($this->orderFormData($workspace), ['completingOrder' => $order]));
    }

    public function edit(Request $request, Order $order): View
    {
        $this->assertOrder($request, $order);
        abort_unless($order->isEditable(), 422, 'This order can no longer be edited.');
        $workspace = $this->workspaces->current($request->user());
        $order->load(['groups', 'items', 'contact']);
        $form = $this->orderFormData($workspace);
        $lines = $this->forms->editLines($workspace, $order, $form['products']->pluck('id')->all());

        return view('commerce::user.create-order', array_merge($form, ['completingOrder' => null, 'editingOrder' => $order, 'orderGroups' => $lines['groups'], 'orderBoxes' => $lines['boxes'], 'boxTemplates' => $lines['templates'], 'unavailableLines' => $lines['unavailable'], 'canManagePayments' => $request->user()->can('commerce.orders.payments.manage'), 'paymentMethods' => StoreOrderSetting::paymentMethods($workspace->id, true)]));
    }

    public function update(UpdateOrderRequest $request, Order $order, UnifiedOrderService $orders): RedirectResponse
    {
        $this->assertOrder($request, $order);
        $orders->updateOrder($order, $this->workspaces->current($request->user()), $request->validated());

        return redirect()->route('user.commerce.orders.show', $order)->with('success', __('Order updated.'));
    }

    public function updatePaymentEvidence(UpdateOrderPaymentEvidenceRequest $request, Order $order, OrderPaymentProofService $proofs): RedirectResponse
    {
        $this->assertOrder($request, $order);
        $proofs->update($order, $request->validated());

        return back()->with('success', __('Payment proof updated.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function orderFormData(Workspace $workspace): array
    {
        $wholesaleEnabled = StoreFeatures::wholesaleEnabled($workspace->id);
        $retailEnabled = StoreFeatures::retailEnabled($workspace->id);
        $products = $this->forms->products($workspace);

        return ['wholesaleEnabled' => $wholesaleEnabled, 'retailEnabled' => $retailEnabled, 'products' => $products, 'contacts' => Contact::query()->where('workspace_id', $workspace->id)->orderBy('name')->get(), 'settings' => StoreOrderSetting::forWorkspace($workspace->id), 'workspaceId' => $workspace->id];
    }

    public function previewEdit(UpdateOrderRequest $request, Order $order, UnifiedOrderService $orders): JsonResponse
    {
        $this->assertOrder($request, $order);
        abort_unless($order->isEditable(), 422, 'This order can no longer be edited.');

        return response()->json(['data' => $orders->previewEdit($order, $this->workspaces->current($request->user()), $request->validated())]);
    }

    public function preview(CreateUnifiedOrderRequest $request, UnifiedOrderService $orders): JsonResponse
    {
        return response()->json(['data' => $orders->preview($this->workspaces->current($request->user()), $request->validated())]);
    }

    public function store(CreateUnifiedOrderRequest $request, UnifiedOrderService $orders): RedirectResponse
    {
        $data = $request->validated();
        $data['source'] = 'manual';
        unset($data['adjustments'], $data['customer_reference']);
        $order = $orders->create($this->workspaces->current($request->user()), $data);

        return redirect()->route('user.commerce.orders.show', $order)->with('success', 'Order saved.');
    }

    public function complete(CreateUnifiedOrderRequest $request, Order $order, UnifiedOrderService $orders): RedirectResponse
    {
        $this->assertOrder($request, $order);
        $data = $request->validated();
        unset($data['adjustments'], $data['customer_reference']);
        $orders->completeRequest($order, $this->workspaces->current($request->user()), $data);

        return redirect()->route('user.commerce.orders.show', $order)->with('success', 'Order details confirmed.');
    }

    public function settings(Request $request): View
    {
        $workspaceId = $this->workspaces->current($request->user())->id;
        app(OrderWhatsAppTemplateFallbackService::class)->ensureDraftTemplate($workspaceId);

        return view('commerce::user.order-settings', ['channels' => ChannelAccount::query()->where('workspace_id', $workspaceId)->where('provider', 'whatsapp')->where('status', 'connected')->get(), 'templates' => MessageTemplate::query()->where('workspace_id', $workspaceId)->where('provider', 'whatsapp')->where('category', 'utility')->get(), 'settings' => StoreOrderSetting::forWorkspace($workspaceId), 'paymentMethods' => StoreOrderSetting::paymentMethods($workspaceId), 'defaultPaymentMethods' => StoreOrderSetting::defaultPaymentMethods()]);
    }

    public function customerAuthSettings(Request $request): View
    {
        $workspaceId = $this->workspaces->current($request->user())->id;
        $welcomeAttempts = WhatsAppCustomerRegistration::query()->where('workspace_id', $workspaceId)->latest()->limit(10)->get();

        return view('whatsapp-cloud::user.customer-login', ['welcomeAttempts' => $welcomeAttempts, 'channels' => ChannelAccount::query()->where('workspace_id', $workspaceId)->where('provider', 'whatsapp')->where('status', 'connected')->get(), 'authTemplates' => MessageTemplate::query()->where('workspace_id', $workspaceId)->where('provider', 'whatsapp')->where('category', 'authentication')->get(), 'welcomeTemplates' => MessageTemplate::query()->where('workspace_id', $workspaceId)->where('provider', 'whatsapp')->whereIn('category', ['utility', 'marketing'])->get(), 'authSettings' => CustomerAuthSetting::forWorkspace($workspaceId)]);
    }

    public function updateAuthSettings(StoreCustomerAuthSettingsRequest $request, WhatsAppCustomerAuthService $auth): RedirectResponse
    {
        $workspaceId = $this->workspaces->current($request->user())->id;
        $data = $request->validated();
        if (! ($data['welcome_enabled'] ?? false)) {
            $data['welcome_template_id'] = null;
        }
        unset($data['welcome_enabled']);
        foreach (['channel_id' => ChannelAccount::class, 'authentication_template_id' => MessageTemplate::class, 'welcome_template_id' => MessageTemplate::class] as $field => $model) {
            if (! empty($data[$field])) {
                abort_unless($model::query()->where('workspace_id', $workspaceId)->whereKey($data[$field])->exists(), 404);
            }
        }
        $settings = CustomerAuthSetting::forWorkspace($workspaceId);
        $settings->fill($data);
        if ($settings->enabled) {
            try {
                $auth->configuration($workspaceId, $settings);
            } catch (HttpException $exception) {
                throw ValidationException::withMessages(['enabled' => $exception->getMessage()]);
            }
        }
        $settings->save();
        if (! $settings->enabled) {
            WhatsAppAuthChallenge::query()->where('workspace_id', $workspaceId)->whereNull('consumed_at')->whereNull('invalidated_at')->update(['invalidated_at' => now()]);
        }

        return back()->with('success', 'WhatsApp customer login settings saved.');
    }

    public function paymentServices(Request $request): View
    {
        $workspaceId = $this->workspaces->current($request->user())->id;

        return view('commerce::user.payment-services', [
            'paymentMethods' => StoreOrderSetting::paymentMethods($workspaceId),
            'defaultPaymentMethods' => StoreOrderSetting::defaultPaymentMethods(),
        ]);
    }

    public function updatePaymentServices(StorePaymentServicesRequest $request, PaymentServicesService $services): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $data = $request->validated();
        $services->save($workspace, $data['payment_methods'], $request->file('payment_icons', []), $request->file('payment_qr_codes', []));

        return back()->with('success', 'Payment services saved successfully.');
    }

    public function updateSettings(StoreOrderSettingsRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $settings = StoreOrderSetting::forWorkspace($workspace->id);
        $data = $request->validated();
        $data = app(OrderSettingsService::class)->prepare($settings, $data);
        $methods = $data['payment_methods'] ?? null;
        unset($data['payment_methods'], $data['payment_icons'], $data['payment_qr_codes']);
        if ($methods !== null) {
            app(PaymentServicesService::class)->save($workspace, $methods, $request->file('payment_icons', []), $request->file('payment_qr_codes', []));
            $workspace = $workspace->fresh();
        }

        app(OrderSettingsService::class)->save($workspace, $settings, $data);

        return back()->with('success', 'Order settings saved.');
    }

    /**
     * Submits the store's ready-made order update template draft to WhatsApp for approval and selects it.
     */
    public function createWhatsAppTemplate(Request $request, MessageTemplateService $templates): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        [$template, $error] = app(OrderSettingsService::class)->submitReadyTemplate($request->user(), $workspace->id, app(OrderWhatsAppTemplateFallbackService::class), $templates);
        if ($error !== null) {
            return back()->withErrors(['whatsapp_template_id' => $error]);
        }

        return back()->with('success', 'Template "'.$template->name.'" submitted to WhatsApp and selected. It is used automatically once WhatsApp approves it (usually within minutes, sometimes up to 24 hours).');
    }

    public function retailBox(PackOrderRequest $request, Order $order, OrderPackingService $packing): RedirectResponse
    {
        $this->assertOrder($request, $order);
        $packing->addRetailBox($order, $request->validated('quantities'));

        return back()->with('success', 'Retail box created.');
    }

    public function packed(Request $request, Order $order, int $box, OrderPackingService $packing): RedirectResponse|JsonResponse
    {
        $this->assertOrder($request, $order);
        $packed = $request->boolean('packed', true);
        $packing->setBoxPacked($order, $box, $packed);

        return $this->packingResponse($request, $order, $packed ? 'Box marked packed.' : 'Box unmarked.', $box);
    }

    public function packedAll(Request $request, Order $order, OrderPackingService $packing): RedirectResponse|JsonResponse
    {
        $this->assertOrder($request, $order);
        $packing->markAllPacked($order);

        return $this->packingResponse($request, $order, 'All boxes marked packed.');
    }

    private function packingResponse(Request $request, Order $order, string $message, ?int $boxId = null): RedirectResponse|JsonResponse
    {
        if (! $request->expectsJson()) {
            return back()->with('success', $message);
        }
        $order->refresh();

        return response()->json([
            'message' => $message,
            'status' => $order->status,
            'packed_at' => $boxId ? $order->boxes()->find($boxId)?->packed_at?->local()->format('M j, g:i A') : null,
            'packed' => $order->boxes()->whereNotNull('packed_at')->count(),
            'total' => $order->boxes()->count(),
        ]);
    }

    public function slip(Request $request, Order $order, OrderDocumentPresenter $documents): View
    {
        $this->assertOrder($request, $order);
        $order->load([
            'contact',
            'groups',
            'boxes.group',
            'boxes.contents.item.variant.media', 'boxes.contents.item.variant.color.swatchMedia', 'boxes.contents.item.variant.product.primaryMedia', 'boxes.contents.item.variant.product.gallery.media',
            'boxes.contents.item.variant.color',
        ]);

        return view('commerce::user.packing-slip', $documents->present($order));
    }

    /** Printable invoice: A4 by default, the 80mm counter receipt with ?format=receipt. */
    public function invoicePrint(Request $request, Order $order, OrderDocumentPresenter $documents): View
    {
        $this->assertOrder($request, $order);
        $order->ensureInvoice();

        return view($request->query('format') === 'receipt' ? 'commerce::user.pos-receipt' : 'commerce::user.invoice-print', $documents->present($documents->load($order)));
    }

    public function invoice(Request $request, Order $order, InvoiceService $invoices): Response
    {
        $this->assertOrder($request, $order);
        $order->ensureInvoice();
        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response($invoices->pdf($order), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$order->invoice_number.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function sendInvoice(Request $request, Order $order, OrderInvoiceWhatsAppService $invoices): RedirectResponse
    {
        $this->assertOrder($request, $order);
        $result = $invoices->send($order->loadMissing('contact'), manual: true);

        return back()->with($result['status'] === OrderInvoiceWhatsAppService::SENT ? 'success' : 'warning', $result['message']);
    }

    /**
     * Sends one order's packing slip PDF on WhatsApp to the picked people right away and reports each result.
     */
    public function sharePackingSlip(SharePackingSlipRequest $request, Order $order, OrderPackingSlipShareService $share): RedirectResponse
    {
        $this->assertOrder($request, $order);
        $recipients = $share->recipients($order->workspace_id, $request->validated('recipients') ?? [], $request->validated('extra_phone'));
        $result = $share->share($order, $recipients);
        $summary = trans_choice('Packing slip sent to :count person on WhatsApp.|Packing slip sent to :count people on WhatsApp.', $result['sent'], ['count' => $result['sent']]);
        if ($result['problems'] === []) {
            return back()->with('success', $summary);
        }

        return back()->with('warning', trim(($result['sent'] > 0 ? $summary.' ' : '').__('Not sent').' — '.implode(' ', $result['problems'])));
    }

    /**
     * Queues the packing slips of the selected orders for every picked person.
     */
    public function bulkSharePackingSlips(SharePackingSlipRequest $request, OrderPackingSlipShareService $share): RedirectResponse
    {
        $workspaceId = $this->workspaces->current($request->user())->id;
        $recipients = $share->recipients($workspaceId, $request->validated('recipients') ?? [], $request->validated('extra_phone'));
        $orderIds = Order::query()->where('workspace_id', $workspaceId)->whereKey($request->validated('order_ids'))->pluck('id');
        foreach ($orderIds as $orderId) {
            foreach ($recipients as $recipient) {
                SendPackingSlipWhatsApp::dispatch($orderId, $recipient);
            }
        }

        return back()->with('success', __('Sending :orders packing slips to :people on WhatsApp. They go out free when possible, otherwise as your approved order update template.', [
            'orders' => $orderIds->count(),
            'people' => trans_choice(':count person|:count people', count($recipients), ['count' => count($recipients)]),
        ]));
    }

    public function regenerateInvoiceLink(Request $request, Order $order): RedirectResponse
    {
        $this->assertOrder($request, $order);
        $order->ensureInvoice()->regenerateInvoiceToken();

        return back()->with('success', __('A new invoice link was created. The old link no longer works.'));
    }

    public function receipt(Request $request, Order $order): BinaryFileResponse
    {
        $this->assertOrder($request, $order);
        $index = $request->integer('index', 0);
        $path = $index >= 0 ? ($order->payment_evidence['receipts'][$index]['path'] ?? ($index === 0 ? ($order->payment_evidence['receipt_path'] ?? null) : null)) : null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), ['Content-Disposition' => $request->boolean('preview') ? 'inline' : 'attachment', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function assertOrder(Request $request, Order $order): void
    {
        abort_unless($order->workspace_id === $this->workspaces->current($request->user())->id, 404);
    }
}
