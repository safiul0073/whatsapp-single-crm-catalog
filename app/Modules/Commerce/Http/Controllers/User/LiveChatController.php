<?php

namespace App\Modules\Commerce\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Commerce\Http\Requests\LiveChatCategoryRequest;
use App\Modules\Commerce\Http\Requests\LiveChatContactRequest;
use App\Modules\Commerce\Http\Requests\LiveChatEmailRequest;
use App\Modules\Commerce\Http\Requests\LiveChatInboxRequest;
use App\Modules\Commerce\Http\Requests\LiveChatOfferTemplateRequest;
use App\Modules\Commerce\Http\Requests\LiveChatProductsRequest;
use App\Modules\Commerce\Http\Requests\LiveChatQuickReplyRequest;
use App\Modules\Commerce\Mail\LiveChatMail;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Storefront\Events\LiveSalesRingEvent;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesOfferTemplate;
use App\Modules\Commerce\Storefront\Models\LiveSalesProposal;
use App\Modules\Commerce\Storefront\Models\LiveSalesQuickReply;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\LiveChatCatalogService;
use App\Modules\Commerce\Storefront\Services\LiveChatInboxService;
use App\Modules\Commerce\Storefront\Services\LiveSalesAttachmentService;
use App\Modules\Commerce\Storefront\Services\LiveSalesCallService;
use App\Modules\Commerce\Storefront\Services\LiveSalesOfferTemplateService;
use App\Modules\Commerce\Storefront\Services\LiveSalesService;
use App\Modules\Commerce\Storefront\Services\LiveStreamService;
use App\Modules\Contacts\Models\ContactTag;
use App\Modules\Contacts\Services\ContactService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Live Chat: live visitors, their conversations and the CRM profile on one screen.
 */
class LiveChatController extends Controller
{
    public function __construct(protected WorkspaceResolver $workspaces, protected LiveChatInboxService $inbox) {}

    public function index(Request $request, LiveStreamService $live, ContactService $contacts, LiveSalesOfferTemplateService $templates): View
    {
        $workspaceId = $this->workspaceId($request);

        return view('commerce::user.live-chat.index', [
            'workspaceId' => $workspaceId,
            'reverb' => $live->reverbConfig(),
            'openVisitor' => $request->integer('visitor') ?: null,
            'openFilter' => in_array($request->query('filter'), ['unread', 'online', 'follow_up'], true) ? $request->query('filter') : 'all',
            'answerCall' => $request->integer('answer') ?: null,
            'categoryNames' => $this->inbox->categoryNames($workspaceId),
            'categoryFilters' => ContactTag::query()->where('workspace_id', $workspaceId)->orderBy('name')->get(['id', 'name']),
            'quickReplies' => LiveSalesQuickReply::query()->where('workspace_id', $workspaceId)->orderBy('title')->get(['id', 'title', 'body']),
            'offerTemplates' => $templates->all($workspaceId),
            'maxFileBytes' => LiveSalesAttachmentService::maxBytes(),
            'countries' => collect($contacts->countryOptions())->map(fn (array $option): string => $option['name']),
        ]);
    }

    public function conversations(LiveChatInboxRequest $request): JsonResponse
    {
        return response()->json($this->inbox->conversations($this->workspaceId($request), $request->user(), $request->validated()));
    }

    /** Customers calling now. Any open owner page asks, which is also what makes the team reachable. */
    public function ringing(Request $request, LiveSalesCallService $calls, LiveStreamService $live): JsonResponse
    {
        $workspaceId = $this->workspaceId($request);
        $calls->markAgentsOnline($workspaceId);

        return response()->json(['data' => $calls->ringing($workspaceId), 'channel' => LiveSalesRingEvent::channelName($workspaceId), 'reverb' => $live->reverbConfig()]);
    }

    public function profile(Request $request, StorefrontVisitor $visitor): JsonResponse
    {
        $this->assertStore($request, $visitor);

        return response()->json(['data' => $this->inbox->profile($visitor, $request->user())]);
    }

    public function saveContact(LiveChatContactRequest $request, StorefrontVisitor $visitor): JsonResponse
    {
        $this->assertStore($request, $visitor);
        $this->inbox->saveGuest($visitor, $request->validated());

        return response()->json(['data' => $this->inbox->profile($visitor->fresh(), $request->user())], 201);
    }

    public function setCategory(LiveChatCategoryRequest $request, StorefrontVisitor $visitor): JsonResponse
    {
        $this->assertStore($request, $visitor);

        return response()->json(['data' => $this->inbox->setCategory($visitor, $request->validated('name'), $request->boolean('on'))]);
    }

    /** A photo, voice message or document from one of this store's chats. */
    public function file(Request $request, LiveSalesMessage $message, LiveSalesAttachmentService $attachments): BinaryFileResponse
    {
        abort_unless($message->chat?->workspace_id === $this->workspaceId($request), 404);

        return $attachments->response($message);
    }

    public function products(Request $request, LiveChatCatalogService $catalog): JsonResponse
    {
        return response()->json(['data' => $catalog->search($this->workspaceId($request), mb_substr(trim((string) $request->query('search', '')), 0, 150))]);
    }

    public function sendProducts(LiveChatProductsRequest $request, StorefrontVisitor $visitor, LiveChatCatalogService $catalog, LiveSalesService $sales): JsonResponse
    {
        $this->assertStore($request, $visitor);
        $cards = $catalog->cards($visitor, array_map('intval', $request->validated('product_ids')));
        abort_if($cards->isEmpty(), 422, __('These products are no longer on sale.'));
        $sales->agentSendProducts($visitor, $request->user(), $cards);

        return response()->json(['data' => ['sent' => $cards->count()]], 201);
    }

    /** Emails the customer from the chat; answers go to the team member who wrote it. */
    public function sendEmail(LiveChatEmailRequest $request, StorefrontVisitor $visitor, LiveChatCatalogService $catalog, LiveSalesService $sales): JsonResponse
    {
        $this->assertStore($request, $visitor);
        $contact = $visitor->customer?->contact;
        abort_unless(filter_var((string) $contact?->email, FILTER_VALIDATE_EMAIL), 422, __('Save an email address for this customer first.'));
        $agent = $request->user();
        $cards = $catalog->cards($visitor, array_map('intval', $request->validated('product_ids') ?? []));

        Mail::to($contact->email)->queue(new LiveChatMail(
            mailSubject: $request->validated('subject'),
            mailMessage: $request->validated('message'),
            agentEmail: (string) $agent->email,
            storeName: (string) $this->workspaces->current($agent)->name,
            customerName: (string) $contact->name,
            products: $cards->all(),
        ));
        $sales->logEmail($visitor, $agent, $request->validated('message'), ['title' => $request->validated('subject'), 'products' => $cards->pluck('title')->all()]);

        return response()->json(['data' => ['sent' => true]], 201);
    }

    public function saveQuickReply(LiveChatQuickReplyRequest $request): JsonResponse
    {
        $workspaceId = $this->workspaceId($request);
        abort_if(LiveSalesQuickReply::query()->where('workspace_id', $workspaceId)->count() >= 100, 422, __('You can save up to 100 quick replies.'));
        $reply = LiveSalesQuickReply::query()->create(['workspace_id' => $workspaceId, 'user_id' => $request->user()->id, ...$request->validated()]);

        return response()->json(['data' => $reply->only(['id', 'title', 'body'])], 201);
    }

    public function deleteQuickReply(Request $request, LiveSalesQuickReply $quickReply): JsonResponse
    {
        abort_unless($quickReply->workspace_id === $this->workspaceId($request), 404);
        $quickReply->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function saveOfferTemplate(LiveChatOfferTemplateRequest $request, LiveSalesOfferTemplateService $templates): JsonResponse
    {
        $workspaceId = $this->workspaceId($request);
        abort_if(LiveSalesOfferTemplate::query()->where('workspace_id', $workspaceId)->count() >= LiveSalesOfferTemplateService::LIMIT, 422, __('You can save up to 100 offer templates.'));
        $template = LiveSalesOfferTemplate::query()->create(['workspace_id' => $workspaceId, 'user_id' => $request->user()->id, ...$request->validated()]);

        return response()->json(['data' => $templates->present($template)], 201);
    }

    public function updateOfferTemplate(LiveChatOfferTemplateRequest $request, LiveSalesOfferTemplate $offerTemplate, LiveSalesOfferTemplateService $templates): JsonResponse
    {
        abort_unless($offerTemplate->workspace_id === $this->workspaceId($request), 404);
        $offerTemplate->update($request->validated());

        return response()->json(['data' => $templates->present($offerTemplate)]);
    }

    public function deleteOfferTemplate(Request $request, LiveSalesOfferTemplate $offerTemplate): JsonResponse
    {
        abort_unless($offerTemplate->workspace_id === $this->workspaceId($request), 404);
        $offerTemplate->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** Every discount given in an offer: who gave it, to whom, and whether it sold. */
    public function discounts(Request $request): View
    {
        $workspaceId = $this->workspaceId($request);
        $given = fn () => LiveSalesProposal::query()->where('workspace_id', $workspaceId)->where('discount', '>', 0);
        $agentId = $request->integer('agent') ?: null;

        return view('commerce::user.live-chat.discounts', [
            'offers' => $given()->with(['agent', 'order', 'visitor.customer.contact'])->when($agentId, fn ($q) => $q->where('agent_user_id', $agentId))->latest('id')->paginate(25)->withQueryString(),
            'agents' => User::query()->whereIn('id', $given()->select('agent_user_id'))->orderBy('name')->get(['id', 'name']),
            'agentId' => $agentId,
            'precision' => StoreOrderSetting::forWorkspace($workspaceId)->precision(),
            'timezone' => Workspace::query()->whereKey($workspaceId)->value('timezone') ?: config('app.timezone'),
        ]);
    }

    private function assertStore(Request $request, StorefrontVisitor $visitor): void
    {
        abort_unless($visitor->workspace_id === $this->workspaceId($request), 404);
    }

    private function workspaceId(Request $request): int
    {
        return $this->workspaces->current($request->user())->id;
    }
}
