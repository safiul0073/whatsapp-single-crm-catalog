<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Commerce\Http\Controllers\Api\MobileLiveSalesController;
use App\Modules\Commerce\Http\Controllers\User\LiveChatController;
use App\Modules\Commerce\Http\Controllers\User\VisitorController;
use App\Modules\Commerce\Http\Requests\LiveChatCategoryRequest;
use App\Modules\Commerce\Http\Requests\LiveChatContactRequest;
use App\Modules\Commerce\Http\Requests\LiveChatEmailRequest;
use App\Modules\Commerce\Http\Requests\LiveChatOfferTemplateRequest;
use App\Modules\Commerce\Http\Requests\LiveChatProductsRequest;
use App\Modules\Commerce\Http\Requests\LiveSalesHelpRequest;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesOfferTemplate;
use App\Modules\Commerce\Storefront\Models\LiveSalesProposal;
use App\Modules\Commerce\Storefront\Models\LiveSalesQuickReply;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\LiveChatCatalogService;
use App\Modules\Commerce\Storefront\Services\LiveChatInboxService;
use App\Modules\Commerce\Storefront\Services\LiveSalesAssistService;
use App\Modules\Commerce\Storefront\Services\LiveSalesAttachmentService;
use App\Modules\Commerce\Storefront\Services\LiveSalesOfferTemplateService;
use App\Modules\Commerce\Storefront\Services\LiveSalesService;
use App\Modules\Contacts\Models\ContactTag;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Live Chat in the owner web app. The work is done by the classic page's own actions; these only fit them to a store address. */
class OwnerLiveChatController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(protected LiveChatController $chats, protected VisitorController $visitors) {}

    /** What the page needs once: saved replies, categories and the largest file it may send. */
    public function index(Request $request, LiveChatInboxService $inbox, LiveSalesOfferTemplateService $templates): JsonResponse
    {
        $storeId = $this->storeId($request);

        return response()->json(['data' => [
            'categories' => $inbox->categoryNames($storeId),
            'category_filters' => ContactTag::query()->where('workspace_id', $storeId)->orderBy('name')->get(['id', 'name']),
            'quick_replies' => LiveSalesQuickReply::query()->where('workspace_id', $storeId)->orderBy('title')->get(['id', 'title', 'body']),
            'offer_templates' => $templates->all($storeId),
            'max_file_bytes' => LiveSalesAttachmentService::maxBytes(),
        ]]);
    }

    /** One customer's cart, messages, offers and call. Files get an address this app can open. */
    public function chat(Request $request, MobileLiveSalesController $phone, LiveSalesAssistService $assists): JsonResponse
    {
        $response = $phone->chat($request, $assists);
        $body = $response->getData(true);
        foreach ($body['data']['thread']['messages'] as &$message) {
            if ($message['file_url'] ?? null) {
                $message['file_url'] = "/api/v1/owner/workspaces/{$this->storeId($request)}/live-chat/files/{$message['id']}";
            }
        }

        return $response->setData($body);
    }

    public function file(Request $request, LiveSalesAttachmentService $attachments, string $workspace, LiveSalesMessage $message): BinaryFileResponse
    {
        return $this->chats->file($request, $message, $attachments);
    }

    public function profile(Request $request, string $workspace, StorefrontVisitor $visitor): JsonResponse
    {
        return $this->chats->profile($request, $visitor);
    }

    public function saveContact(LiveChatContactRequest $request, string $workspace, StorefrontVisitor $visitor): JsonResponse
    {
        return $this->chats->saveContact($request, $visitor);
    }

    public function setCategory(LiveChatCategoryRequest $request, string $workspace, StorefrontVisitor $visitor): JsonResponse
    {
        return $this->chats->setCategory($request, $visitor);
    }

    public function sendProducts(LiveChatProductsRequest $request, LiveChatCatalogService $catalog, LiveSalesService $sales, string $workspace, StorefrontVisitor $visitor): JsonResponse
    {
        return $this->chats->sendProducts($request, $visitor, $catalog, $sales);
    }

    public function sendEmail(LiveChatEmailRequest $request, LiveChatCatalogService $catalog, LiveSalesService $sales, string $workspace, StorefrontVisitor $visitor): JsonResponse
    {
        return $this->chats->sendEmail($request, $visitor, $catalog, $sales);
    }

    public function deleteQuickReply(Request $request, string $workspace, LiveSalesQuickReply $quickReply): JsonResponse
    {
        return $this->chats->deleteQuickReply($request, $quickReply);
    }

    public function offerTemplates(Request $request, LiveSalesOfferTemplateService $templates): JsonResponse
    {
        return response()->json(['data' => $templates->all($this->storeId($request))]);
    }

    public function updateOfferTemplate(LiveChatOfferTemplateRequest $request, LiveSalesOfferTemplateService $templates, string $workspace, LiveSalesOfferTemplate $offerTemplate): JsonResponse
    {
        return $this->chats->updateOfferTemplate($request, $offerTemplate, $templates);
    }

    public function deleteOfferTemplate(Request $request, string $workspace, LiveSalesOfferTemplate $offerTemplate): JsonResponse
    {
        return $this->chats->deleteOfferTemplate($request, $offerTemplate);
    }

    public function sendHelp(LiveSalesHelpRequest $request, StorefrontUrl $urls, string $workspace, StorefrontVisitor $visitor): JsonResponse
    {
        return $this->visitors->sendHelp($request, $visitor, $urls);
    }

    /** Asks the customer to order together, or stops it. */
    public function assist(Request $request, LiveSalesAssistService $assists, string $workspace, StorefrontVisitor $visitor, string $action): JsonResponse
    {
        return $this->visitors->assist($request, $visitor, $assists, $action);
    }

    /** Every discount given in an offer, and whether it sold. */
    public function discounts(Request $request): JsonResponse
    {
        $storeId = $this->storeId($request);
        $precision = StoreOrderSetting::forWorkspace($storeId)->precision();
        $money = fn (mixed $amount): string => OrderMoney::decimal(OrderMoney::minor((string) $amount, $precision), $precision);
        $given = fn () => LiveSalesProposal::query()->where('workspace_id', $storeId)->where('discount', '>', 0);
        $agentId = $request->integer('agent') ?: null;
        $seesOrders = $request->user()->can('commerce.orders.view');

        return $this->page($given()->with(['agent', 'order', 'visitor.customer.contact'])->when($agentId, fn ($q) => $q->where('agent_user_id', $agentId))->latest('id')->paginate(25), fn (LiveSalesProposal $offer): array => [
            'id' => $offer->id,
            'agent' => $offer->agent?->name,
            'visitor_id' => $offer->visitor_id,
            'customer' => $offer->visitor?->customer?->contact?->name,
            'percent' => $offer->discount_type === 'percentage' ? (string) (float) $offer->discount_value : null,
            'kind' => $offer->discount_type ?: 'coupon',
            'currency' => $offer->currency,
            'discount' => $money($offer->discount),
            'total' => $money($offer->total),
            'status' => $offer->status === LiveSalesProposal::PENDING && $offer->expires_at->isPast() ? 'expired' : $offer->status,
            'order' => $seesOrders && $offer->order ? $offer->order->only(['id', 'number']) : null,
            'created_at' => $offer->created_at?->toIso8601String(),
            'expires_at' => $offer->expires_at->toIso8601String(),
        ], ['agents' => User::query()->whereIn('id', $given()->select('agent_user_id'))->orderBy('name')->get(['id', 'name'])]);
    }
}
