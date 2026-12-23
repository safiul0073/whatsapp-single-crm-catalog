<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Models\User;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Storefront\Models\LiveSalesChat;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\NotificationTemplates\Notifications\MobileAlert;
use App\Modules\SystemNotifications\Services\SystemNotificationService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Sales alerts that need no one watching the live page: a cart left behind and an order still
 * waiting for payment. Each fires once per visitor session (or order), in the bell and as a push.
 */
class LiveSalesAlertService
{
    /** Older carts are history, not a lead worth a ping. */
    public const LOOKBACK_HOURS = 24;

    public function __construct(
        protected LiveSalesService $live,
        protected SystemNotificationService $notifications,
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
                $who = $this->who($state);
                $title = $state->checkout_status === 'checkout'
                    ? __(':who left checkout without ordering', ['who' => $who])
                    : __(':who left items in the cart', ['who' => $who]);
                $body = __(':count items, :total. Open the visitor to follow up.', [
                    'count' => $pieces,
                    'total' => $cart['currency'].' '.$cart['total'],
                ]);
                $this->notify($state, $title, $body, 'cart_abandoned');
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
                if (! $claimed || ! $state->order) {
                    return;
                }
                $order = $state->order;
                $title = __('Order :number is waiting for payment', ['number' => $order->number]);
                $body = __(':who placed it :minutes min ago (:total). A reminder in the chat often closes the sale.', [
                    'who' => $this->who($state),
                    'minutes' => (int) $order->created_at->diffInMinutes($now),
                    'total' => $order->currency.' '.OrderMoney::decimal(OrderMoney::minor($order->total, 2), 2),
                ]);
                $this->notify($state, $title, $body, 'payment_pending');
                $sent++;
            });

        return $sent;
    }

    protected function notify(LiveSalesVisitorState $state, string $title, string $body, string $type): void
    {
        $url = route('user.commerce.visitors.live-page');
        foreach ($this->recipients($state) as $user) {
            try {
                $this->notifications->send($user, ['title' => $title, 'body' => $body, 'icon' => 'ph-handshake', 'url' => $url], 'commerce');
                if ($user->deviceTokens()->exists()) {
                    $user->notify(new MobileAlert($title, $body, ['type' => 'live_sales_'.$type, 'visitor_id' => (string) $state->visitor_id], (int) $state->workspace_id));
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * The agent who already talked to this visitor knows the context; otherwise the store owner.
     *
     * @return list<User>
     */
    protected function recipients(LiveSalesVisitorState $state): array
    {
        $agentId = LiveSalesChat::query()->where('visitor_id', $state->visitor_id)->value('agent_user_id');
        $user = $agentId ? User::query()->find($agentId) : null;
        $user ??= Workspace::query()->find($state->workspace_id)?->owner;

        return $user ? [$user] : [];
    }

    protected function who(LiveSalesVisitorState $state): string
    {
        return $state->visitor?->customer?->contact?->name ?: __('A visitor');
    }
}
