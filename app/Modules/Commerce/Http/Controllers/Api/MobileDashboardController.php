<?php

namespace App\Modules\Commerce\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Services\LiveSalesCallService;
use App\Modules\Commerce\Storefront\Services\VisitorAnalyticsService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The owner app's home screen: today's sales, what waits for payment, and who is on the store. */
class MobileDashboardController extends Controller
{
    /** Orders that count as a sale once paid, as on the customers page. */
    private const SOLD_STATUSES = ['paid', 'processing', 'packed', 'shipped', 'completed'];

    private const NEW_STATUSES = ['requested', 'needs_details', 'quoted', 'awaiting_payment'];

    public function summary(Request $request, VisitorAnalyticsService $analytics, LiveSalesCallService $calls): JsonResponse
    {
        abort_unless($request->user()->can('commerce.orders.view'), 403);
        $workspaceId = (int) $request->attributes->get('mobile_workspace_id');
        $timezone = Workspace::query()->whereKey($workspaceId)->value('timezone') ?: (string) config('app.timezone');
        $settings = StoreOrderSetting::forWorkspace($workspaceId);
        $currency = (string) $settings->currency;
        $precision = $settings->precision();
        $today = now($timezone)->startOfDay();
        $orders = fn () => Order::query()->where('workspace_id', $workspaceId)->where('currency', $currency);

        $paidToday = $orders()->whereIn('status', self::SOLD_STATUSES)
            ->whereBetween('paid_at', [$today->copy()->utc(), $today->copy()->endOfDay()->utc()])
            ->get(['id', 'total', 'paid_at']);
        $hourly = array_fill(0, 24, 0);
        foreach ($paidToday as $order) {
            $hourly[(int) $order->paid_at->copy()->setTimezone($timezone)->format('G')] += OrderMoney::minor((string) $order->total, $precision);
        }
        $paidYesterday = $orders()->whereIn('status', self::SOLD_STATUSES)
            ->whereBetween('paid_at', [$today->copy()->subDay()->utc(), $today->copy()->subDay()->endOfDay()->utc()])
            ->pluck('total')
            ->sum(fn ($total): int => OrderMoney::minor((string) $total, $precision));
        $unpaid = $orders()->where('status', 'awaiting_payment')->pluck('total');
        $canSeeLive = $request->user()->canAny(['commerce.live-sales.view', 'commerce.customers.view']);

        return response()->json(['data' => [
            'currency' => $currency,
            'precision' => $precision,
            'timezone' => $timezone,
            'date' => $today->toDateString(),
            'sales' => [
                'total' => OrderMoney::decimal(array_sum($hourly), $precision),
                'orders' => $paidToday->count(),
                'yesterday_total' => OrderMoney::decimal($paidYesterday, $precision),
                'hourly' => collect($hourly)->map(fn (int $minor, int $hour): array => ['hour' => $hour, 'total' => OrderMoney::decimal($minor, $precision)])->values(),
            ],
            'unpaid' => [
                'total' => OrderMoney::decimal($unpaid->sum(fn ($total): int => OrderMoney::minor((string) $total, $precision)), $precision),
                'orders' => $unpaid->count(),
            ],
            'new_orders' => [
                'today' => Order::query()->where('workspace_id', $workspaceId)->whereBetween('created_at', [$today->copy()->utc(), $today->copy()->endOfDay()->utc()])->count(),
                'open' => Order::query()->where('workspace_id', $workspaceId)->whereIn('status', self::NEW_STATUSES)->count(),
            ],
            'live' => $canSeeLive ? [
                'visitors' => $analytics->live($workspaceId)->count(),
                'unread_chats' => $this->unreadChats($workspaceId, $request),
                'agents_online' => $calls->agentsOnline($workspaceId),
            ] : null,
        ]]);
    }

    /** Unread customer messages in the live chat; zero for staff who cannot read it. */
    private function unreadChats(int $workspaceId, Request $request): int
    {
        if (! $request->user()->can('commerce.live-sales.view')) {
            return 0;
        }

        return LiveSalesMessage::query()
            ->join('commerce_live_sales_chats as c', 'c.id', '=', 'commerce_live_sales_messages.chat_id')
            ->join('commerce_storefront_visitors as v', 'v.id', '=', 'c.visitor_id')
            ->where('v.workspace_id', $workspaceId)
            ->where('commerce_live_sales_messages.sender', LiveSalesMessage::CUSTOMER)
            ->whereNull('commerce_live_sales_messages.seen_at')
            ->count();
    }
}
