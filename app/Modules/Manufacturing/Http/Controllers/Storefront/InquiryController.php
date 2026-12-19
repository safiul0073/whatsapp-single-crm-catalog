<?php

namespace App\Modules\Manufacturing\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Manufacturing\Http\Requests\StorefrontInquiryRequest;
use App\Modules\Manufacturing\Models\GalleryItem;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\InquiryFile;
use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\Manufacturing\Models\Media;
use App\Modules\Manufacturing\Models\ProductionStage;
use App\Modules\Manufacturing\Models\ProductType;
use App\Modules\Manufacturing\Models\Quotation;
use App\Modules\Manufacturing\Services\InquiryFileService;
use App\Modules\Manufacturing\Services\InquiryPresenter;
use App\Modules\Manufacturing\Services\InquiryService;
use App\Modules\Manufacturing\Services\ManufacturingOrderService;
use App\Modules\Manufacturing\Services\MediaService;
use App\Modules\Manufacturing\Services\MessageService;
use App\Modules\Manufacturing\Services\PaymentService;
use App\Modules\Manufacturing\Services\QuotationService;
use App\Modules\Manufacturing\Services\SampleService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Customer side of custom manufacturing. Every payload goes through InquiryPresenter.
 */
class InquiryController extends Controller
{
    public function __construct(
        private InquiryService $inquiries,
        private InquiryFileService $files,
        private QuotationService $quotations,
        private InquiryPresenter $presenter,
        private SampleService $samples,
        private PaymentService $payments,
        private MessageService $messages,
        private ManufacturingOrderService $orders,
        private MediaService $media,
    ) {}

    public function config(Request $request): JsonResponse
    {
        $workspace = $request->attributes->get('store_workspace');
        abort_unless($workspace instanceof Workspace && $this->inquiries->enabled($workspace->id), 404);
        $settings = ManufacturingSetting::forWorkspace($workspace->id);

        return response()->json(['data' => [
            'min_qty' => (int) $settings->default_min_qty,
            'currency' => StoreOrderSetting::catalogCurrency($workspace->id),
            'options' => $settings->resolvedOptions(),
            'file_kinds' => InquiryFile::KINDS,
            'file_extensions' => InquiryFileService::EXTENSIONS,
            'max_file_mb' => (int) (InquiryFileService::MAX_KILOBYTES / 1024),
            'max_files' => InquiryFileService::MAX_FILES,
            'product_types' => ProductType::query()->where('workspace_id', $workspace->id)->where('active', true)->orderBy('position')->orderBy('id')->get()
                ->map(fn (ProductType $type): array => [
                    'id' => $type->id,
                    'name' => $type->name,
                    'description' => $type->description,
                    'image' => $type->image,
                    'min_qty' => (int) $type->min_qty,
                    'fabrics' => array_values((array) $type->fabrics),
                    'gsm_options' => array_values(array_map('intval', (array) $type->gsm_options)),
                ])->values()->all(),
            'has_factory_profile' => $settings->hasProfile(),
            'gallery_count' => $this->galleryQuery($workspace->id)->count(),
        ]]);
    }

    public function factory(Request $request): JsonResponse
    {
        $workspace = $this->enabledWorkspace($request);
        $settings = ManufacturingSetting::forWorkspace($workspace->id);
        $query = $this->galleryQuery($workspace->id);

        return response()->json(['data' => [
            'profile' => collect($settings->resolvedProfile())->except('cover_media_id')
                ->map(fn (mixed $value, string $key): mixed => $key === 'leaders' ? array_map(fn (array $leader): array => Arr::except($leader, 'media_id'), $value) : $value)->all(),
            'min_qty' => (int) $settings->default_min_qty,
            'product_types' => ProductType::query()->where('workspace_id', $workspace->id)->where('active', true)->orderBy('position')->orderBy('id')->get()
                ->map(fn (ProductType $type): array => ['id' => $type->id, 'name' => $type->name, 'description' => $type->description, 'image' => $type->image, 'min_qty' => (int) $type->min_qty])
                ->values()->all(),
            'gallery_count' => (clone $query)->count(),
            'gallery' => $query->limit(8)->get()->map(fn (GalleryItem $item): array => $item->toStorefront())->values()->all(),
        ]]);
    }

    public function gallery(Request $request): JsonResponse
    {
        $workspace = $this->enabledWorkspace($request);
        $category = in_array($request->query('category'), GalleryItem::CATEGORIES, true) ? $request->query('category') : null;
        $base = $this->galleryQuery($workspace->id);
        $kind = in_array($request->query('kind'), ['image', 'video'], true) ? $request->query('kind') : null;
        $ofKind = fn (Builder $query, string $type): Builder => $query->whereHas('media', fn (Builder $media) => $media->where('type', $type));
        $page = (clone $base)->when($category, fn (Builder $query) => $query->where('category', $category))
            ->when($kind, fn (Builder $query) => $ofKind($query, $kind))->paginate(24);

        return response()->json([
            'data' => collect($page->items())->map(fn (GalleryItem $item): array => $item->toStorefront())->values()->all(),
            'categories' => (clone $base)->reorder()->distinct()->pluck('category')->sort()->values()->all(),
            'kinds' => ['image' => $ofKind(clone $base, 'image')->count(), 'video' => $ofKind(clone $base, 'video')->count()],
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    private function enabledWorkspace(Request $request): Workspace
    {
        $workspace = $request->attributes->get('store_workspace');
        abort_unless($workspace instanceof Workspace && $this->inquiries->enabled($workspace->id), 404);

        return $workspace;
    }

    /**
     * Active gallery items whose library file still exists, in display order.
     */
    private function galleryQuery(int $workspaceId): Builder
    {
        return GalleryItem::query()->where('workspace_id', $workspaceId)->where('active', true)
            ->whereHas('media', fn (Builder $query) => $query->whereIn('type', ['image', 'video']))
            ->with(['media', 'productType'])->orderBy('position')->orderBy('id');
    }

    public function index(StorefrontInquiryRequest $request): JsonResponse
    {
        $page = $this->own($this->customer($request))->with('quotations')->latest('id')->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (Inquiry $inquiry): array => $this->presenter->summary($inquiry))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function store(StorefrontInquiryRequest $request): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key');
        abort_unless(Str::isUuid($key), 422, 'Idempotency-Key must be a UUID.');
        $inquiry = $this->inquiries->create($this->customer($request), $request->safe()->except('files'), $this->uploadedFiles($request), $key);

        return response()->json(['data' => $this->presenter->detail($this->load($inquiry))], $inquiry->wasRecentlyCreated ? 201 : 200);
    }

    public function show(StorefrontInquiryRequest $request, string $number): JsonResponse
    {
        return response()->json(['data' => $this->presenter->detail($this->load($this->find($request, $number)))]);
    }

    public function upload(StorefrontInquiryRequest $request, string $number): JsonResponse
    {
        $inquiry = $this->find($request, $number);
        abort_unless($inquiry->isOpen(), 422, __('This inquiry is closed.'));
        $customer = $this->customer($request);
        $count = $this->files->storeMany($inquiry, $this->uploadedFiles($request), 'customer', $customer->id);
        $this->inquiries->event($inquiry, 'customer_files_added', trans_choice(':count file added|:count files added', $count, ['count' => $count]), 'customer', 'customer', $customer->id);

        return response()->json(['data' => $this->presenter->detail($this->load($inquiry))]);
    }

    public function download(StorefrontInquiryRequest $request, string $number, int $file): StreamedResponse
    {
        $record = $this->find($request, $number)->files()->findOrFail($file);

        return Storage::disk($record->disk)->download($record->path, $record->original_name);
    }

    public function cancel(StorefrontInquiryRequest $request, string $number): JsonResponse
    {
        $inquiry = $this->find($request, $number);
        abort_unless(in_array($inquiry->status, [Inquiry::SUBMITTED, Inquiry::UNDER_REVIEW], true), 422, __('This inquiry can no longer be cancelled.'));
        $this->inquiries->transition($inquiry, Inquiry::CANCELLED, 'customer', $this->customer($request)->id);

        return response()->json(['data' => $this->presenter->detail($this->load($inquiry))]);
    }

    public function respond(StorefrontInquiryRequest $request, string $number, int $quotation): JsonResponse
    {
        $inquiry = $this->find($request, $number);
        $record = $inquiry->quotations()->whereKey($quotation)->firstOrFail();
        $this->quotations->respond($record, $this->customer($request), $request->validated('response'), $request->validated('note'));

        return response()->json(['data' => $this->presenter->detail($this->load($inquiry->refresh()))]);
    }

    public function quotationPdf(StorefrontInquiryRequest $request, string $number, int $quotation): Response
    {
        $record = $this->find($request, $number)->quotations()->whereKey($quotation)->where('status', '!=', Quotation::DRAFT)->firstOrFail();

        return response($this->quotations->pdf($record), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$record->number.'.pdf"',
        ]);
    }

    public function requestSample(StorefrontInquiryRequest $request, string $number): JsonResponse
    {
        $inquiry = $this->find($request, $number);
        abort_if($inquiry->order && $inquiry->order->status !== ManufacturingOrder::AWAITING_ADVANCE, 422, __('Production has already started.'));
        $this->samples->request($inquiry, $request->validated('notes'), 'customer', $this->customer($request)->id);

        return response()->json(['data' => $this->presenter->detail($this->load($inquiry))], 201);
    }

    public function respondSample(StorefrontInquiryRequest $request, string $number, int $sample): JsonResponse
    {
        $inquiry = $this->find($request, $number);
        $record = $inquiry->samples()->whereKey($sample)->firstOrFail();
        $this->samples->respond($record, $request->validated('decision'), $request->validated('feedback'), $this->customer($request)->id);

        return response()->json(['data' => $this->presenter->detail($this->load($inquiry))]);
    }

    public function submitPayment(StorefrontInquiryRequest $request, string $number): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key');
        abort_unless(Str::isUuid($key), 422, 'Idempotency-Key must be a UUID.');
        $inquiry = $this->find($request, $number);
        $payment = $this->payments->submit($inquiry, $request->safe()->except('proof'), $request->file('proof'), $key, 'customer', $this->customer($request)->id);

        return response()->json(['data' => $this->presenter->detail($this->load($inquiry->refresh()))], $payment->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * The conversation, oldest first. Pass ?after=<id> to poll for new messages only.
     */
    public function messages(StorefrontInquiryRequest $request, string $number): JsonResponse
    {
        $inquiry = $this->find($request, $number);
        $this->messages->markRead($inquiry, 'customer');
        $messages = $inquiry->messages()->where('internal', false)->with('media')
            ->when($request->integer('after') > 0, fn ($query) => $query->where('id', '>', $request->integer('after')))
            ->orderBy('id')->limit(200)->get();

        return response()->json(['data' => $messages->map(fn ($message): array => $this->messages->present($message))->values()]);
    }

    public function postMessage(StorefrontInquiryRequest $request, string $number): JsonResponse
    {
        $inquiry = $this->find($request, $number);
        $message = $this->messages->post($inquiry, 'customer', $this->customer($request)->id, $request->validated('body'), $request->file('attachments', []));

        return response()->json(['data' => $this->messages->present($message)], 201);
    }

    public function uploadPo(StorefrontInquiryRequest $request, string $number): JsonResponse
    {
        $inquiry = $this->find($request, $number);
        abort_unless($inquiry->order, 404);
        $this->orders->uploadCustomerPo($inquiry->order, $request->validated('po_number'), $request->file('file'), $this->customer($request));

        return response()->json(['data' => $this->presenter->detail($this->load($inquiry))]);
    }

    public function document(StorefrontInquiryRequest $request, string $number, string $type): Response
    {
        $order = $this->find($request, $number)->order;
        abort_unless($order && in_array($type, ['proforma', 'purchase-order'], true), 404);
        $name = $type === 'proforma' ? $order->proforma_number : $order->po_number;
        $content = $type === 'proforma' ? $this->orders->proformaPdf($order) : $this->orders->purchaseOrderPdf($order);

        return response($content, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$name.'.pdf"']);
    }

    /**
     * Customer-visible media only: hidden stages and internal notes never resolve.
     */
    public function media(StorefrontInquiryRequest $request, string $number, int $media): StreamedResponse
    {
        $inquiry = $this->find($request, $number);
        $record = Media::query()->where('inquiry_id', $inquiry->id)->where('customer_visible', true)->findOrFail($media);
        if ($record->owner_type === 'stage') {
            abort_unless(ProductionStage::query()->whereKey($record->owner_id)->where('customer_visible', true)->exists(), 404);
        }
        if ($record->owner_type === 'message') {
            abort_unless($inquiry->messages()->whereKey($record->owner_id)->where('internal', false)->exists(), 404);
        }

        return Storage::disk($record->disk)->download($record->path, $record->original_name);
    }

    private function customer(Request $request): Customer
    {
        $customer = $request->attributes->get('store_customer');
        abort_unless($customer instanceof Customer && $this->inquiries->enabled((int) $customer->workspace_id), 404);

        return $customer;
    }

    private function own(Customer $customer): Builder
    {
        return Inquiry::query()->where('workspace_id', $customer->workspace_id)->where('customer_id', $customer->id);
    }

    private function find(Request $request, string $number): Inquiry
    {
        return $this->own($this->customer($request))->where('number', $number)->firstOrFail();
    }

    private function load(Inquiry $inquiry): Inquiry
    {
        return $inquiry->load(['files', 'events', 'quotations', 'samples.media', 'order.stages.media', 'order.shipments.media', 'payments', 'messages']);
    }

    /**
     * @return array<string, list<UploadedFile>>
     */
    private function uploadedFiles(Request $request): array
    {
        $grouped = [];
        foreach (InquiryFile::KINDS as $kind) {
            $files = array_values(array_filter((array) $request->file("files.{$kind}", [])));
            if ($files !== []) {
                $grouped[$kind] = $files;
            }
        }

        return $grouped;
    }
}
