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
use App\Modules\Commerce\Models\Catalog;
use App\Modules\Commerce\Models\CustomerAuthSetting;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Models\WhatsAppAuthChallenge;
use App\Modules\Commerce\Models\WhatsAppCustomerRegistration;
use App\Modules\Commerce\Services\OrderDocumentPresenter;
use App\Modules\Commerce\Services\OrderInvoiceWhatsAppService;
use App\Modules\Commerce\Services\OrderPackingService;
use App\Modules\Commerce\Services\OrderPackingSlipShareService;
use App\Modules\Commerce\Services\OrderWhatsAppTemplateFallbackService;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Services\UnifiedOrderService;
use App\Modules\Commerce\Services\WhatsAppCustomerAuthService;
use App\Modules\Commerce\Storefront\Models\PackTemplate;
use App\Modules\Commerce\Storefront\Services\InvoiceService;
use App\Modules\Commerce\Storefront\Services\PackSelectionService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Services\ContactService;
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
    public function __construct(protected WorkspaceResolver $workspaces, protected PackSelectionService $packs) {}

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
        $availableProductIds = $form['products']->pluck('id')->all();
        $orderGroups = [];
        $orderBoxes = [];
        $unavailableLines = [];
        $isBox = fn ($group): bool => $group->mode === 'retail' && ! empty($group->pack_snapshot);
        $boxGroupIds = $order->groups->filter($isBox)->pluck('id')->all();
        $unavailableBoxVariants = $this->packs->unavailableCustomVariantIds($workspace->id, $order->items->whereIn('group_id', $boxGroupIds)->pluck('variant_id')->all());
        foreach ($order->groups as $group) {
            $label = trim($group->product_name.' · '.($group->color_name ?? ''), ' ·');
            if ($isBox($group)) {
                // A custom order box: its product-colour lines share one box, so they are edited together.
                $snapshot = $group->pack_snapshot;
                $key = (string) ($snapshot['cart_group_id'] ?? $snapshot['pack_instance_id'] ?? (($snapshot['template_id'] ?? 'custom').':'.json_encode($snapshot['selection'] ?? [])));
                $boxes = max(1, (int) $group->box_count);
                $orderBoxes[$key] ??= ['key' => $key, 'template_id' => $snapshot['template_id'] ?? null, 'name' => $snapshot['name'] ?? __('Custom box'), 'pack_count' => $boxes, 'items' => []];
                foreach ($order->items->where('group_id', $group->id) as $item) {
                    if (in_array($item->variant_id, $unavailableBoxVariants, true)) {
                        $unavailableLines[] = trim($label.' · '.($item->attributes['size'] ?? ''), ' ·');

                        continue;
                    }
                    $orderBoxes[$key]['items'][] = ['product_id' => $group->product_id, 'color_id' => $group->color_id, 'variant_id' => $item->variant_id, 'quantity' => intdiv((int) $item->quantity, $boxes)];
                }

                continue;
            }
            if (! in_array($group->product_id, $availableProductIds, true)) {
                $unavailableLines[] = $label;

                continue;
            }
            $orderGroups[] = match (true) {
                ! empty($group->pack_snapshot) => ['product_id' => $group->product_id, 'mode' => $group->mode, 'color_id' => $group->color_id, 'box_count' => $group->box_count, 'keep_group_id' => $group->id, 'locked' => true, 'label' => $label.' · '.($group->pack_snapshot['name'] ?? __('Pack')).' × '.$group->box_count,
                    'contents' => collect($group->ratio ?? [])->map(fn ($quantity, $size): string => $size.$quantity)->implode(' ').' · '.$group->pieces_per_box.' '.__('pcs/box')],
                $group->mode === 'retail' => ['product_id' => $group->product_id, 'mode' => 'retail', 'variant_id' => $order->items->firstWhere('group_id', $group->id)?->variant_id, 'quantity' => (int) $group->quantity],
                default => ['product_id' => $group->product_id, 'mode' => 'wholesale', 'color_id' => $group->color_id, 'box_count' => $group->box_count],
            };
        }
        $orderBoxes = array_values(array_filter($orderBoxes, fn (array $box): bool => $box['items'] !== []));
        $boxTemplates = PackTemplate::query()->where('workspace_id', $workspace->id)->where('published', true)->whereNotNull('max_weight_kg')->orderBy('max_weight_kg')->orderBy('position')
            ->get()->map(fn (PackTemplate $template): array => ['id' => $template->id, 'name' => $template->name, 'max_weight_kg' => (float) $template->max_weight_kg, 'min_weight_kg' => $template->min_weight_kg !== null ? (float) $template->min_weight_kg : null])->values()->all();

        return view('commerce::user.create-order', array_merge($form, ['completingOrder' => null, 'editingOrder' => $order, 'orderGroups' => $orderGroups, 'orderBoxes' => $orderBoxes, 'boxTemplates' => $boxTemplates, 'unavailableLines' => array_values(array_unique($unavailableLines)), 'canManagePayments' => $request->user()->can('commerce.orders.payments.manage'), 'paymentMethods' => StoreOrderSetting::paymentMethods($workspace->id, true)]));
    }

    public function update(UpdateOrderRequest $request, Order $order, UnifiedOrderService $orders): RedirectResponse
    {
        $this->assertOrder($request, $order);
        $orders->updateOrder($order, $this->workspaces->current($request->user()), $request->validated());

        return redirect()->route('user.commerce.orders.show', $order)->with('success', __('Order updated.'));
    }

    public function updatePaymentEvidence(UpdateOrderPaymentEvidenceRequest $request, Order $order, UnifiedOrderService $orders): RedirectResponse
    {
        $this->assertOrder($request, $order);
        $data = $request->validated();
        $evidence = $order->payment_evidence ?? [];
        $method = filled($data['payment_method_id'] ?? null)
            ? collect(StoreOrderSetting::paymentMethods($order->workspace_id, true))->firstWhere('id', $data['payment_method_id'])
            : ($evidence['method'] ?? null);
        if (filled($data['payment_method_id'] ?? null) && ! $method) {
            throw ValidationException::withMessages(['payment_method_id' => __('Choose an available payment method.')]);
        }
        $existing = collect($evidence['receipts'] ?? [])->values();
        if ($existing->isEmpty() && filled($evidence['receipt_path'] ?? null)) {
            $existing = collect([['path' => $evidence['receipt_path'], 'name' => basename($evidence['receipt_path'])]]);
        }
        $replace = $request->boolean('replace_receipts');
        $uploads = $request->file('receipts', []);
        $kept = $replace && $uploads ? collect() : $existing;
        if ($kept->count() + count($uploads) > 5) {
            throw ValidationException::withMessages(['receipts' => __('An order can keep up to 5 payment screenshots. Replace the current ones instead.')]);
        }
        if ($kept->isEmpty() && ! $uploads && blank($data['transaction_id'] ?? ($evidence['transaction_id'] ?? null))) {
            throw ValidationException::withMessages(['receipts' => __('Add a payment screenshot or a transaction ID.')]);
        }
        $stored = [];
        try {
            foreach ($uploads as $file) {
                $stored[] = ['path' => $file->store('commerce-receipts', 'local'), 'name' => $file->getClientOriginalName()];
            }
            $order->update([
                'payment_state' => $order->payment_state === 'unpaid' ? 'submitted' : $order->payment_state,
                'payment_evidence' => array_merge(collect($evidence)->except('receipt_path')->all(), [
                    'method' => $method,
                    'transaction_id' => $data['transaction_id'] ?? ($evidence['transaction_id'] ?? null),
                    'amount' => $data['amount'] ?? ($evidence['amount'] ?? null),
                    'note' => $data['note'] ?? ($evidence['note'] ?? null),
                    'receipts' => $kept->concat($stored)->values()->all(),
                ]),
            ]);
        } catch (\Throwable $exception) {
            foreach ($stored as $receipt) {
                Storage::disk('local')->delete($receipt['path']);
            }
            throw $exception;
        }
        if ($replace && $uploads) {
            foreach ($existing as $receipt) {
                Storage::disk('local')->delete($receipt['path']);
            }
        }
        $orders->event($order, 'payment_evidence_updated', 'Payment proof updated by staff');

        return back()->with('success', __('Payment proof updated.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function orderFormData(Workspace $workspace): array
    {
        $wholesaleEnabled = StoreFeatures::wholesaleEnabled($workspace->id);
        $retailEnabled = StoreFeatures::retailEnabled($workspace->id);
        $products = Product::query()->where('workspace_id', $workspace->id)->where('status', 'active')->where('visibility', 'published')->with(['variants.color', 'colors.swatchMedia', 'primaryMedia'])->get()
            ->when(! $retailEnabled, fn ($items) => $items->filter(fn (Product $product): bool => $product->isWholesaleEnabled())->values())
            ->map(fn ($product) => [
                'id' => $product->id, 'name' => $product->name, 'mode' => match (true) {
                    ! $wholesaleEnabled => 'retail',
                    ! $retailEnabled => 'wholesale',
                    default => $product->selling_mode,
                },
                'price' => $product->variants->where('status', 'active')->min('price'),
                'variants' => $product->variants->where('status', 'active')->map(fn ($variant) => [
                    'id' => $variant->id,
                    'name' => collect([$variant->color?->name, $variant->size])->filter()->implode(' / ') ?: $variant->sku,
                    'color_id' => $variant->color_id,
                    'size' => $variant->size ?: $variant->sku,
                    'sku' => $variant->sku,
                    'price' => $variant->price,
                    'stock' => (int) $variant->stock_quantity,
                    'weight' => $this->packs->unitWeight($variant),
                ])->values(),
                'colors' => $product->colors->map(fn ($color) => [
                    'id' => $color->id,
                    'name' => $color->name,
                    'hex_code' => $color->hex_code,
                    'swatch_image_url' => $color->swatchMedia?->isImage() ? $color->swatchMedia->url : null,
                    'stock' => (int) $product->variants->where('status', 'active')->where('color_id', $color->id)->sum('stock_quantity'),
                ]),
                'ratios' => $product->getEffectiveSizeRatios(), 'multiplier' => $product->ws_ratio_multiplier ?? 1, 'minimum' => $product->ws_main_moq ?? 1,
                'retail' => $product->isRetailEnabled(), 'image_url' => $product->primaryMedia?->isImage() ? $product->primaryMedia->url : null,
            ]);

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

    public function updatePaymentServices(StorePaymentServicesRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $data = $request->validated();
        $this->persistPaymentMethods($workspace, $data['payment_methods'], $request);

        return back()->with('success', 'Payment services saved successfully.');
    }

    public function updateSettings(StoreOrderSettingsRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $settings = StoreOrderSetting::forWorkspace($workspace->id);
        $data = $request->validated();
        foreach (['whatsapp_channel_id' => ChannelAccount::class, 'whatsapp_template_id' => MessageTemplate::class] as $field => $model) {
            if (! empty($data[$field])) {
                abort_unless($model::query()->where('workspace_id', $settings->workspace_id)->whereKey($data[$field])->exists(), 404);
            }
        }
        $methods = $data['payment_methods'] ?? null;
        unset($data['payment_methods'], $data['payment_icons'], $data['payment_qr_codes']);
        if (array_key_exists('owner_whatsapp_number', $data)) {
            try {
                $data['owner_whatsapp_number'] = filled($data['owner_whatsapp_number'])
                    ? app(ContactService::class)->normalizePhone($data['owner_whatsapp_number'])
                    : null;
            } catch (ValidationException) {
                throw ValidationException::withMessages(['owner_whatsapp_number' => 'Enter a valid international WhatsApp number, for example +8801711223344.']);
            }
        }
        if (array_key_exists('packing_slip_recipients', $data)) {
            $recipients = [];
            foreach ($data['packing_slip_recipients'] as $index => $recipient) {
                try {
                    $phone = app(ContactService::class)->normalizePhone($recipient['phone']);
                } catch (ValidationException) {
                    throw ValidationException::withMessages(["packing_slip_recipients.$index.phone" => 'Enter a valid international WhatsApp number, for example +8801711223344.']);
                }
                $recipients[$phone] = ['name' => trim($recipient['name']), 'phone' => $phone];
            }
            $data['packing_slip_recipients'] = array_values($recipients);
        }

        if ($methods !== null) {
            $this->persistPaymentMethods($workspace, $methods, $request);
            $workspace = $workspace->fresh();
        }

        $settings->update($data);
        Catalog::query()->where('workspace_id', $settings->workspace_id)->update(['currency' => $settings->currency]);
        $workspaceSettings = $workspace->settings ?? [];
        $workspaceSettings['commerce']['currency'] = $settings->currency;
        $workspace->update(['settings' => $workspaceSettings]);

        return back()->with('success', 'Order settings saved.');
    }

    /**
     * Submits the store's ready-made order update template draft to WhatsApp for approval and selects it.
     */
    public function createWhatsAppTemplate(Request $request, MessageTemplateService $templates): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $settings = StoreOrderSetting::forWorkspace($workspace->id);
        $channel = ChannelAccount::query()->where('workspace_id', $workspace->id)->where('provider', 'whatsapp')->where('status', 'connected')->find($settings->whatsapp_channel_id);
        if (! $channel) {
            return back()->withErrors(['whatsapp_template_id' => 'Select and save the WhatsApp channel for order updates first.']);
        }

        $template = app(OrderWhatsAppTemplateFallbackService::class)->ensureDraftTemplate($workspace->id);
        $submission = $templates->submit($request->user(), $template, (string) $channel->provider_account_id);
        if (! ($submission['ok'] ?? false)) {
            return back()->withErrors(['whatsapp_template_id' => 'WhatsApp did not accept the template: '.(data_get($submission, 'response.error.error_user_msg') ?: data_get($submission, 'response.error.message', 'unknown error'))]);
        }
        $settings->update(['whatsapp_template_id' => $template->id]);

        return back()->with('success', 'Template "'.$template->name.'" submitted to WhatsApp and selected. It is used automatically once WhatsApp approves it (usually within minutes, sometimes up to 24 hours).');
    }

    private function persistPaymentMethods(Workspace $workspace, array $methods, Request $request): void
    {
        $oldMethods = collect(StoreOrderSetting::paymentMethods($workspace->id))->keyBy('id');
        $images = [
            'icon_path' => ['input' => 'payment_icons', 'remove' => 'remove_icon', 'dir' => 'payment-icons', 'error' => 'The icon could not be saved. Please retry.'],
            'qr_path' => ['input' => 'payment_qr_codes', 'remove' => 'remove_qr', 'dir' => 'payment-qr', 'error' => 'The QR code could not be saved. Please retry.'],
        ];
        $obsoleteFiles = [];

        foreach ($methods as &$method) {
            foreach ($images as $key => $image) {
                $oldPath = $oldMethods->get($method['id'])[$key] ?? null;
                if ($oldPath && empty($method[$image['remove']])) {
                    $method[$key] = $oldPath;
                }
                if ($request->hasFile($image['input'].'.'.$method['id'])) {
                    $method[$key] = $request->file($image['input'].'.'.$method['id'])->store($image['dir'].'/'.$workspace->id, 'public');
                    if (! $method[$key]) {
                        throw ValidationException::withMessages([$image['input'] => $image['error']]);
                    }
                }
                if ($oldPath && ($method[$key] ?? null) !== $oldPath) {
                    $obsoleteFiles[] = $oldPath;
                }
                unset($method[$image['remove']]);
            }
        }
        unset($method);

        foreach ($oldMethods as $oldMethod) {
            if (in_array($oldMethod['id'], array_column($methods, 'id'))) {
                continue;
            }
            foreach (array_keys($images) as $key) {
                if (! empty($oldMethod[$key])) {
                    $obsoleteFiles[] = $oldMethod[$key];
                }
            }
        }

        $workspaceSettings = $workspace->settings ?? [];
        $workspaceSettings['commerce']['payment_methods'] = $methods;
        $workspace->update(['settings' => $workspaceSettings]);

        foreach ($obsoleteFiles as $path) {
            if (str_starts_with($path, 'payment-icons/'.$workspace->id.'/') || str_starts_with($path, 'payment-qr/'.$workspace->id.'/')) {
                Storage::disk('public')->delete($path);
            }
        }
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
