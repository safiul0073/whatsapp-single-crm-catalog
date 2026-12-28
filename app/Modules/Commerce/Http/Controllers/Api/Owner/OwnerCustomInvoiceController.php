<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\Api\PreviewCustomInvoiceRequest;
use App\Modules\Commerce\Http\Requests\RejectInvoiceRequestRequest;
use App\Modules\Commerce\Http\Requests\SaveCustomInvoiceRequest;
use App\Modules\Commerce\Http\Requests\TransitionCustomInvoiceRequest;
use App\Modules\Commerce\Models\CustomInvoice;
use App\Modules\Commerce\Models\CustomInvoiceItem;
use App\Modules\Commerce\Models\InvoiceRequest;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\CustomInvoiceService;
use App\Modules\Commerce\Services\OrderInvoiceWhatsAppService;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Services\InvoiceService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/** Custom invoices of the owner web app, and the requests customers send for one. */
class OwnerCustomInvoiceController extends Controller
{
    public function __construct(protected WorkspaceResolver $workspaces, protected CustomInvoiceService $service) {}

    public function index(Request $request): JsonResponse
    {
        $storeId = $this->storeId($request);
        $status = in_array($request->query('status'), CustomInvoice::STATUSES, true) ? $request->query('status') : null;
        $search = mb_substr(trim($request->string('search')->toString()), 0, 100);
        $invoices = CustomInvoice::query()->where('workspace_id', $storeId)
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner->where('number', 'like', "%{$search}%")->orWhere('bill_to_name', 'like', "%{$search}%")->orWhere('bill_to_phone', 'like', "%{$search}%")))
            ->withCount('items')->latest('id')->paginate(25);
        $counts = CustomInvoice::query()->where('workspace_id', $storeId)->selectRaw('status, COUNT(*) as invoices')->groupBy('status')->pluck('invoices', 'status');

        return response()->json([
            'data' => $invoices->getCollection()->map(fn (CustomInvoice $invoice): array => $this->row($invoice) + ['lines' => (int) $invoice->items_count])->all(),
            'requests' => InvoiceRequest::query()->where('workspace_id', $storeId)->where('status', InvoiceRequest::PENDING)->with('customer.contact')->latest('id')->limit(50)->get()
                ->map(fn (InvoiceRequest $item): array => $this->requestRow($item))->all(),
            'meta' => [
                'page' => $invoices->currentPage(), 'pages' => $invoices->lastPage(), 'from' => $invoices->firstItem(), 'to' => $invoices->lastItem(), 'total' => $invoices->total(),
                'counts' => collect(CustomInvoice::STATUSES)->mapWithKeys(fn (string $name): array => [$name => (int) ($counts[$name] ?? 0)])->all(),
            ],
        ]);
    }

    public function show(string $workspace, CustomInvoice $customInvoice): JsonResponse
    {
        return response()->json(['data' => $this->detail($customInvoice)]);
    }

    /** What a new invoice starts with. Answering a customer's request fills in their products. */
    public function create(Request $request): JsonResponse
    {
        $storeId = $this->storeId($request);
        $asked = $request->filled('request')
            ? InvoiceRequest::query()->where('workspace_id', $storeId)->where('status', InvoiceRequest::PENDING)->findOrFail($request->integer('request'))
            : null;

        return $this->form($storeId, null, $asked ? $this->service->draftFromRequest($asked) : [], $asked);
    }

    public function edit(Request $request, string $workspace, CustomInvoice $customInvoice): JsonResponse
    {
        if (! $customInvoice->isDraft()) {
            throw ValidationException::withMessages(['status' => __('Only draft invoices can be edited.')]);
        }
        $customInvoice->load(['items', 'request']);

        return $this->form($this->storeId($request), $customInvoice, [
            ...$customInvoice->only(['customer_id', 'bill_to_name', 'bill_to_phone', 'bill_to_email', 'bill_to_address', 'discount_amount', 'tax_amount', 'shipping_amount', 'notes']),
            'due_date' => $customInvoice->due_date?->toDateString(),
            'items' => $customInvoice->items->map->only(['product_id', 'variant_id', 'name', 'description', 'quantity', 'unit_price'])->all(),
        ], $customInvoice->request);
    }

    /** Products to put on a line, with the price each option sells for. */
    public function products(Request $request): JsonResponse
    {
        $storeId = $this->storeId($request);
        $search = mb_substr(trim($request->string('q')->toString()), 0, 100);
        $precision = $this->precision(StoreOrderSetting::catalogCurrency($storeId));
        $products = Product::query()->where('workspace_id', $storeId)->where('status', 'active')
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%")))
            ->with(['variants', 'primaryMedia'])->orderBy('name')->limit(30)->get();

        return response()->json(['data' => $products->map(fn (Product $product): array => [
            'id' => $product->id,
            'name' => $product->name,
            'image_url' => $product->primaryMedia?->isImage() ? $product->primaryMedia->url : null,
            'price' => $this->money($product->single_piece_price ?? $product->variants->first()?->price, $precision),
            'variants' => $product->variants->map(fn (ProductVariant $variant): array => [
                'id' => $variant->id,
                'label' => collect($variant->attributes ?? [])->filter(fn (mixed $value): bool => is_scalar($value) && $value !== '')->implode(' / ') ?: $variant->sku,
                'price' => $this->money($variant->price, $precision),
            ])->all(),
        ])->all()]);
    }

    public function preview(PreviewCustomInvoiceRequest $request): JsonResponse
    {
        $store = $this->workspaces->current($request->user());
        $invoice = $request->filled('invoice_id') ? CustomInvoice::query()->where('workspace_id', $store->id)->findOrFail($request->integer('invoice_id')) : null;
        $data = $request->validated();
        $data['items'] = array_map(fn (array $item): array => [...$item, 'name' => '—', 'unit_price' => $item['unit_price'] ?? 0], $data['items']);
        $figures = $this->service->figures($store, $data, $invoice);

        return response()->json(['data' => $figures['amounts'] + ['lines' => $figures['lines']->map(fn (array $line): string => OrderMoney::decimal($line['line_minor'], $figures['precision']))->all()]]);
    }

    public function store(SaveCustomInvoiceRequest $request): JsonResponse
    {
        $invoice = $this->service->save($this->workspaces->current($request->user()), $request->validated());

        return response()->json([
            'message' => $invoice->isDraft() ? __('Invoice :number saved as a draft.', ['number' => $invoice->number]) : __('Invoice :number issued.', ['number' => $invoice->number]),
            'data' => ['id' => $invoice->id],
        ], 201);
    }

    public function update(SaveCustomInvoiceRequest $request, string $workspace, CustomInvoice $customInvoice): JsonResponse
    {
        $invoice = $this->service->save($this->workspaces->current($request->user()), $request->validated(), $customInvoice);

        return response()->json([
            'message' => $invoice->isDraft() ? __('Invoice updated.') : __('Invoice :number issued.', ['number' => $invoice->number]),
            'data' => ['id' => $invoice->id],
        ]);
    }

    public function transition(TransitionCustomInvoiceRequest $request, string $workspace, CustomInvoice $customInvoice): JsonResponse
    {
        $this->service->transition($customInvoice, $request->validated('status'));

        return $this->saved($customInvoice, match ($customInvoice->status) {
            CustomInvoice::PAID => __('Invoice marked as paid.'),
            CustomInvoice::CANCELLED => __('Invoice cancelled.'),
            default => __('Invoice is now waiting for payment.'),
        });
    }

    /** Issues a draft first, because the customer opens the invoice through its link. */
    public function send(string $workspace, CustomInvoice $customInvoice, OrderInvoiceWhatsAppService $whatsapp): JsonResponse
    {
        if ($customInvoice->status === CustomInvoice::CANCELLED) {
            throw ValidationException::withMessages(['status' => __('A cancelled invoice cannot be sent.')]);
        }
        if ($customInvoice->isDraft()) {
            $this->service->transition($customInvoice, CustomInvoice::SENT);
        }
        $result = $whatsapp->sendCustom($customInvoice);

        return $this->saved($customInvoice, $result['message'], ['sent' => $result['status'] === OrderInvoiceWhatsAppService::SENT]);
    }

    public function newLink(string $workspace, CustomInvoice $customInvoice): JsonResponse
    {
        $this->service->regenerateToken($customInvoice);

        return $this->saved($customInvoice, __('A new invoice link was created. The old link no longer works.'));
    }

    public function pdf(Request $request, string $workspace, CustomInvoice $customInvoice, InvoiceService $invoices): Response
    {
        return response($invoices->customPdf($customInvoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="'.$customInvoice->number.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroy(string $workspace, CustomInvoice $customInvoice): JsonResponse
    {
        $this->service->deleteDraft($customInvoice);

        return response()->json(['message' => __('Draft deleted.'), 'data' => null]);
    }

    public function rejectRequest(RejectInvoiceRequestRequest $request, string $workspace, InvoiceRequest $invoiceRequest): JsonResponse
    {
        $this->service->rejectRequest($invoiceRequest, $request->validated('owner_note'));

        return response()->json(['message' => __('Request declined.'), 'data' => null]);
    }

    /** @param  array<string, mixed>  $draft */
    protected function form(int $storeId, ?CustomInvoice $invoice, array $draft, ?InvoiceRequest $asked): JsonResponse
    {
        $currency = $invoice?->currency ?? StoreOrderSetting::catalogCurrency($storeId);
        $precision = $this->precision($currency);
        $customer = ! empty($draft['customer_id']) ? Customer::query()->with('contact')->where('workspace_id', $storeId)->find($draft['customer_id']) : null;
        $optional = fn (string $field): ?string => (float) ($draft[$field] ?? 0) > 0 ? $this->money($draft[$field], $precision) : null;

        return response()->json(['data' => [
            'id' => $invoice?->id,
            'number' => $invoice?->number,
            'currency' => $currency,
            'precision' => $precision,
            'customer' => $customer ? $this->customer($customer) : null,
            'request' => $asked ? $this->requestRow($asked->loadMissing('customer.contact')) : null,
            'values' => [
                'bill_to_name' => $draft['bill_to_name'] ?? null,
                'bill_to_phone' => $draft['bill_to_phone'] ?? null,
                'bill_to_email' => $draft['bill_to_email'] ?? null,
                'bill_to_address' => $draft['bill_to_address'] ?? null,
                'discount_amount' => $optional('discount_amount'),
                'tax_amount' => $optional('tax_amount'),
                'shipping_amount' => $optional('shipping_amount'),
                'notes' => $draft['notes'] ?? null,
                'due_date' => $draft['due_date'] ?? null,
                'items' => array_map(fn (array $item): array => [...$item, 'unit_price' => $this->money($item['unit_price'], $precision)], array_values($draft['items'] ?? [])),
            ],
        ]]);
    }

    /** @return array<string, mixed> */
    protected function row(CustomInvoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'status' => $invoice->status,
            'bill_to_name' => $invoice->bill_to_name,
            'bill_to_phone' => $invoice->bill_to_phone,
            'currency' => $invoice->currency,
            'total' => $this->money($invoice->total, $invoice->moneyPrecision()),
            'due_date' => $invoice->due_date?->toDateString(),
            'created_at' => $invoice->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    protected function detail(CustomInvoice $invoice): array
    {
        $invoice->load(['items', 'customer.contact', 'request']);
        $precision = $invoice->moneyPrecision();

        return $this->row($invoice) + [
            'bill_to_email' => $invoice->bill_to_email,
            'bill_to_address' => $invoice->bill_to_address,
            'customer' => $invoice->customer ? $this->customer($invoice->customer) : null,
            'request_message' => $invoice->request?->message,
            'subtotal' => $this->money($invoice->subtotal, $precision),
            'discount' => $this->money($invoice->discount_amount ?? 0, $precision),
            'tax' => $this->money($invoice->tax_amount ?? 0, $precision),
            'shipping' => $this->money($invoice->shipping_amount ?? 0, $precision),
            'notes' => $invoice->notes,
            'issued_at' => $invoice->issued_at?->toIso8601String(),
            'sent_at' => $invoice->sent_at?->toIso8601String(),
            'paid_at' => $invoice->paid_at?->toIso8601String(),
            'cancelled_at' => $invoice->cancelled_at?->toIso8601String(),
            'url' => $invoice->isDraft() ? null : $invoice->publicUrl(),
            'items' => $invoice->items->map(fn (CustomInvoiceItem $item): array => [
                'id' => $item->id,
                'name' => $item->name,
                'description' => $item->description,
                'quantity' => (int) $item->quantity,
                'unit_price' => $this->money($item->unit_price, $precision),
                'total' => $this->money($item->line_total, $precision),
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    protected function requestRow(InvoiceRequest $request): array
    {
        return [
            'id' => $request->id,
            'customer' => $request->customer ? $this->customer($request->customer) : null,
            'message' => $request->message,
            'items' => array_map(fn (array $item): array => ['name' => (string) ($item['name'] ?? ''), 'quantity' => (int) ($item['quantity'] ?? 1), 'note' => $item['note'] ?? null], array_values($request->items ?? [])),
            'created_at' => $request->created_at?->toIso8601String(),
        ];
    }

    /** @return array{id: int, name: string, phone: ?string, email: ?string} */
    protected function customer(Customer $customer): array
    {
        $phone = $customer->contact?->phone ?? $customer->verified_phone;

        return ['id' => $customer->id, 'name' => (string) ($customer->contact?->name ?? $phone), 'phone' => $phone, 'email' => $customer->contact?->email];
    }

    protected function money(mixed $amount, int $precision): ?string
    {
        return $amount === null ? null : OrderMoney::decimal(OrderMoney::minor((string) $amount, $precision), $precision);
    }

    protected function precision(string $currency): int
    {
        return (new StoreOrderSetting(['currency' => $currency]))->precision();
    }

    protected function storeId(Request $request): int
    {
        return (int) $request->attributes->get('mobile_workspace_id');
    }

    /** @param  array<string, mixed>  $extra */
    protected function saved(CustomInvoice $invoice, string $message, array $extra = []): JsonResponse
    {
        return response()->json(['message' => $message, 'data' => $this->detail($invoice->refresh())] + $extra);
    }
}
