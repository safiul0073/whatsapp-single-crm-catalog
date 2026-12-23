<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Models\User;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Storefront\Models\LiveSalesCall;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesProposal;
use App\Modules\Currencies\Models\Currency;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Live sales results for a period: who the team reached, how, and the assisted orders that
 * followed, with revenue converted to USD at the Currencies module's exchange rates.
 */
class LiveSalesDashboardService
{
    public const REPORT_CURRENCY = 'USD';

    /**
     * @return array{totals: array<string, int|float|string>, agents: Collection<int, array<string, mixed>>, unconverted: int, usd_ready: bool}
     */
    public function report(int $workspaceId, CarbonInterface $from, CarbonInterface $to): array
    {
        $messages = LiveSalesMessage::query()
            ->join('commerce_live_sales_chats as chats', 'chats.id', '=', 'commerce_live_sales_messages.chat_id')
            ->where('chats.workspace_id', $workspaceId)
            ->whereBetween('commerce_live_sales_messages.created_at', [$from, $to])
            ->get(['commerce_live_sales_messages.chat_id', 'commerce_live_sales_messages.sender', 'commerce_live_sales_messages.user_id', 'commerce_live_sales_messages.created_at', 'chats.visitor_id']);
        $agentMessages = $messages->where('sender', LiveSalesMessage::AGENT);
        $firstAgentAt = $agentMessages->groupBy('chat_id')->map(fn (Collection $rows) => $rows->min('created_at'));
        // A reply is a customer message after the team's first message in that chat.
        $repliedChats = $messages->where('sender', LiveSalesMessage::CUSTOMER)
            ->filter(fn ($m): bool => $firstAgentAt->has($m->chat_id) && $m->created_at >= $firstAgentAt->get($m->chat_id))
            ->pluck('chat_id')->unique();

        $calls = LiveSalesCall::query()->where('workspace_id', $workspaceId)->whereBetween('created_at', [$from, $to])->get();
        $offers = LiveSalesProposal::query()->where('workspace_id', $workspaceId)->whereBetween('created_at', [$from, $to])->get();
        $orders = LiveSalesProposal::query()
            ->where('commerce_live_sales_proposals.workspace_id', $workspaceId)
            ->where('commerce_live_sales_proposals.status', LiveSalesProposal::ORDERED)
            ->join('commerce_orders as orders', 'orders.id', '=', 'commerce_live_sales_proposals.order_id')
            ->whereBetween('orders.created_at', [$from, $to])
            ->where('orders.status', '!=', 'cancelled')
            ->get(['commerce_live_sales_proposals.agent_user_id', 'commerce_live_sales_proposals.visitor_id', 'orders.id as order_id', 'orders.total', 'orders.currency', 'orders.payment_state']);

        $rates = Currency::query()->pluck('exchange_rate', 'code')->map(fn ($rate): float => (float) $rate);
        $usdRate = (float) ($rates->get(self::REPORT_CURRENCY) ?? 0);
        $unconverted = 0;
        $orders = $orders->unique('order_id')->map(function ($row) use ($rates, $usdRate, &$unconverted) {
            $rate = (float) ($rates->get(strtoupper((string) $row->currency)) ?? 0);
            if ($rate <= 0 || $usdRate <= 0) {
                $unconverted++;
            }
            $row->usd_minor = $rate > 0 && $usdRate > 0 ? OrderMoney::minor(((float) $row->total / $rate) * $usdRate) : 0;

            return $row;
        });

        // Everyone the team reached first, by message or by a call they placed or answered.
        $contacted = $agentMessages->pluck('visitor_id')
            ->merge($calls->filter(fn (LiveSalesCall $c): bool => $c->direction === LiveSalesCall::OUTBOUND || $c->answered_at !== null)->pluck('visitor_id'))
            ->unique();

        $totals = $this->row(
            $contacted->count(),
            $agentMessages->pluck('chat_id')->unique()->count(),
            $repliedChats->count(),
            $calls,
            $offers,
            $orders,
        );

        $agentIds = $agentMessages->pluck('user_id')->merge($calls->pluck('agent_user_id'))->merge($offers->pluck('agent_user_id'))->merge($orders->pluck('agent_user_id'))->filter()->unique();
        $names = User::query()->whereIn('id', $agentIds)->get()->mapWithKeys(fn (User $user): array => [$user->id => $user->name]);
        $agents = $agentIds->map(function (int $agentId) use ($agentMessages, $repliedChats, $calls, $offers, $orders, $names): array {
            $mine = $agentMessages->where('user_id', $agentId);
            $myCalls = $calls->where('agent_user_id', $agentId);
            $reached = $mine->pluck('visitor_id')->merge($myCalls->pluck('visitor_id'))->unique();
            $chatIds = $mine->pluck('chat_id')->unique();

            return ['id' => $agentId, 'name' => (string) ($names->get($agentId) ?? __('Removed user'))] + $this->row(
                $reached->count(),
                $chatIds->count(),
                $repliedChats->intersect($chatIds)->count(),
                $myCalls,
                $offers->where('agent_user_id', $agentId),
                $orders->where('agent_user_id', $agentId),
            );
        })->sortByDesc('revenue_minor')->values();

        return ['totals' => $totals, 'agents' => $agents, 'unconverted' => $unconverted, 'usd_ready' => $usdRate > 0];
    }

    /**
     * @param  Collection<int, LiveSalesCall>  $calls
     * @param  Collection<int, LiveSalesProposal>  $offers
     * @param  Collection<int, mixed>  $orders
     * @return array<string, int|float|string>
     */
    private function row(int $contacted, int $messaged, int $replied, Collection $calls, Collection $offers, Collection $orders): array
    {
        $revenueMinor = (int) $orders->sum('usd_minor');
        $answered = $calls->filter(fn (LiveSalesCall $c): bool => $c->answered_at !== null);

        return [
            'contacted' => $contacted,
            'messaged' => $messaged,
            'replied' => $replied,
            'reply_rate' => $messaged > 0 ? round($replied / $messaged * 100, 1) : 0.0,
            'calls' => $calls->count(),
            'calls_answered' => $answered->count(),
            'call_minutes' => (int) round($answered->sum('duration_seconds') / 60),
            'offers' => $offers->count(),
            'offers_accepted' => $offers->whereIn('status', [LiveSalesProposal::ACCEPTED, LiveSalesProposal::ORDERED])->count(),
            'orders' => $orders->count(),
            'orders_paid' => $orders->where('payment_state', 'paid')->count(),
            'revenue_minor' => $revenueMinor,
            'revenue' => OrderMoney::decimal($revenueMinor),
            'conversion' => $contacted > 0 ? round($orders->pluck('visitor_id')->unique()->count() / $contacted * 100, 1) : 0.0,
        ];
    }
}
