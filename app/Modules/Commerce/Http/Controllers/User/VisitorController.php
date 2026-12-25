<?php

namespace App\Modules\Commerce\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\LiveSalesCallRequest;
use App\Modules\Commerce\Http\Requests\LiveSalesHelpRequest;
use App\Modules\Commerce\Http\Requests\LiveSalesMessageRequest;
use App\Modules\Commerce\Http\Requests\LiveSalesProposalRequest;
use App\Modules\Commerce\Http\Requests\ProductPerformanceRequest;
use App\Modules\Commerce\Http\Requests\VisitorAnalyticsRequest;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Commerce\Storefront\Events\LiveSalesRingEvent;
use App\Modules\Commerce\Storefront\Models\LiveSalesCall;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesProposal;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\Commerce\Storefront\Models\StorefrontPageView;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\LiveChatInboxService;
use App\Modules\Commerce\Storefront\Services\LiveSalesAssistService;
use App\Modules\Commerce\Storefront\Services\LiveSalesCallService;
use App\Modules\Commerce\Storefront\Services\LiveSalesDashboardService;
use App\Modules\Commerce\Storefront\Services\LiveSalesProposalService;
use App\Modules\Commerce\Storefront\Services\LiveSalesService;
use App\Modules\Commerce\Storefront\Services\LiveStreamService;
use App\Modules\Commerce\Storefront\Services\ProductFunnelService;
use App\Modules\Commerce\Storefront\Services\UserAgentParser;
use App\Modules\Commerce\Storefront\Services\VisitorAnalyticsService;
use App\Modules\Contacts\Services\ContactService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

class VisitorController extends Controller
{
    public const LIVE_MINUTES = VisitorAnalyticsService::LIVE_MINUTES;

    public function __construct(protected WorkspaceResolver $workspaces, protected VisitorAnalyticsService $analytics, protected LiveSalesService $sales, protected LiveSalesProposalService $proposals, protected LiveSalesCallService $calls) {}

    /** Overview: totals, daily trend and where visitors come from, with cities as the headline figures. */
    public function index(VisitorAnalyticsRequest $request): View
    {
        $workspaceId = $this->workspaceId($request);
        [$from, $to] = $request->period();

        return view('commerce::user.visitors.overview', [
            'tab' => 'overview',
            'range' => $request->rangeKey(),
            'from' => $from,
            'to' => $to,
            'stats' => $this->analytics->totals($workspaceId, $from, $to),
            'cities' => $this->analytics->topCities($workspaceId, $from, $to),
            'countries' => $this->analytics->topCountries($workspaceId, $from, $to),
            'topPages' => $this->analytics->topPages($workspaceId, $from, $to),
            'referrers' => $this->analytics->topReferrers($workspaceId, $from, $to),
            'platforms' => $this->analytics->breakdown($workspaceId, $from, $to, 'os'),
            'deviceTypes' => $this->analytics->breakdown($workspaceId, $from, $to, 'device'),
            'browsers' => $this->analytics->breakdown($workspaceId, $from, $to, 'browser'),
            'daily' => $this->analytics->daily($workspaceId, $from, $to),
        ]);
    }

    /** Live sales results: who the team reached, calls, offers and assisted orders, in USD. */
    public function sales(VisitorAnalyticsRequest $request, LiveSalesDashboardService $dashboard): View
    {
        [$from, $to] = $request->period();

        return view('commerce::user.visitors.sales', [
            'tab' => 'sales',
            'range' => $request->rangeKey(),
            'from' => $from,
            'to' => $to,
            'report' => $dashboard->report($this->workspaceId($request), $from, $to),
        ]);
    }

    /** How far each product gets: shown, opened, put in a cart, taken to checkout and ordered. */
    public function products(ProductPerformanceRequest $request, ProductFunnelService $funnel): View
    {
        [$from, $to] = $request->period();
        $report = $funnel->report($this->workspaceId($request), $from, $to);
        $show = $request->validated('show') ?? 'all';
        $rows = $show === 'all' ? $report['rows'] : $report['rows']->where($show, true)->values();
        $page = LengthAwarePaginator::resolveCurrentPage();

        return view('commerce::user.visitors.products', [
            'tab' => 'products',
            'range' => $request->rangeKey(),
            'from' => $from,
            'to' => $to,
            'report' => $report,
            'show' => $show,
            'rows' => (new LengthAwarePaginator($rows->forPage($page, 25), $rows->count(), 25, $page, ['path' => $request->url()]))->withQueryString(),
        ]);
    }

    public function livePage(Request $request): View
    {
        return view('commerce::user.visitors.live', [
            'tab' => 'live',
            'liveCount' => $this->analytics->live($this->workspaceId($request))->count(),
            'reverb' => app(LiveStreamService::class)->reverbConfig(),
            'countries' => collect(app(ContactService::class)->countryOptions())->map(fn (array $option): string => $option['name']),
        ]);
    }

    /** Every visitor in the period, filterable by place, device and customer status. */
    public function list(VisitorAnalyticsRequest $request): View
    {
        $workspaceId = $this->workspaceId($request);
        [$from, $to] = $request->period();
        $inRange = fn ($query) => $query->whereBetween('viewed_at', [$from, $to]);

        $visitors = StorefrontVisitor::query()
            ->with('customer.contact')
            ->where('workspace_id', $workspaceId)
            ->whereHas('pageViews', $inRange)
            ->withCount(['pageViews as range_views' => $inRange])
            ->withMin(['pageViews as range_first' => $inRange], 'viewed_at')
            ->withMax(['pageViews as range_last' => $inRange], 'viewed_at')
            ->when($request->filled('country'), fn ($q) => $q->where('country_code', strtoupper((string) $request->validated('country'))))
            ->when($request->filled('city'), fn ($q) => $q->where('city', (string) $request->validated('city')))
            ->when($request->filled('device'), fn ($q) => $q->where('device', (string) $request->validated('device')))
            ->when($request->filled('os'), fn ($q) => $q->where('os', (string) $request->validated('os')))
            ->when($request->boolean('customers'), fn ($q) => $q->whereNotNull('customer_id'))
            ->orderByDesc('range_last')
            ->paginate(25)
            ->withQueryString();

        return view('commerce::user.visitors.list', [
            'tab' => 'list',
            'range' => $request->rangeKey(),
            'from' => $from,
            'to' => $to,
            'visitors' => $visitors,
            'cityOptions' => $this->analytics->topCities($workspaceId, $from, $to, 50)->pluck('city')->filter()->unique()->values(),
            'countryOptions' => $this->analytics->topCountries($workspaceId, $from, $to, 50)->pluck('country_code')->filter()->values(),
        ]);
    }

    public function live(Request $request): JsonResponse
    {
        $visitors = $this->analytics->live($this->workspaceId($request))
            ->with(['customer.contact', 'latestPageView'])
            ->latest('last_seen_at')
            ->limit(50)
            ->get();
        $states = LiveSalesVisitorState::query()->whereIn('visitor_id', $visitors->pluck('id'))->get()->keyBy('visitor_id');
        $pieces = $this->sales->cartPieces($states->pluck('cart_id')->filter()->values());
        $unread = $this->sales->unreadForAgents($visitors->pluck('id'));
        $bots = $this->sales->botStates($this->workspaceId($request), $visitors->pluck('visitor_key'));
        $this->calls->markAgentsOnline($this->workspaceId($request));
        $ringing = LiveSalesCall::query()->whereIn('visitor_id', $visitors->pluck('id'))->where('status', LiveSalesCall::RINGING)->where('direction', LiveSalesCall::INBOUND)
            ->where('created_at', '>=', now()->subSeconds((int) config('commerce.live_sales.ring_seconds', 45)))->get()->keyBy('visitor_id');

        return response()->json([
            'count' => $visitors->count(),
            'ring_channel' => LiveSalesRingEvent::channelName($this->workspaceId($request)),
            'cities' => $visitors->groupBy(fn (StorefrontVisitor $v): string => $v->city ?: __('Unknown'))->map->count()->sortDesc()->map(fn (int $total, string $city): array => ['city' => $city, 'count' => $total])->values(),
            'visitors' => $visitors->map(fn (StorefrontVisitor $v): array => [
                'id' => $v->id,
                'key' => LiveChatInboxService::key($v->customer_id, $v->id),
                'ip' => $v->ip,
                'country' => $v->country_name ?: $v->country_code,
                'city' => $v->city,
                'region' => $v->region,
                'device' => $v->device,
                'os' => $v->os ? UserAgentParser::label($v->os) : null,
                'browser' => $v->browser ? UserAgentParser::label($v->browser) : null,
                'customer' => $v->customer?->contact?->name,
                'path' => $v->latestPageView?->path,
                'last_seen' => $v->last_seen_at?->diffForHumans(),
                'current_path' => $states->get($v->id)?->current_path ?? $v->latestPageView?->path,
                'on_site_seconds' => ($started = $states->get($v->id)?->session_started_at) ? (int) $started->diffInSeconds(now()) : null,
                'cart_pieces' => (int) ($pieces->get((int) $states->get($v->id)?->cart_id) ?? 0),
                'checkout_status' => $states->get($v->id)?->checkout_status ?? 'browsing',
                'unread' => (int) ($unread->get($v->id) ?? 0),
                'visitor_key' => $v->visitor_key,
                'bot' => $bots->get((string) $v->visitor_key),
                'incoming_call' => ($call = $ringing->get($v->id)) ? $this->calls->present($call) : null,
            ])->values(),
        ]);
    }

    public function show(Request $request, StorefrontVisitor $visitor): JsonResponse
    {
        abort_unless($visitor->workspace_id === $this->workspaceId($request), 404);

        return response()->json([
            'views' => $visitor->pageViews()->latest('viewed_at')->limit(200)->get(['path', 'referrer', 'city', 'viewed_at'])->map(fn (StorefrontPageView $v): array => [
                'path' => $v->path,
                'referrer' => $v->referrer,
                'city' => $v->city,
                'at' => $v->viewed_at->local()->format('M j, H:i:s'),
            ]),
        ]);
    }

    /** The live sales panel for one visitor: their cart and the chat thread. */
    public function chat(Request $request, StorefrontVisitor $visitor, LiveSalesAssistService $assists): JsonResponse
    {
        abort_unless($visitor->workspace_id === $this->workspaceId($request), 404);

        $proposals = LiveSalesProposal::query()->with('order')->whereIn('visitor_id', $this->sales->visitorIds($visitor))->latest('id')->limit(10)->get();

        return response()->json([
            'cart' => $this->sales->cartSnapshot($visitor),
            'thread' => $this->sales->thread($visitor, LiveSalesMessage::AGENT, true),
            'bot' => $this->sales->botTranscript($visitor),
            'proposals' => $proposals->map(fn (LiveSalesProposal $p): array => $this->proposals->present($p, true))->values(),
            'call' => ($call = $this->calls->current($visitor)) ? $this->calls->present($call) : null,
            'assist' => $assists->present($assists->current($visitor), true),
            'payment_methods' => collect(StoreOrderSetting::paymentMethods($visitor->workspace_id, true))
                ->map(fn (array $m): array => ['id' => (string) $m['id'], 'name' => (string) ($m['name'] ?? $m['id']), 'has_help' => ! empty($m['video_url']) || ! empty($m['help_url'])])
                ->values(),
        ]);
    }

    public function startCall(LiveSalesCallRequest $request, StorefrontVisitor $visitor): JsonResponse
    {
        abort_unless($visitor->workspace_id === $this->workspaceId($request), 404);
        $call = $this->calls->call($visitor, $request->user(), (string) ($request->validated('media') ?? 'audio'));

        return response()->json(['data' => $this->calls->present($call) + ['ice_servers' => $this->calls->iceServers($visitor->workspace_id, $visitor->id)]], 201);
    }

    /** Ask the visitor to order together, or stop doing so. */
    public function assist(Request $request, StorefrontVisitor $visitor, LiveSalesAssistService $assists, string $action): JsonResponse
    {
        abort_unless($visitor->workspace_id === $this->workspaceId($request), 404);
        $assist = $action === 'invite' ? $assists->invite($visitor, $request->user()) : $assists->stop($visitor, 'agent');

        return response()->json(['data' => $assists->present($assist, true)]);
    }

    /** Accept, decline, end or rejoin a call, or relay one WebRTC signal to the visitor. */
    public function updateCall(LiveSalesCallRequest $request, StorefrontVisitor $visitor, LiveSalesCall $call, string $action): JsonResponse
    {
        abort_unless($visitor->workspace_id === $this->workspaceId($request) && $call->visitor_id === $visitor->id, 404);
        if ($action === 'signal') {
            abort_unless(in_array($request->validated('type'), ['offer', 'candidate'], true), 422, __('Agents send offers and candidates only.'));
            $this->calls->signal($call, 'agent', (string) $request->validated('type'), (array) $request->validated('payload', []));

            return response()->json(['data' => ['ok' => true]]);
        }
        // Only the agent who is talking can come back into a call.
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

    /** Prices a draft offer with the real cart engine before the agent sends it. */
    public function previewProposal(LiveSalesProposalRequest $request, StorefrontVisitor $visitor): JsonResponse
    {
        abort_unless($visitor->workspace_id === $this->workspaceId($request), 404);
        $summary = $this->proposals->priceForVisitor($visitor, $request->validated('items'), $request->validated('coupon_code'), $request->validated('shipping_address')['country'] ?? null, LiveSalesProposalService::discountFrom($request->validated()));

        return response()->json(['data' => [
            'currency' => $summary['currency'],
            'subtotal' => $summary['subtotal'],
            'discount' => $summary['discount'],
            'total' => $summary['total'],
            'warnings' => $summary['warnings'],
        ]]);
    }

    public function sendProposal(LiveSalesProposalRequest $request, StorefrontVisitor $visitor): JsonResponse
    {
        abort_unless($visitor->workspace_id === $this->workspaceId($request), 404);
        $proposal = $this->proposals->send($visitor, $request->user(), $request->validated());

        return response()->json(['data' => $this->proposals->present($proposal, true)], 201);
    }

    /** Sends the how-to-order guide or a payment method's tutorial as a chat card. */
    public function sendHelp(LiveSalesHelpRequest $request, StorefrontVisitor $visitor, StorefrontUrl $urls): JsonResponse
    {
        abort_unless($visitor->workspace_id === $this->workspaceId($request), 404);
        if ($request->validated('type') === 'how_to_order') {
            $meta = ['title' => __('How to order'), 'url' => $urls->path($visitor->workspace_id, 'how-to-order')];
            $body = __('Here is a short guide on how to place your order.');
        } else {
            $method = collect(StoreOrderSetting::paymentMethods($visitor->workspace_id, true))->firstWhere('id', $request->validated('method_id'));
            abort_unless($method, 422, __('Choose an available payment method.'));
            $meta = ['title' => __('How to pay with :method', ['method' => $method['name'] ?? '']), 'url' => ($method['help_url'] ?? '') ?: null, 'video_url' => ($method['video_url'] ?? '') ?: null];
            $body = __('Here is how to pay with :method. You pay on our secure checkout page — never share your card number, PIN or OTP in chat.', ['method' => $method['name'] ?? '']);
        }
        $message = $this->sales->agentSendHelp($visitor, $request->user(), $body, $meta);

        return response()->json(['message' => $this->sales->present($message, true)], 201);
    }

    public function sendChat(LiveSalesMessageRequest $request, StorefrontVisitor $visitor): JsonResponse
    {
        abort_unless($visitor->workspace_id === $this->workspaceId($request), 404);
        $message = $this->sales->agentSend($visitor, $request->user(), (string) $request->validated('body'), $request->file('file'), $request->boolean('voice'), $request->validated('seconds') === null ? null : $request->integer('seconds'));

        return response()->json(['message' => $this->sales->present($message)], 201);
    }

    public function chatTyping(Request $request, StorefrontVisitor $visitor): JsonResponse
    {
        abort_unless($visitor->workspace_id === $this->workspaceId($request), 404);
        $this->sales->typing($visitor, LiveSalesMessage::AGENT);

        return response()->json(['ok' => true]);
    }

    private function workspaceId(Request $request): int
    {
        return $this->workspaces->current($request->user())->id;
    }
}
