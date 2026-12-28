<?php

namespace App\Modules\Manufacturing\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Manufacturing\Http\Controllers\User\DashboardController;
use App\Modules\Manufacturing\Http\Controllers\User\InquiryController;
use App\Modules\Manufacturing\Models\Costing;
use App\Modules\Manufacturing\Models\CostingLine;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\InquiryEvent;
use App\Modules\Manufacturing\Models\InquiryFile;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\Manufacturing\Models\Message;
use App\Modules\Manufacturing\Models\Payment;
use App\Modules\Manufacturing\Models\Quotation;
use App\Modules\Manufacturing\Models\Sample;
use App\Modules\Manufacturing\Services\FabricConsumptionService;
use App\Modules\Manufacturing\Services\OwnerManufacturingPresenter;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OwnerInquiryController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(private OwnerManufacturingPresenter $present, private FabricConsumptionService $fabric) {}

    public function dashboard(): JsonResponse
    {
        $page = $this->panelData([DashboardController::class, '__invoke']);

        return response()->json(['data' => [
            'enabled' => $page['enabled'],
            'sees_all' => $page['seesAll'],
            'counts' => $page['kpis'],
            'mine' => $page['mine']->map($this->present->inquiryRow(...))->values(),
            'recent' => $page['recent']->map($this->present->inquiryRow(...))->values(),
            'workload' => $page['workload']->values(),
        ]]);
    }

    public function index(): JsonResponse
    {
        $page = $this->panelData([InquiryController::class, 'index']);

        return $this->page($page['inquiries'], $this->present->inquiryRow(...), [
            'statuses' => $page['statusLabels'],
            'people' => $page['merchandisers']->map(fn (User $person): array => ['id' => $person->id, 'name' => $person->name])->values(),
        ]);
    }

    public function show(Request $request, Inquiry $inquiry): JsonResponse
    {
        $page = $this->panelData([InquiryController::class, 'show'], ['inquiry' => $inquiry]);
        $precision = $page['precision'];
        $showCosting = $page['canSeeCosting'];
        $settings = ManufacturingSetting::forWorkspace($inquiry->workspace_id);

        return response()->json(['data' => [
            ...$this->present->inquiryRow($inquiry),
            ...$inquiry->only(['fabric', 'gsm', 'currency', 'delivery_destination', 'contact_id']),
            'email' => $inquiry->contact?->email,
            'type' => $inquiry->productType?->name,
            'sizes' => collect($inquiry->size_breakdown)->map(fn (array $row): array => ['color' => (string) ($row['color'] ?? ''), 'size' => (string) ($row['size'] ?? ''), 'qty' => (int) ($row['qty'] ?? 0)])->values(),
            'swatches' => (object) $page['swatches']->all(),
            'customization' => collect($inquiry->customization)->map(fn (array $row): array => collect($row)->only(['type', 'placement', 'note', 'notes'])->filter(fn ($value): bool => is_scalar($value))->all())->values(),
            'target_price' => $this->present->money($inquiry->target_price_minor, $precision),
            'notes' => $page['notes'],
            'steps' => $page['steps'],
            'current_step' => $page['currentStep'],
            'next' => $this->nextStep($page['nextStep']),
            'moves' => array_map(fn (string $status): array => ['value' => $status, 'label' => __(ucfirst(str_replace('_', ' ', $status)))], $page['staffStatuses']),
            'is_open' => $inquiry->isOpen(),
            'people' => $page['merchandisers']->map(fn (User $person): array => ['id' => $person->id, 'name' => $person->name])->values(),
            'files' => $inquiry->files->map(fn (InquiryFile $file): array => $this->present->file($file, $page['staffNames']))->values(),
            'events' => $inquiry->events->map(fn (InquiryEvent $event): array => $this->present->event($event, $page['staffNames']))->values(),
            'fabric_plan' => $this->present->fabric($page['fabricPlan'], $page['fabricResult'], $precision, $showCosting),
            'garments' => collect($page['garmentOptions'])->map(fn (array $garment, string $key): array => ['value' => $key, ...$garment])->values(),
            'fabric_line' => $showCosting && $page['fabricPlan']->exists ? $this->fabric->costingLine($page['fabricPlan'], $inquiry) : null,
            'costings' => $page['costings']->map(fn (Costing $costing): array => $this->present->costing($costing, $precision))->values(),
            'cost_categories' => $showCosting ? CostingLine::CATEGORIES : [],
            'default_margin' => $showCosting ? $this->present->number($settings->default_margin_percent) : null,
            'quotations' => $inquiry->quotations->map(fn (Quotation $quotation): array => $this->present->quotation($quotation, $precision, $showCosting))->values(),
            'suggested_items' => $page['suggestedItems'],
            'valid_days' => (int) $settings->quotation_valid_days,
            'samples' => $inquiry->samples->map(fn (Sample $sample): array => $this->present->sample($sample, $precision))->values(),
            'can_request_sample' => ! in_array($inquiry->status, [Inquiry::CANCELLED, Inquiry::REJECTED], true) && ! $inquiry->samples->whereIn('status', Sample::OPEN_STATUSES)->isNotEmpty(),
            'payments' => $inquiry->payments->map(fn (Payment $payment): array => $this->present->payment($payment, $precision))->values(),
            'payment_panel' => $this->present->paymentPanel($page, $precision),
            'order' => $inquiry->order ? [...$inquiry->order->only(['id', 'number', 'status']), 'status_label' => $inquiry->order->statusLabel()] : null,
            'unread_messages' => $inquiry->messages->where('sender_type', 'customer')->whereNull('read_at')->count(),
            'can' => $this->present->abilities($request->user()),
        ]]);
    }

    public function messages(Request $request, Inquiry $inquiry): JsonResponse
    {
        $page = $this->panelData([InquiryController::class, 'messages'], ['inquiry' => $inquiry]);

        return response()->json(['data' => [
            ...$this->present->inquiryRow($inquiry),
            'messages' => $inquiry->messages->map(fn (Message $message): array => $this->present->message($message, $page['staffNames']))->values(),
            'can_reply' => $request->user()->can('manufacturing.messages.reply'),
        ]]);
    }

    /**
     * The panel links the next step to one of its own pages; here it names the part of the page to open.
     *
     * @param  array<string, string|null>  $step
     * @return array<string, string|null>
     */
    private function nextStep(array $step): array
    {
        $href = (string) $step['href'];

        return [
            ...collect($step)->only(['tone', 'title', 'text', 'label'])->all(),
            'to' => match (true) {
                $href === '' => null,
                str_starts_with($href, '#') => substr($href, 1),
                str_contains($href, '/messages') => 'messages',
                default => 'order',
            },
        ];
    }
}
