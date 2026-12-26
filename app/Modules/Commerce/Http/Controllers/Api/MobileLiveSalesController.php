<?php

namespace App\Modules\Commerce\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\LiveChatInboxRequest;
use App\Modules\Commerce\Http\Requests\LiveSalesCallRequest;
use App\Modules\Commerce\Http\Requests\LiveSalesMessageRequest;
use App\Modules\Commerce\Http\Requests\LiveSalesProposalRequest;
use App\Modules\Commerce\Http\Requests\MobileLiveVisitorsRequest;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Storefront\Events\LiveSalesRingEvent;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\CartItem;
use App\Modules\Commerce\Storefront\Models\LiveSalesCall;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesProposal;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\Commerce\Storefront\Models\StorefrontPageView;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\LiveChatInboxService;
use App\Modules\Commerce\Storefront\Services\LiveSalesAssistService;
use App\Modules\Commerce\Storefront\Services\LiveSalesAttachmentService;
use App\Modules\Commerce\Storefront\Services\LiveSalesCallService;
use App\Modules\Commerce\Storefront\Services\LiveSalesProposalService;
use App\Modules\Commerce\Storefront\Services\LiveSalesService;
use App\Modules\Commerce\Storefront\Services\LiveStreamService;
use App\Modules\Commerce\Storefront\Services\UserAgentParser;
use App\Modules\Commerce\Storefront\Services\VisitorAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Live sales for the owner app: who is on the store now, the chat with them, offers, calls and
 * whether the owner can be reached. The web Live visitors page uses the same services.
 */
class MobileLiveSalesController extends Controller
{
    /** Live visitors looked at for one list; the list shows the most recent of them. */
    private const LIVE_SCAN = 200;

    private const LIVE_LIMIT = 50;

    public function __construct(
        protected VisitorAnalyticsService $analytics,
        protected LiveSalesService $sales,
        protected LiveSalesProposalService $proposals,
        protected LiveSalesCallService $calls,
    ) {}

    public function visitors(MobileLiveVisitorsRequest $request): JsonResponse
    {
        $workspaceId = $this->workspaceId($request);
        $visitors = $this->analytics->live($workspaceId)
            ->with(['customer.contact', 'latestPageView'])
            ->latest('last_seen_at')
            ->limit(self::LIVE_SCAN)
            ->get();
        $rows = $this->rows($workspaceId, $visitors);
        $filter = (string) ($request->validated('filter') ?? 'all');
        $shown = match ($filter) {
            'in_cart' => $rows->filter(fn (array $row): bool => $row['cart']['items'] > 0),
            'returning' => $rows->where('returning', true),
            default => $rows,
        };

        return response()->json([
            'data' => $shown->take(self::LIVE_LIMIT)->values(),
            'filter' => $filter,
            'online_count' => $this->analytics->live($workspaceId)->count(),
            'counts' => [
                'all' => $rows->count(),
                'in_cart' => $rows->filter(fn (array $row): bool => $row['cart']['items'] > 0)->count(),
                'returning' => $rows->where('returning', true)->count(),
            ],
            'agents_online' => $this->calls->agentsOnline($workspaceId),
            'ring_channel' => LiveSalesRingEvent::channelName($workspaceId),
        ]);
    }

    public function visitor(Request $request): JsonResponse
    {
        $visitor = $this->ownedVisitor($request);
        $visitor->loadMissing(['customer.contact', 'latestPageView']);

        return response()->json(['data' => $this->rows($visitor->workspace_id, collect([$visitor]))->first() + [
            'views' => $visitor->pageViews()->latest('viewed_at')->limit(200)->get(['path', 'referrer', 'city', 'viewed_at'])->map(fn (StorefrontPageView $view): array => [
                'path' => $view->path,
                'referrer' => $view->referrer,
                'city' => $view->city,
                'at' => $view->viewed_at->toIso8601String(),
            ])->values(),
        ]]);
    }

    public function conversations(LiveChatInboxRequest $request, LiveChatInboxService $inbox): JsonResponse
    {
        $result = $inbox->conversations($this->workspaceId($request), $request->user(), $request->validated());

        return response()->json(['data' => $result['conversations'], 'has_more' => $result['has_more'], 'counts' => $result['counts']]);
    }

    /** One visitor's live sales panel: cart, thread, offers, call and the payment methods. */
    public function chat(Request $request, LiveSalesAssistService $assists): JsonResponse
    {
        $visitor = $this->ownedVisitor($request);
        $proposals = LiveSalesProposal::query()->with('order')->whereIn('visitor_id', $this->sales->visitorIds($visitor))->latest('id')->limit(10)->get();

        return response()->json(['data' => [
            'visitor_id' => $visitor->id,
            'key' => LiveChatInboxService::key($visitor->customer_id, $visitor->id),
            'cart' => $this->sales->cartSnapshot($visitor),
            'thread' => $this->withMobileFiles($this->sales->thread($visitor, LiveSalesMessage::AGENT, true), $visitor),
            'bot' => $this->sales->botTranscript($visitor),
            'proposals' => $proposals->map(fn (LiveSalesProposal $proposal): array => $this->proposals->present($proposal, true))->values(),
            'call' => ($call = $this->calls->current($visitor)) ? $this->calls->present($call) : null,
            'assist' => $assists->present($assists->current($visitor), true),
            'payment_methods' => collect(StoreOrderSetting::paymentMethods($visitor->workspace_id, true))
                ->map(fn (array $method): array => ['id' => (string) $method['id'], 'name' => (string) ($method['name'] ?? $method['id']), 'has_help' => ! empty($method['video_url']) || ! empty($method['help_url'])])
                ->values(),
        ]]);
    }

    public function sendChat(LiveSalesMessageRequest $request): JsonResponse
    {
        $visitor = $this->ownedVisitor($request);
        $message = $this->sales->agentSend($visitor, $request->user(), (string) $request->validated('body'), $request->file('file'), $request->boolean('voice'), $request->validated('seconds') === null ? null : $request->integer('seconds'));

        return response()->json(['data' => $this->withMobileFile($this->sales->present($message, true), $visitor)], 201);
    }

    /** A photo, voice note or file from this visitor's chat, for the owner app's signed-in requests. */
    public function file(Request $request, LiveSalesAttachmentService $attachments): BinaryFileResponse
    {
        $visitor = $this->ownedVisitor($request);
        $message = LiveSalesMessage::query()
            ->whereHas('chat', fn ($chat) => $chat->where('workspace_id', $visitor->workspace_id)->whereIn('visitor_id', $this->sales->visitorIds($visitor)))
            ->findOrFail((int) $request->route('message'));

        return $attachments->response($message);
    }

    public function typing(Request $request): JsonResponse
    {
        $this->sales->typing($this->ownedVisitor($request), LiveSalesMessage::AGENT);

        return response()->json(['data' => ['ok' => true]]);
    }

    /** Prices a draft offer, with its percentage or fixed discount, before the owner sends it. */
    public function previewProposal(LiveSalesProposalRequest $request): JsonResponse
    {
        $visitor = $this->ownedVisitor($request);
        $summary = $this->proposals->priceForVisitor($visitor, $request->validated('items'), $request->validated('coupon_code'), $request->validated('shipping_address')['country'] ?? null, LiveSalesProposalService::discountFrom($request->validated()));

        return response()->json(['data' => [
            'currency' => $summary['currency'],
            'subtotal' => $summary['subtotal'],
            'discount' => $summary['discount'],
            'total' => $summary['total'],
            'warnings' => $summary['warnings'],
        ]]);
    }

    public function sendProposal(LiveSalesProposalRequest $request): JsonResponse
    {
        $proposal = $this->proposals->send($this->ownedVisitor($request), $request->user(), $request->validated());

        return response()->json(['data' => $this->proposals->present($proposal, true)], 201);
    }

    public function startCall(LiveSalesCallRequest $request): JsonResponse
    {
        $visitor = $this->ownedVisitor($request);
        $call = $this->calls->call($visitor, $request->user(), (string) ($request->validated('media') ?? 'audio'));

        return response()->json(['data' => $this->calls->present($call) + ['ice_servers' => $this->calls->iceServers($visitor->workspace_id, $visitor->id)]], 201);
    }

    /** Accept, decline, end or rejoin a call, or relay one WebRTC signal to the visitor. */
    public function updateCall(LiveSalesCallRequest $request): JsonResponse
    {
        $visitor = $this->ownedVisitor($request);
        $call = LiveSalesCall::query()->where('workspace_id', $visitor->workspace_id)->where('visitor_id', $visitor->id)->findOrFail((int) $request->route('call'));
        $action = (string) $request->route('action');
        if ($action === 'signal') {
            abort_unless(in_array($request->validated('type'), ['offer', 'candidate'], true), 422, __('Agents send offers and candidates only.'));
            $this->calls->signal($call, 'agent', (string) $request->validated('type'), (array) $request->validated('payload', []));

            return response()->json(['data' => ['ok' => true]]);
        }
        abort_if($action === 'rejoin' && $call->agent_user_id !== $request->user()->id, 403);
        $call = match ($action) {
            'ping' => $this->calls->ping($call),
            'rejoin' => $this->calls->rejoin($call, 'agent'),
            'accept' => $this->calls->accept($call, $request->user()),
            'decline' => $this->calls->decline($call),
            default => $this->calls->end($call),
        };

        return response()->json(['data' => $this->calls->present($call) + match ($action) {
            'accept', 'rejoin' => ['ice_servers' => $this->calls->iceServers($visitor->workspace_id, $visitor->id), 'after' => $this->calls->lastSignal($call, 'customer')],
            'ping' => ['signals' => $this->calls->signals($call, 'customer', $request->integer('after'))],
            default => [],
        }]);
    }

    public function presenceStatus(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->presence($this->workspaceId($request))]);
    }

    /** The "Owner online" heartbeat: shoppers can call while it keeps coming; customers calling now come back. */
    public function goOnline(Request $request, LiveStreamService $live): JsonResponse
    {
        $workspaceId = $this->workspaceId($request);
        $this->calls->markAgentsOnline($workspaceId);

        return response()->json(['data' => $this->presence($workspaceId) + [
            'ringing' => $this->calls->ringing($workspaceId),
            'ring_channel' => LiveSalesRingEvent::channelName($workspaceId),
            'reverb' => $live->reverbConfig(),
        ]]);
    }

    public function goOffline(Request $request): JsonResponse
    {
        $workspaceId = $this->workspaceId($request);
        $this->calls->markAgentsOffline($workspaceId);

        return response()->json(['data' => $this->presence($workspaceId)]);
    }

    /**
     * @return array{online: bool, online_seconds: int, heartbeat_seconds: int}
     */
    private function presence(int $workspaceId): array
    {
        return [
            'online' => $this->calls->agentsOnline($workspaceId),
            'online_seconds' => LiveSalesCallService::AGENT_ONLINE_SECONDS,
            'heartbeat_seconds' => intdiv(LiveSalesCallService::AGENT_ONLINE_SECONDS, 3),
        ];
    }

    /**
     * One card per visitor: where they are, what they look at and what is in their cart.
     *
     * @param  Collection<int, StorefrontVisitor>  $visitors
     * @return Collection<int, array<string, mixed>>
     */
    private function rows(int $workspaceId, Collection $visitors): Collection
    {
        $ids = $visitors->pluck('id');
        $states = LiveSalesVisitorState::query()->whereIn('visitor_id', $ids)->get()->keyBy('visitor_id');
        $carts = $this->cartTotals($states->pluck('cart_id')->filter()->unique()->values());
        $unread = $this->sales->unreadForAgents($ids);
        $bots = $this->sales->botStates($workspaceId, $visitors->pluck('visitor_key'));
        $products = $this->viewedProducts($workspaceId, $visitors->map(fn (StorefrontVisitor $v): ?string => $states->get($v->id)?->current_path ?? $v->latestPageView?->path));
        $ringing = LiveSalesCall::query()->whereIn('visitor_id', $ids)->where('status', LiveSalesCall::RINGING)->where('direction', LiveSalesCall::INBOUND)
            ->where('created_at', '>=', now()->subSeconds((int) config('commerce.live_sales.ring_seconds', 45)))->get()->keyBy('visitor_id');
        $liveSince = now()->subMinutes(VisitorAnalyticsService::LIVE_MINUTES);

        return $visitors->map(function (StorefrontVisitor $v) use ($states, $carts, $unread, $bots, $products, $ringing, $liveSince): array {
            $state = $states->get($v->id);
            $path = $state?->current_path ?? $v->latestPageView?->path;
            $sessionStart = $state?->session_started_at ?? $v->last_seen_at;
            $cart = $state?->cart_id ? $carts->get((int) $state->cart_id) : null;

            return [
                'id' => $v->id,
                'key' => LiveChatInboxService::key($v->customer_id, $v->id),
                'visitor_key' => $v->visitor_key,
                'name' => $v->customer?->contact?->name ?: __('Guest').' #'.$v->id,
                'is_customer' => $v->customer_id !== null,
                'city' => $v->city,
                'region' => $v->region,
                'country' => $v->country_name ?: $v->country_code,
                'device' => $v->device,
                'os' => $v->os ? UserAgentParser::label($v->os) : null,
                'browser' => $v->browser ? UserAgentParser::label($v->browser) : null,
                'returning' => $v->first_seen_at !== null && $sessionStart !== null && $v->first_seen_at->lt($sessionStart->copy()->subMinutes(LiveSalesService::SESSION_GAP_MINUTES)),
                'online' => $v->last_seen_at?->gte($liveSince) ?? false,
                'last_seen_at' => $v->last_seen_at?->toIso8601String(),
                'on_site_seconds' => $state?->session_started_at ? (int) $state->session_started_at->diffInSeconds(now()) : null,
                'current_path' => $path,
                'viewing' => $products->get((string) $this->productSlug($path)),
                'checkout_status' => $state?->checkout_status ?? 'browsing',
                'cart' => $cart ?? ['items' => 0, 'total' => null, 'currency' => null],
                'unread' => (int) ($unread->get($v->id) ?? 0),
                'bot' => $bots->get((string) $v->visitor_key),
                'incoming_call' => ($call = $ringing->get($v->id)) ? $this->calls->present($call) : null,
            ];
        })->values();
    }

    /**
     * Pieces and value of each open cart, from the prices the items were added at.
     *
     * @param  Collection<int, int>  $cartIds
     * @return Collection<int, array{items: int, total: string, currency: string}>
     */
    private function cartTotals(Collection $cartIds): Collection
    {
        if ($cartIds->isEmpty()) {
            return collect();
        }

        $currencies = Cart::query()->whereIn('id', $cartIds)->whereNull('completed_at')->pluck('currency', 'id');

        return CartItem::query()->whereIn('cart_id', $currencies->keys())->get(['id', 'cart_id', 'quantity', 'price_snapshot'])
            ->groupBy('cart_id')
            ->map(function (Collection $items, int $cartId) use ($currencies): array {
                $currency = (string) $currencies->get($cartId);
                $precision = (new StoreOrderSetting(['currency' => $currency]))->precision();
                $minor = $items->sum(fn (CartItem $item): int => OrderMoney::minor((string) $item->price_snapshot, $precision) * (int) $item->quantity);

                return ['items' => (int) $items->sum('quantity'), 'total' => OrderMoney::decimal($minor, $precision), 'currency' => $currency];
            });
    }

    /**
     * The product page each visitor is on, keyed by slug.
     *
     * @param  Collection<int, string|null>  $paths
     * @return Collection<string, array{id: int, name: string, slug: string, image: string|null, price: string|null, currency: string, colors: int}>
     */
    private function viewedProducts(int $workspaceId, Collection $paths): Collection
    {
        $slugs = $paths->map(fn (?string $path): ?string => $this->productSlug($path))->filter()->unique()->values();
        if ($slugs->isEmpty()) {
            return collect();
        }
        $currency = StoreOrderSetting::catalogCurrency($workspaceId);
        $precision = (new StoreOrderSetting(['currency' => $currency]))->precision();

        return Product::query()->with('primaryMedia')->withCount('colors')->withMin('variants as starting_price', 'price')
            ->where('workspace_id', $workspaceId)->whereIn('slug', $slugs)->get()
            ->mapWithKeys(function (Product $product) use ($currency, $precision): array {
                $price = $product->single_piece_price ?? $product->starting_price;

                return [(string) $product->slug => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'slug' => (string) $product->slug,
                    'image' => $product->primaryMedia?->isImage() ? $product->primaryMedia->url : null,
                    'price' => $price !== null ? OrderMoney::decimal(OrderMoney::minor((string) $price, $precision), $precision) : null,
                    'currency' => $currency,
                    'colors' => (int) $product->colors_count,
                ]];
            });
    }

    private function productSlug(?string $path): ?string
    {
        return preg_match('#/products/([^/?\#]+)#', (string) $path, $m) ? rawurldecode($m[1]) : null;
    }

    /**
     * The web panel's file links need a browser session; the owner app gets links it can open
     * with its token instead.
     *
     * @param  array<string, mixed>  $thread
     * @return array<string, mixed>
     */
    private function withMobileFiles(array $thread, StorefrontVisitor $visitor): array
    {
        $thread['messages'] = array_map(fn (array $message): array => $this->withMobileFile($message, $visitor), $thread['messages'] ?? []);

        return $thread;
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private function withMobileFile(array $message, StorefrontVisitor $visitor): array
    {
        if (($message['file_url'] ?? null) !== null) {
            $message['file_url'] = url("/api/v1/mobile/workspaces/{$visitor->workspace_id}/live-sales/visitors/{$visitor->id}/chat/files/{$message['id']}");
        }

        return $message;
    }

    private function ownedVisitor(Request $request): StorefrontVisitor
    {
        return StorefrontVisitor::query()->where('workspace_id', $this->workspaceId($request))->findOrFail((int) $request->route('visitor'));
    }

    private function workspaceId(Request $request): int
    {
        return (int) $request->attributes->get('mobile_workspace_id');
    }
}
