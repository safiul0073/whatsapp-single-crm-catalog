<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Models\User;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Models\LiveSalesCall;
use App\Modules\Commerce\Storefront\Models\LiveSalesChat;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * In-browser voice and video calls for live sales. Media flows peer to peer (WebRTC); this
 * service only rings, relays the offer/answer/ICE signals over Reverb and logs the call.
 */
class LiveSalesCallService
{
    /** Agents count as online for this long after their live visitors page last refreshed. */
    public const AGENT_ONLINE_SECONDS = 90;

    public function __construct(protected LiveStreamService $live) {}

    public function markAgentsOnline(int $workspaceId): void
    {
        Cache::put($this->onlineKey($workspaceId), true, self::AGENT_ONLINE_SECONDS);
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
        return $this->open($visitor, LiveSalesCall::INBOUND, $media, null);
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
        abort_unless($call->effectiveStatus() === LiveSalesCall::RINGING, 409, 'This call is no longer ringing.');
        $call->update(['status' => LiveSalesCall::DECLINED, 'ended_at' => now()]);
        $this->broadcastState($call);

        return $call;
    }

    public function end(LiveSalesCall $call): LiveSalesCall
    {
        $status = $call->effectiveStatus();
        if ($status === LiveSalesCall::ACCEPTED) {
            $call->update(['status' => LiveSalesCall::ENDED, 'ended_at' => now(), 'duration_seconds' => (int) $call->answered_at?->diffInSeconds(now())]);
        } elseif ($status === LiveSalesCall::RINGING || ($status === LiveSalesCall::MISSED && $call->status === LiveSalesCall::RINGING)) {
            $call->update(['status' => LiveSalesCall::MISSED, 'ended_at' => now()]);
        }
        $this->broadcastState($call);

        return $call;
    }

    /**
     * Relays one WebRTC signal to the other side. The agent always sends the offer.
     *
     * @param  array<string, mixed>  $payload
     */
    public function signal(LiveSalesCall $call, string $from, string $type, array $payload): void
    {
        abort_unless($call->effectiveStatus() === LiveSalesCall::ACCEPTED, 409, 'The call is not connected.');
        $visitor = $call->visitor;
        LiveSalesChatEvent::send($visitor->visitor_key, 'signal', ['call_id' => $call->id, 'from' => $from, 'type' => $type, 'payload' => (object) $payload]);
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
    }

    private function onlineKey(int $workspaceId): string
    {
        return 'live-sales:agents-online:'.$workspaceId;
    }
}
