<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Models\User;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Storefront\Events\LiveSalesRingEvent;
use App\Modules\Commerce\Storefront\Jobs\SendLiveSalesAlert;
use App\Modules\Commerce\Storefront\Models\LiveSalesCall;
use App\Modules\Commerce\Storefront\Models\LiveSalesChat;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\NotificationTemplates\Services\OwnerAlertService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Services\WorkspacePermissionResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Tells the team what customers do in the store while no one is watching the live page: who came
 * back, who wrote or called, and who got stuck or left without paying. Each fires once.
 */
class LiveSalesAlertService
{
    /** Older carts are history, not a lead worth a ping. */
    public const LOOKBACK_HOURS = 24;

    public function __construct(
        protected LiveSalesService $live,
        protected OwnerAlertService $alerts,
        protected WorkspacePermissionResolver $permissions,
    ) {}

    /** @return array{abandoned: int, payment_pending: int} */
    public function sweep(?Carbon $now = null): array
    {
        $now ??= now();

        return ['abandoned' => $this->abandonedCarts($now), 'payment_pending' => $this->pendingPayments($now)];
    }

    protected function abandonedCarts(Carbon $now): int
    {
        $quietSince = $now->copy()->subMinutes(max(5, (int) config('commerce.live_sales.abandon_minutes', 30)));
        $sent = 0;
        LiveSalesVisitorState::query()->with(['visitor.customer.contact'])
            ->whereIn('checkout_status', ['cart', 'checkout'])
            ->whereNotNull('cart_id')
            ->whereNull('abandoned_alerted_at')
            ->whereBetween('updated_at', [$now->copy()->subHours(self::LOOKBACK_HOURS), $quietSince])
            ->eachById(function (LiveSalesVisitorState $state) use (&$sent, $now): void {
                // Claim first, so an overlapping run or a failed push never alerts twice.
                $claimed = LiveSalesVisitorState::query()->whereKey($state->id)->whereNull('abandoned_alerted_at')
                    ->update(['abandoned_alerted_at' => $now, 'checkout_status' => 'abandoned', 'updated_at' => $state->updated_at]);
                if (! $claimed || ! $state->visitor) {
                    return;
                }
                $cart = $this->live->cartSnapshot($state->visitor);
                if (! $cart || $cart['completed'] || $cart['items'] === []) {
                    return;
                }
                $pieces = array_sum(array_column($cart['items'], 'quantity'));
                $who = $this->whoLeft($state->visitor);
                $title = $state->checkout_status === 'checkout'
                    ? __(':who left checkout without ordering', ['who' => $who])
                    : __(':who left items in the cart', ['who' => $who]);
                $body = __(':count items, :total. Open the visitor to follow up.', [
                    'count' => $pieces,
                    'total' => $cart['currency'].' '.$cart['total'],
                ]);
                $this->notify($state->visitor, $title, $body, 'cart_abandoned', 'cart_left');
                $sent++;
            });

        return $sent;
    }

    protected function pendingPayments(Carbon $now): int
    {
        $placedBefore = $now->copy()->subMinutes(max(5, (int) config('commerce.live_sales.payment_alert_minutes', 30)));
        $sent = 0;
        LiveSalesVisitorState::query()->with(['visitor.customer.contact', 'order'])
            ->whereNotNull('order_id')
            ->whereNull('payment_alerted_at')
            ->whereHas('order', fn ($order) => $order->where('payment_state', 'unpaid')
                ->whereNotIn('status', ['cancelled', 'canceled'])
                ->whereBetween('created_at', [$now->copy()->subHours(self::LOOKBACK_HOURS), $placedBefore]))
            ->eachById(function (LiveSalesVisitorState $state) use (&$sent, $now): void {
                $claimed = LiveSalesVisitorState::query()->whereKey($state->id)->whereNull('payment_alerted_at')
                    ->update(['payment_alerted_at' => $now, 'updated_at' => $state->updated_at]);
                if (! $claimed || ! $state->order || ! $state->visitor) {
                    return;
                }
                $order = $state->order;
                $title = __('Order :number is waiting for payment', ['number' => $order->number]);
                $body = __(':who placed it :minutes min ago (:total). A reminder in the chat often closes the sale.', [
                    'who' => $this->whoLeft($state->visitor),
                    'minutes' => (int) $order->created_at->diffInMinutes($now),
                    'total' => $order->currency.' '.OrderMoney::decimal(OrderMoney::minor($order->total, 2), 2),
                ]);
                $this->notify($state->visitor, $title, $body, 'payment_pending', 'cart_left');
                $sent++;
            });

        return $sent;
    }

    /** Customers still online who have been at checkout a while without ordering. */
    public function stuckCheckouts(?Carbon $now = null): int
    {
        $now ??= now();
        $sent = 0;
        LiveSalesVisitorState::query()->with(['visitor.customer.contact'])
            ->where('checkout_status', 'checkout')
            ->whereNull('stuck_alerted_at')
            ->where('checkout_started_at', '<=', $now->copy()->subMinutes(max(1, (int) config('commerce.live_sales.stuck_minutes', 5))))
            ->whereHas('visitor', fn ($visitor) => $visitor->where('last_seen_at', '>=', $now->copy()->subMinutes(2)))
            ->eachById(function (LiveSalesVisitorState $state) use (&$sent, $now): void {
                $claimed = LiveSalesVisitorState::query()->whereKey($state->id)->whereNull('stuck_alerted_at')
                    ->update(['stuck_alerted_at' => $now, 'updated_at' => $state->updated_at]);
                if (! $claimed || ! $state->visitor) {
                    return;
                }
                $cart = $this->live->cartSnapshot($state->visitor);
                $this->notify($state->visitor, __(':who is stuck at checkout', ['who' => $this->who($state->visitor)]), $cart && ! $cart['completed']
                    ? __('In the cart: :total. Offer help while they are still online.', ['total' => $cart['currency'].' '.$cart['total']])
                    : __('Offer help while they are still online.'), 'checkout_stuck', 'checkout_stuck');
                $sent++;
            });

        return $sent;
    }

    /** Notices what changed since the visitor was last heard from, and queues the alerts for it. */
    public function track(StorefrontVisitor $visitor, LiveSalesVisitorState $state, bool $newSession, ?string $previousStatus): void
    {
        if ($visitor->device === 'bot') {
            return;
        }
        if ($visitor->customer_id && ($newSession || $visitor->wasChanged('customer_id'))) {
            // One alert a visit, whichever of their devices the customer uses.
            if (Cache::add('live-sales:back:'.$visitor->customer_id, true, now()->addMinutes(LiveSalesService::SESSION_GAP_MINUTES))) {
                SendLiveSalesAlert::dispatch('customer_back', $visitor->id);
            }
        } elseif ($newSession && $state->wasRecentlyCreated && $visitor->first_seen_at?->gte(now()->subMinute())) {
            SendLiveSalesAlert::dispatch('visitor_new', $visitor->id);
        }
        $hadCart = in_array($previousStatus, ['cart', 'checkout', 'abandoned'], true);
        if (! $hadCart && in_array($state->checkout_status, ['cart', 'checkout'], true)
            && Cache::add('live-sales:cart:'.$state->cart_id, true, now()->addDay())) {
            SendLiveSalesAlert::dispatch('cart', $visitor->id);
        }
    }

    /** Sends a queued alert, unless what it is about has been dealt with meanwhile. */
    public function deliver(string $type, int $visitorId, ?int $subjectId = null): void
    {
        $visitor = StorefrontVisitor::query()->with('customer.contact.tags')->find($visitorId);
        if (! $visitor) {
            return;
        }
        $who = $this->who($visitor);
        match ($type) {
            'message' => $this->messageAlert($visitor, $who, (int) $subjectId),
            'call' => $this->callAlert($visitor, $who, (int) $subjectId),
            'customer_back' => $this->isVip($visitor)
                ? $this->notify($visitor, __(':who (VIP) is online', ['who' => $who]), $this->where($visitor), 'vip_online', 'vip_online')
                : $this->notify($visitor, __(':who is back in your store', ['who' => $who]), $this->where($visitor), 'customer_back', 'customer_back'),
            'visitor_new' => $this->notify($visitor, __('New visitor in your store'), $this->where($visitor), 'visitor_new', 'visitor_new'),
            'cart' => $this->cartAlert($visitor, $who),
            default => null,
        };
    }

    protected function messageAlert(StorefrontVisitor $visitor, string $who, int $messageId): void
    {
        $message = LiveSalesMessage::query()->find($messageId);
        if (! $message || $message->seen_at) {
            return;
        }
        // Several messages in a row are one alert until somebody reads them.
        $firstUnread = LiveSalesMessage::query()->where('chat_id', $message->chat_id)->where('sender', LiveSalesMessage::CUSTOMER)->whereNull('seen_at')->min('id');
        if (! Cache::add('live-sales:unread:'.$firstUnread, true, now()->addDay())) {
            return;
        }
        $body = trim((string) $message->body) !== '' ? Str::limit((string) $message->body, 140) : __('Sent a file');
        $this->notify($visitor, __('New message from :who', ['who' => $who]), $body, 'message', 'message');
    }

    protected function callAlert(StorefrontVisitor $visitor, string $who, int $callId): void
    {
        $call = LiveSalesCall::query()->find($callId);
        if (! $call || $call->effectiveStatus() !== LiveSalesCall::RINGING) {
            return;
        }
        $title = $call->media === 'video' ? __(':who is video calling', ['who' => $who]) : __(':who is calling', ['who' => $who]);
        $this->notify($visitor, $title, __('Tap to answer.'), 'call', 'call', ['answer' => $call->id]);
    }

    protected function cartAlert(StorefrontVisitor $visitor, string $who): void
    {
        $cart = $this->live->cartSnapshot($visitor);
        if (! $cart || $cart['completed'] || $cart['items'] === []) {
            return;
        }
        $names = collect($cart['items'])->pluck('name')->unique();
        $body = $names->take(2)->implode(', ').($names->count() > 2 ? ' +'.($names->count() - 2) : '').' · '.$cart['currency'].' '.$cart['total'];
        $this->notify($visitor, __(':who started a cart', ['who' => $who]), $body, 'cart', 'cart');
    }

    protected function isVip(StorefrontVisitor $visitor): bool
    {
        $slugs = array_map(fn (string $name): string => Str::slug($name), (array) config('commerce.live_sales.vip_categories', []));

        return (bool) $visitor->customer?->contact?->tags->contains(fn ($tag): bool => in_array($tag->slug, $slugs, true));
    }

    protected function where(StorefrontVisitor $visitor): string
    {
        $path = LiveSalesVisitorState::query()->where('visitor_id', $visitor->id)->value('current_path');

        return implode(' · ', array_filter([$visitor->city, $visitor->country_name ?: $visitor->country_code, $path]));
    }

    /**
     * @param  array<string, int>  $query
     */
    protected function notify(StorefrontVisitor $visitor, string $title, string $body, string $event, string $alert, array $query = []): void
    {
        $url = route('user.commerce.live-chat.index', ['visitor' => $visitor->id] + $query);
        $sent = false;
        foreach ($this->recipients($visitor, $alert === 'call') as $user) {
            $sent = (bool) rescue(fn (): bool => $this->alerts->send($user, $alert, ['title' => $title, 'body' => $body, 'url' => $url],
                ['type' => 'live_sales_'.$event, 'visitor_id' => (string) $visitor->id], $visitor->workspace_id), false) || $sent;
        }
        if ($sent) {
            // Open owner pages look for the alert now instead of at their next check.
            LiveSalesRingEvent::send($visitor->workspace_id);
        }
    }

    /**
     * The agent who already talked to this visitor knows the context; otherwise the store owner.
     * A call goes to both, because it cannot wait. Someone who left the team, or may no longer see
     * the live chat, is told nothing.
     *
     * @return Collection<int, User>
     */
    protected function recipients(StorefrontVisitor $visitor, bool $both = false): Collection
    {
        $agentId = LiveSalesChat::query()->where('visitor_id', $visitor->id)->value('agent_user_id');
        $workspace = Workspace::query()->find($visitor->workspace_id);
        $agent = $agentId ? User::query()->find($agentId) : null;
        if ($agent && ! ($workspace && $this->permissions->canIn($workspace, $agent, 'commerce.live-sales.view'))) {
            $agent = null;
        }
        $owner = $agent && ! $both ? null : $workspace?->owner;

        return collect([$agent, $owner])->filter()->unique('id')->values();
    }

    protected function whoLeft(StorefrontVisitor $visitor): string
    {
        return $visitor->customer?->contact?->name ?: __('A visitor');
    }

    protected function who(StorefrontVisitor $visitor): string
    {
        return $visitor->customer?->contact?->name ?: __('Guest').' #'.$visitor->id;
    }
}
