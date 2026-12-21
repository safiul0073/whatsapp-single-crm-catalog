<?php

namespace App\Modules\Manufacturing\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Manufacturing\Http\Requests\InquiryActionRequest;
use App\Modules\Manufacturing\Models\Costing;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\Media;
use App\Modules\Manufacturing\Models\Quotation;
use App\Modules\Manufacturing\Models\Sample;
use App\Modules\Manufacturing\Services\CostingService;
use App\Modules\Manufacturing\Services\FabricConsumptionService;
use App\Modules\Manufacturing\Services\InquiryFileService;
use App\Modules\Manufacturing\Services\InquiryOverviewService;
use App\Modules\Manufacturing\Services\InquiryService;
use App\Modules\Manufacturing\Services\ManufacturingRoleService;
use App\Modules\Manufacturing\Services\MessageService;
use App\Modules\Manufacturing\Services\PaymentService;
use App\Modules\Manufacturing\Services\QuotationService;
use App\Modules\Manufacturing\Services\SampleService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InquiryController extends Controller
{
    public function __construct(
        private WorkspaceResolver $workspaces,
        private InquiryService $inquiries,
        private InquiryFileService $files,
        private CostingService $costings,
        private QuotationService $quotations,
        private ManufacturingRoleService $roles,
        private SampleService $samples,
        private MessageService $messages,
        private InquiryOverviewService $overview,
        private PaymentService $payments,
        private FabricConsumptionService $fabric,
    ) {}

    public function index(Request $request): View
    {
        $workspace = $this->workspace($request);
        $user = $request->user();
        $status = in_array($request->query('status'), Inquiry::STATUSES, true) ? $request->query('status') : null;
        $assigned = (string) $request->query('assigned', '');
        $search = trim($request->string('search')->toString());

        $inquiries = Inquiry::query()->visibleTo($user, $workspace->id)
            ->with(['assignee:id,name,first_name,last_name', 'contact:id,name,phone', 'customer:id,verified_phone'])
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when($assigned === 'me', fn ($query) => $query->where('assigned_to', $user->id))
            ->when($assigned === 'none', fn ($query) => $query->whereNull('assigned_to'))
            ->when(ctype_digit($assigned), fn ($query) => $query->where('assigned_to', (int) $assigned))
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner->where('number', 'like', "%{$search}%")->orWhere('product_name', 'like', "%{$search}%")->orWhereHas('contact', fn ($contact) => $contact->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))))
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        return view('manufacturing::user.inquiries.index', [
            'inquiries' => $inquiries,
            'status' => $status,
            'assigned' => $assigned,
            'search' => $search,
            'merchandisers' => $user->can('manufacturing.inquiries.view_all') ? $this->roles->merchandisers($workspace) : collect(),
            'statusLabels' => collect(Inquiry::STATUSES)->mapWithKeys(fn (string $value): array => [$value => $this->inquiries->statusLabel($value)]),
        ]);
    }

    public function show(Request $request, Inquiry $inquiry): View
    {
        $workspace = $this->workspace($request);
        $this->authorizeInquiry($request, $inquiry);
        $canSeeCosting = $request->user()->can('manufacturing.costing.view');
        $inquiry->load(['fabricPlan.editor:id,name,first_name,last_name', 'files', 'events' => fn ($query) => $query->latest('id'), 'quotations' => fn ($query) => $query->orderByDesc('version'), 'assignee:id,name,first_name,last_name', 'contact', 'customer', 'productType', 'samples.media', 'samples.payments', 'order', 'payments' => fn ($query) => $query->with(['media', 'reviewer:id,name,first_name,last_name', 'sample:id,number'])->latest('id'), 'messages' => fn ($query) => $query->where('internal', false)->orderBy('id')]);
        $costing = $canSeeCosting ? $inquiry->costings()->with(['lines', 'author:id,name,first_name,last_name'])->orderByDesc('version')->get() : collect();
        $latestCosting = $costing->first();
        $fabricPlan = $this->fabric->planFor($inquiry);
        $draft = $inquiry->quotations->firstWhere('status', Quotation::DRAFT);

        return view('manufacturing::user.inquiries.show', [
            'inquiry' => $inquiry,
            'canSeeCosting' => $canSeeCosting,
            'costings' => $costing,
            'latestCosting' => $latestCosting,
            'draft' => $draft,
            'fabricPlan' => $fabricPlan,
            'fabricResult' => $this->fabric->calculate($fabricPlan, $inquiry),
            'garmentOptions' => $this->fabric->garmentOptions(),
            'fabricLine' => $canSeeCosting && ($latestCosting === null || $request->session()->has('use_fabric')) ? $this->fabric->costingLine($fabricPlan, $inquiry) : null,
            'suggestedItems' => $draft ? collect($draft->items)->map(fn (array $item): array => ['description' => $item['description'], 'quantity' => $item['quantity'], 'unit_price' => OrderMoney::decimal((int) $item['unit_price_minor'], $this->costings->precision($inquiry))])->all() : $this->quotations->suggestedItems($inquiry, $canSeeCosting ? $latestCosting : null),
            'precision' => $this->costings->precision($inquiry),
            'merchandisers' => $request->user()->can('manufacturing.inquiries.assign') ? $this->roles->merchandisers($workspace) : collect(),
            'statusLabel' => $this->inquiries->statusLabel($inquiry->status),
            'staffStatuses' => array_values(array_intersect(InquiryService::STAFF_STATUSES, InquiryService::TRANSITIONS[$inquiry->status] ?? [])),
            'steps' => $this->overview->steps(),
            'currentStep' => $this->overview->currentStep($inquiry),
            'nextStep' => $this->overview->nextStep($inquiry, $latestCosting !== null, $canSeeCosting),
            'notes' => $this->overview->parseNotes($inquiry->notes),
            'swatches' => collect($inquiry->size_breakdown)->pluck('color')->unique()->mapWithKeys(fn (?string $color): array => [(string) $color => $this->overview->swatch((string) $color)]),
            ...$this->payments->panel($inquiry),
            'staffNames' => $this->staffNames($inquiry->events->where('actor_type', 'staff')->pluck('actor_id')
                ->concat($inquiry->files->where('uploaded_by_type', 'staff')->pluck('uploaded_by_id'))),
        ]);
    }

    public function assign(InquiryActionRequest $request, Inquiry $inquiry): RedirectResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        $merchandiser = $request->filled('assigned_to') ? User::query()->findOrFail($request->integer('assigned_to')) : null;
        $this->inquiries->assign($inquiry, $merchandiser, $request->user());

        return back()->with('success', $merchandiser ? __('Inquiry assigned to :name.', ['name' => $merchandiser->name]) : __('Inquiry unassigned.'));
    }

    public function status(InquiryActionRequest $request, Inquiry $inquiry): RedirectResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        $this->inquiries->transition($inquiry, $request->validated('status'), 'staff', $request->user()->id, $request->validated('note'));

        return back()->with('success', __('Status updated.'));
    }

    public function upload(InquiryActionRequest $request, Inquiry $inquiry): RedirectResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        $count = $this->files->storeMany($inquiry, [$request->validated('kind') => $request->file('files')], 'staff', $request->user()->id);
        $this->inquiries->event($inquiry, 'staff_files_added', trans_choice(':count file added|:count files added', $count, ['count' => $count]), 'customer', 'staff', $request->user()->id);

        return back()->withFragment('files')->with('success', __('Files uploaded.'));
    }

    public function download(Request $request, Inquiry $inquiry, int $file): StreamedResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        $record = $inquiry->files()->findOrFail($file);

        return Storage::disk($record->disk)->download($record->path, $record->original_name);
    }

    public function deleteFile(InquiryActionRequest $request, Inquiry $inquiry, int $file): RedirectResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        $this->files->delete($inquiry->files()->findOrFail($file));

        return back()->withFragment('files')->with('success', __('File removed.'));
    }

    public function saveFabric(InquiryActionRequest $request, Inquiry $inquiry): RedirectResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        abort_unless($request->user()->can('manufacturing.costing.view'), 403);
        $this->fabric->save($inquiry, $request->validated(), $request->user());
        $redirect = redirect()->route('user.manufacturing.inquiries.show', $inquiry);

        return $request->boolean('use_in_costing')
            ? $redirect->withFragment('costing')->with('use_fabric', true)->with('success', __('Fabric saved and filled into the costing. Check it, then save the costing.'))
            : $redirect->withFragment('fabric')->with('success', __('Fabric plan saved.'));
    }

    public function storeCosting(InquiryActionRequest $request, Inquiry $inquiry): RedirectResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        abort_unless($request->user()->can('manufacturing.costing.view'), 403);
        $costing = $this->costings->save($inquiry, $request->validated(), $request->user());

        return redirect()->route('user.manufacturing.inquiries.show', $inquiry)->withFragment('costing')->with('success', __('Costing v:version saved.', ['version' => $costing->version]));
    }

    public function storeQuotation(InquiryActionRequest $request, Inquiry $inquiry): RedirectResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        $data = $this->withoutForeignCosting($request, $request->validated());
        $quotation = $this->quotations->saveDraft($inquiry, $data, $request->user());

        return redirect()->route('user.manufacturing.inquiries.show', $inquiry)->withFragment('quotation')->with('success', __('Quotation :number saved as a draft.', ['number' => $quotation->number]));
    }

    public function updateQuotation(InquiryActionRequest $request, Inquiry $inquiry, Quotation $quotation): RedirectResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        abort_unless($quotation->inquiry_id === $inquiry->id, 404);
        $this->quotations->saveDraft($inquiry, $this->withoutForeignCosting($request, $request->validated()), $request->user(), $quotation);

        return redirect()->route('user.manufacturing.inquiries.show', $inquiry)->withFragment('quotation')->with('success', __('Draft updated.'));
    }

    public function sendQuotation(InquiryActionRequest $request, Inquiry $inquiry, Quotation $quotation): RedirectResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        abort_unless($quotation->inquiry_id === $inquiry->id, 404);
        $this->quotations->send($quotation, $request->user());

        return redirect()->route('user.manufacturing.inquiries.show', $inquiry)->withFragment('quotation')->with('success', __('Quotation :number sent to the customer.', ['number' => $quotation->number]));
    }

    public function quotationPdf(Request $request, Inquiry $inquiry, Quotation $quotation): Response
    {
        $this->authorizeInquiry($request, $inquiry);
        abort_unless($quotation->inquiry_id === $inquiry->id, 404);

        return response($this->quotations->pdf($quotation), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$quotation->number.'.pdf"',
        ]);
    }

    public function requestSample(InquiryActionRequest $request, Inquiry $inquiry): RedirectResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        $sample = $this->samples->request($inquiry, $request->validated('notes'), 'staff', $request->user()->id);

        return redirect()->route('user.manufacturing.inquiries.show', $inquiry)->withFragment('samples')->with('success', __('Sample :number created.', ['number' => $sample->number]));
    }

    public function priceSample(InquiryActionRequest $request, Inquiry $inquiry, Sample $sample): RedirectResponse
    {
        $this->authorizeSample($request, $inquiry, $sample);
        $this->samples->price($sample, (string) $request->validated('fee'), $request->validated('staff_note'), $request->user());

        return back()->withFragment('samples')->with('success', __('Sample updated.'));
    }

    public function dispatchSample(InquiryActionRequest $request, Inquiry $inquiry, Sample $sample): RedirectResponse
    {
        $this->authorizeSample($request, $inquiry, $sample);
        $this->samples->dispatch($sample, $request->validated('courier'), $request->validated('tracking_number'), $request->file('media', []), $request->user());

        return back()->withFragment('samples')->with('success', __('Sample sent to the customer for approval.'));
    }

    public function cancelSample(InquiryActionRequest $request, Inquiry $inquiry, Sample $sample): RedirectResponse
    {
        $this->authorizeSample($request, $inquiry, $sample);
        $this->samples->cancel($sample, $request->user());

        return back()->withFragment('samples')->with('success', __('Sample cancelled.'));
    }

    public function messages(Request $request, Inquiry $inquiry): View
    {
        $this->authorizeInquiry($request, $inquiry);
        $inquiry->load(['contact', 'customer', 'messages' => fn ($query) => $query->with('media')->orderBy('id')]);
        $this->messages->markRead($inquiry, 'staff');

        return view('manufacturing::user.inquiries.messages', [
            'inquiry' => $inquiry,
            'statusLabel' => $this->inquiries->statusLabel($inquiry->status),
            'staffNames' => $this->staffNames($inquiry->messages->where('sender_type', 'staff')->pluck('sender_id')),
        ]);
    }

    public function postMessage(InquiryActionRequest $request, Inquiry $inquiry): RedirectResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        $this->messages->post($inquiry, 'staff', $request->user()->id, $request->validated('body'), $request->file('attachments', []), $request->boolean('internal'));

        return redirect()->route('user.manufacturing.inquiries.messages.index', $inquiry)->with('success', $request->boolean('internal') ? __('Internal note added.') : __('Message sent.'));
    }

    public function media(Request $request, Inquiry $inquiry, int $media): StreamedResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        $record = Media::query()->where('inquiry_id', $inquiry->id)->findOrFail($media);

        return Storage::disk($record->disk)->download($record->path, $record->original_name);
    }

    /**
     * @param  Collection<int, int|null>  $ids
     * @return Collection<int, string>
     */
    private function staffNames(Collection $ids): Collection
    {
        return User::query()->whereIn('id', $ids->filter()->unique())->get()->mapWithKeys(fn (User $user): array => [$user->id => $user->name]);
    }

    private function authorizeSample(Request $request, Inquiry $inquiry, Sample $sample): void
    {
        $this->authorizeInquiry($request, $inquiry);
        abort_unless($sample->inquiry_id === $inquiry->id, 404);
    }

    /**
     * A member without costing access cannot link a quotation to a costing.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withoutForeignCosting(Request $request, array $data): array
    {
        if (! $request->user()->can('manufacturing.costing.view')) {
            unset($data['costing_id']);
        }

        return $data;
    }

    private function authorizeInquiry(Request $request, Inquiry $inquiry): void
    {
        $workspace = $this->workspace($request);
        abort_unless(Inquiry::query()->visibleTo($request->user(), $workspace->id)->whereKey($inquiry->id)->exists(), 404);
    }

    private function workspace(Request $request): Workspace
    {
        $workspace = $this->workspaces->current($request->user());
        abort_unless($workspace, 404);

        return $workspace;
    }
}
