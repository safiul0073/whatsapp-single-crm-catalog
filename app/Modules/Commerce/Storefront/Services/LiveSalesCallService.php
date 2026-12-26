<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Models\User;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Events\LiveSalesRingEvent;
use App\Modules\Commerce\Storefront\Jobs\SendLiveSalesAlert;
use App\Modules\Commerce\Storefront\Models\LiveSalesCall;
use App\Modules\Commerce\Storefront\Models\LiveSalesChat;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * In-browser voice and video calls for live sales. Media flows peer to peer (WebRTC); this
 * service only rings, relays the offer/answer/ICE signals over Reverb and logs the call.
 */
class LiveSalesCallService
{
    /** A signal the other side has not fetched by then is of no use. */
    public const SIGNAL_SECONDS = 120;

    /** Agents count as online for this long after one of their open pages last checked for calls. */
    public const AGENT_ONLINE_SECONDS = 90;

    /** Calls one shopper can place in an hour. */
    public const CALLS_PER_HOUR = 10;

    public function __construct(protected LiveStreamService $live) {}

    public function markAgentsOnline(int $workspaceId): void
    {
        Cache::put($this->onlineKey($workspaceId), true, self::AGENT_ONLINE_SECONDS);
    }

    /** The owner went offline in the app; any open owner page marks the team online again. */
    public function markAgentsOffline(int $workspaceId): void
    {
        Cache::forget($this->onlineKey($workspaceId));
    }

    public function agentsOnline(int $workspaceId): bool
    {
        return (bool) Cache::get($this->onlineKey($workspaceId), false);
    }

    /**
     * STUN plus TURN. With a coturn shared secret (`use-auth-secret`) each caller gets a
     * short-lived username/credential pair; otherwise the store's live shopping ICE servers are used.
     *
     * @return list<array<string, mixed>>
     */
    public function iceServers(int $workspaceId, int $visitorId): array
    {
        $urls = preg_split('/[\s,]+/', (string) config('commerce.live_sales.turn_urls'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $secret = (string) config('commerce.live_sales.turn_secret');
        if ($urls !== [] && $secret !== '') {
            $username = (time() + max(60, (int) config('commerce.live_sales.turn_ttl', 3600))).':ls'.$visitorId;

            return [
                ...LiveStreamService::DEFAULT_ICE_SERVERS,
                ['urls' => $urls, 'username' => $username, 'credential' => base64_encode(hash_hmac('sha1', $username, $secret, true))],
            ];
        }

        return array_values((array) ($this->live->settings($workspaceId)['ice_servers'] ?? LiveStreamService::DEFAULT_ICE_SERVERS));
    }

    public function current(StorefrontVisitor $visitor): ?LiveSalesCall
    {
        $call = LiveSalesCall::query()->where('visitor_id', $visitor->id)->latest('id')->first();

        return $call?->isLive() ? $call : null;
    }

    /** The agent rings the visitor. */
    public function call(StorefrontVisitor $visitor, User $agent, string $media): LiveSalesCall
    {
        return $this->open($visitor, LiveSalesCall::OUTBOUND, $media, $agent->id);
    }

    /** The visitor asks the sales team to call; every agent on the live page sees it ring. */
    public function request(StorefrontVisitor $visitor, string $media): LiveSalesCall
    {
        $key = 'live-chat-calls:'.$visitor->id;
        abort_if(RateLimiter::tooManyAttempts($key, self::CALLS_PER_HOUR), 429, __('You have called several times. Please send a message instead.'));
        $call = $this->open($visitor, LiveSalesCall::INBOUND, $media, null);
        RateLimiter::hit($key, 3600);
        SendLiveSalesAlert::dispatch('call', $visitor->id, $call->id);

        return $call;
    }

    public function accept(LiveSalesCall $call, ?User $agent = null): LiveSalesCall
    {
        return DB::transaction(function () use ($call, $agent): LiveSalesCall {
            $locked = LiveSalesCall::query()->lockForUpdate()->findOrFail($call->id);
            abort_unless($locked->effectiveStatus() === LiveSalesCall::RINGING, 409, 'This call is no longer ringing.');
            $locked->update(['status' => LiveSalesCall::ACCEPTED, 'answered_at' => now(), 'agent_user_id' => $locked->agent_user_id ?? $agent?->id]);
            $this->broadcastState($locked);

            return $locked;
        });
    }

    public function decline(LiveSalesCall $call): LiveSalesCall
    {
        return DB::transaction(function () use ($call): LiveSalesCall {
            $locked = LiveSalesCall::query()->lockForUpdate()->findOrFail($call->id);
            abort_unless($locked->effectiveStatus() === LiveSalesCall::RINGING, 409, 'This call is no longer ringing.');
            $locked->update(['status' => LiveSalesCall::DECLINED, 'ended_at' => now()]);
            $this->broadcastState($locked);

            return $locked;
        });
    }

    public function end(LiveSalesCall $call): LiveSalesCall
    {
        $status = $call->effectiveStatus();
        if ($call->status === LiveSalesCall::ACCEPTED) {
            // A call both sides left ended when they were last heard from.
            $endedAt = $status === LiveSalesCall::ACCEPTED ? now() : $call->updated_at;
            $call->update(['status' => LiveSalesCall::ENDED, 'ended_at' => $endedAt, 'duration_seconds' => (int) $call->answered_at?->diffInSeconds($endedAt)]);
        } elseif ($status === LiveSalesCall::RINGING || ($status === LiveSalesCall::MISSED && $call->status === LiveSalesCall::RINGING)) {
            $call->update(['status' => LiveSalesCall::MISSED, 'ended_at' => now()]);
        }
        $this->broadcastState($call);

        return $call;
    }

    /** Keeps an answered call open and tells this side its state when the socket is down. */
    public function ping(LiveSalesCall $call): LiveSalesCall
    {
        if ($call->effectiveStatus() === LiveSalesCall::ACCEPTED) {
            $call->touch();
        }

        return $call;
    }

    /**
     * One side lost the connection or reloaded the page. The other side is told, and the agent
     * sends a new offer.
     */
    public function rejoin(LiveSalesCall $call, string $from): LiveSalesCall
    {
        abort_unless($call->effectiveStatus() === LiveSalesCall::ACCEPTED, 409, 'This call has ended.');
        $call->touch();
        $this->relay($call, $from, 'restart', []);

        return $call;
    }

    /**
     * Customers calling this store right now, for the ring shown on every owner page.
     *
     * @return list<array<string, mixed>>
     */
    public function ringing(int $workspaceId): array
    {
        return LiveSalesCall::query()->with('visitor.customer.contact')
            ->where('workspace_id', $workspaceId)
            ->where('status', LiveSalesCall::RINGING)->where('direction', LiveSalesCall::INBOUND)
            ->where('created_at', '>=', now()->subSeconds((int) config('commerce.live_sales.ring_seconds', 45)))
            ->oldest('id')->limit(5)->get()
            ->filter(fn (LiveSalesCall $call): bool => $call->visitor !== null)
            ->map(fn (LiveSalesCall $call): array => $this->present($call) + [
                'visitor_id' => $call->visitor_id,
                'name' => $call->visitor->customer?->contact?->name ?: __('Guest').' #'.$call->visitor_id,
            ])->values()->all();
    }

    /**
     * Relays one WebRTC signal to the other side. The agent always sends the offer.
     *
     * @param  array<string, mixed>  $payload
     */
    public function signal(LiveSalesCall $call, string $from, string $type, array $payload): void
    {
        abort_unless($call->effectiveStatus() === LiveSalesCall::ACCEPTED, 409, 'The call is not connected.');
        if (isset($payload['sdp'])) {
            // Request text is trimmed, but browsers refuse a description without its last line break.
            $payload['sdp'] = rtrim($payload['sdp'])."\r\n";
        }
        $this->relay($call, $from, $type, $payload);
    }

    /**
     * The WebRTC signals one side has sent since number $after.
     *
     * @return list<array{n: int, type: string, payload: object}>
     */
    public function signals(LiveSalesCall $call, string $from, int $after): array
    {
        $last = $this->lastSignal($call, $from);

        return collect($after < $last ? range($after + 1, $last) : [])
            ->map(fn (int $n): ?array => Cache::get($this->signalKey($call, $from).':'.$n))
            ->filter()->map(fn (array $signal): array => [...$signal, 'payload' => (object) $signal['payload']])->values()->all();
    }

    /** The newest signal's number, so a side that comes back skips what was sent before. */
    public function lastSignal(LiveSalesCall $call, string $from): int
    {
        return (int) Cache::get($this->signalKey($call, $from), 0);
    }

    /**
     * Keeps the signal for the other side to fetch. The socket only says that one is waiting: a
     * video offer is bigger than sockets carry, some in-app browsers have none, and its channel
     * is public.
     *
     * @param  array<string, mixed>  $payload
     */
    private function relay(LiveSalesCall $call, string $from, string $type, array $payload): void
    {
        $key = $this->signalKey($call, $from);
        Cache::lock($key.':lock', 5)->block(3, function () use ($call, $from, $key, $type, $payload): void {
            $n = $this->lastSignal($call, $from) + 1;
            Cache::put($key.':'.$n, ['n' => $n, 'type' => $type, 'payload' => $payload], self::SIGNAL_SECONDS);
            Cache::put($key, $n, now()->addDay());
        });
        LiveSalesChatEvent::send($call->visitor->visitor_key, 'signal', ['call_id' => $call->id, 'from' => $from, 'type' => $type]);
    }

    private function signalKey(LiveSalesCall $call, string $from): string
    {
        return "live-call:{$call->id}:{$from}";
    }

    /**
     * @return array<string, mixed>
     */
    public function present(LiveSalesCall $call): array
    {
        return [
            'id' => $call->id,
            'direction' => $call->direction,
            'media' => $call->media,
            'status' => $call->effectiveStatus(),
            'answered_at' => $call->answered_at?->toIso8601String(),
            'duration' => $call->duration_seconds,
            'ring_seconds' => (int) config('commerce.live_sales.ring_seconds', 45),
        ];
    }

    private function open(StorefrontVisitor $visitor, string $direction, string $media, ?int $agentId): LiveSalesCall
    {
        return DB::transaction(function () use ($visitor, $direction, $media, $agentId): LiveSalesCall {
            // Both sides can press call at the same moment; the second one waits here and is refused.
            StorefrontVisitor::query()->whereKey($visitor->id)->lockForUpdate()->first();
            LiveSalesCall::query()->where('visitor_id', $visitor->id)->where('status', LiveSalesCall::ACCEPTED)->get()
                ->filter(fn (LiveSalesCall $old): bool => ! $old->isLive())->each(fn (LiveSalesCall $old) => $this->end($old));
            abort_if($this->current($visitor) !== null, 409, 'A call with this visitor is already in progress.');
            $chat = LiveSalesChat::query()->firstOrCreate(['visitor_id' => $visitor->id], ['workspace_id' => $visitor->workspace_id]);
            $chat->forceFill(array_filter(['agent_user_id' => $agentId, 'status' => 'open', 'last_message_at' => now()], fn ($v): bool => $v !== null))->save();
            $call = LiveSalesCall::query()->create([
                'workspace_id' => $visitor->workspace_id,
                'chat_id' => $chat->id,
                'visitor_id' => $visitor->id,
                'agent_user_id' => $agentId,
                'direction' => $direction,
                'media' => $media,
                'status' => LiveSalesCall::RINGING,
            ]);
            $this->broadcastState($call);

            return $call;
        });
    }

    private function broadcastState(LiveSalesCall $call): void
    {
        $key = $call->visitor?->visitor_key;
        if ($key) {
            LiveSalesChatEvent::send($key, 'call', ['call' => $this->present($call)]);
        }
        if ($call->direction === LiveSalesCall::INBOUND) {
            LiveSalesRingEvent::send((int) $call->workspace_id);
        }
    }

    private function onlineKey(int $workspaceId): string
    {
        return 'live-sales:agents-online:'.$workspaceId;
    }
}
