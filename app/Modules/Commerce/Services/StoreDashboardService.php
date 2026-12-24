<?php

namespace App\Modules\Commerce\Services;

use App\Models\User;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderItem;
use App\Modules\Commerce\Models\OrderPayment;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\LiveSalesChat;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\Commerce\Storefront\Models\OrderEditRequest;
use App\Modules\Commerce\Storefront\Models\RefundRequest;
use App\Modules\Commerce\Storefront\Services\VisitorAnalyticsService;
use App\Modules\Contacts\Services\ContactService;
use App\Modules\Currencies\Models\Currency;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;

/**
 * Figures for the store owner's home dashboard. Sales count every placed order, paid or not;
 * money is shown in the store currency, and each block is only built for users allowed to see it.
 */
class StoreDashboardService
{
    /** @var array<string, int> Ranges in days, counting today. */
    public const RANGES = ['today' => 1, '7d' => 7, '30d' => 30, '90d' => 90];

    /** Orders in these statuses were never placed or no longer count. */
    public const NOT_PLACED = ['draft', 'cancelled'];

    private const READY_STATUSES = ['paid', 'processing', 'packed'];

    private string $currency = 'USD';

    private int $precision = 2;

    /** @var Collection<string, float> */
    private Collection $rates;

    /** @var array<string, true> Currencies that have no exchange rate to the store currency. */
    private array $unconverted = [];

    private int $days = 30;

    private Carbon $from;

    private Carbon $to;

    private Carbon $previousFrom;

    private Carbon $previousTo;

    public function __construct(
        protected InventoryService $inventory,
        protected VisitorAnalyticsService $visitors,
        protected ContactService $contacts
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function report(User $user, ?int $workspaceId, string $range): array
    {
        $can = $this->abilities($user, $workspaceId);
        $this->days = self::RANGES[$range] ?? self::RANGES['30d'];
        $this->to = now();
        $this->from = today()->subDays($this->days - 1);
        $this->previousFrom = $this->from->copy()->subDays($this->days);
        $this->previousTo = $this->to->copy()->subDays($this->days);
        $this->unconverted = [];

        if (! $workspaceId || ! in_array(true, $can, true)) {
            return ['can' => $can, 'attention' => [], 'stats' => [], 'orders' => null, 'products' => null, 'customers' => null, 'traffic' => null, 'currency' => null, 'precision' => 2, 'refunded' => null, 'unconverted' => 0];
        }

        $settings = StoreOrderSetting::forWorkspace($workspaceId);
        $this->currency = strtoupper($settings->currency);
        $this->precision = $settings->precision();
        $this->rates = Currency::query()->pluck('exchange_rate', 'code')->map(fn ($rate): float => (float) $rate);

        $orders = $can['orders'] ? $this->orders($workspaceId, $can) : null;
        $customers = $can['customers'] ? $this->customers($workspaceId, $can) : null;
        $products = $can['products'] ? $this->products($workspaceId, $can) : null;
        $refunded = $can['orders'] && $can['money'] ? $this->refunded($workspaceId) : null;

        return [
            'can' => $can,
            'attention' => $this->attention($workspaceId, $can),
            'stats' => $this->stats($workspaceId, $can, $orders, $customers),
            'orders' => $orders,
            'products' => $products,
            'customers' => $customers,
            'traffic' => $can['customers'] ? $this->traffic($workspaceId, $can) : null,
            'currency' => $this->currency,
            'precision' => $this->precision,
            'refunded' => $refunded ? $this->money($refunded) : null,
            'unconverted' => $can['orders'] && $can['money'] && $this->unconverted
                ? $this->between($this->placed($workspaceId), 'created_at')->whereIn('currency', array_keys($this->unconverted))->count()
                : 0,
        ];
    }

    /**
     * @return array<string, bool>
     */
    private function abilities(User $user, ?int $workspaceId): array
    {
        $available = $workspaceId !== null && Route::has('user.commerce.orders.index');
        $can = fn (string $permission): bool => $available && $user->can($permission);

        return [
            'orders' => $can('commerce.orders.view'),
            'money' => $can('commerce.orders.summary.view'),
            'payments' => $can('commerce.orders.payments.view'),
            'names' => $can('commerce.orders.customer.view'),
            'customers' => $can('commerce.customers.view'),
            'products' => $can('commerce.products.view'),
            'refunds' => $can('commerce.refunds.view'),
            'chats' => $can('commerce.live-sales.view'),
        ];
    }

    /**
     * Work waiting for the owner right now, whatever range is selected.
     *
     * @param  array<string, bool>  $can
     * @return array<int, array{label: string, count: int, detail: ?string, icon: string, tone: string, url: string}>
     */
    private function attention(int $workspaceId, array $can): array
    {
        $items = [];
        $orderList = fn (array $filters = []): string => route('user.commerce.orders.index', $filters);

        if ($can['chats']) {
            $items[] = $this->attentionItem(
                __('Waiting for a reply'),
                LiveSalesChat::query()->where('workspace_id', $workspaceId)->whereHas('messages', fn (Builder $query) => $query->where('sender', LiveSalesMessage::CUSTOMER)->whereNull('seen_at'))->count(),
                'ph-chat-circle-dots',
                'error',
                route('user.commerce.live-chat.index', ['filter' => 'unread']),
            );
            $items[] = $this->attentionItem(
                __('At checkout now'),
                LiveSalesVisitorState::query()->where('workspace_id', $workspaceId)->where('checkout_status', 'checkout')
                    ->whereHas('visitor', fn (Builder $query) => $query->where('last_seen_at', '>=', now()->subMinutes(VisitorAnalyticsService::LIVE_MINUTES)))->count(),
                'ph-hourglass-medium',
                'warning',
                route('user.commerce.live-chat.index', ['filter' => 'online']),
            );
        }

        if ($can['orders'] && $can['payments']) {
            $states = $this->placed($workspaceId)->whereIn('payment_state', ['submitted', 'unpaid', 'partially_paid'])
                ->toBase()->selectRaw('payment_state, count(*) as total')->groupBy('payment_state')->pluck('total', 'payment_state');
            $items[] = $this->attentionItem(__('Payments to verify'), (int) $states->get('submitted'), 'ph-seal-check', 'warning', $orderList(['payment_state' => 'submitted']));
            // The order list filters one payment state at a time, so a mix of both opens the full list.
            $waiting = $states->only(['unpaid', 'partially_paid']);
            $items[] = $this->attentionItem(
                __('Awaiting payment'),
                (int) $waiting->sum(),
                'ph-hourglass-medium',
                'warning',
                $orderList($waiting->count() === 1 ? ['payment_state' => $waiting->keys()->first()] : []),
                $can['money'] && $waiting->isNotEmpty() ? __(':amount due', ['amount' => $this->money($this->balanceDue($workspaceId))]) : null,
            );
        }

        if ($can['orders']) {
            $ready = $this->placed($workspaceId)->whereIn('status', self::READY_STATUSES)->whereNull('shipped_at')
                ->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
            $filter = match (true) {
                $ready->keys()->all() === ['paid'] => ['status' => 'paid'],
                ! $ready->has('paid') => ['status' => 'processing'],
                default => [],
            };
            $items[] = $this->attentionItem(__('Ready to ship'), (int) $ready->sum(), 'ph-package', 'info', $orderList($filter));
            $items[] = $this->attentionItem(
                __('Order edit requests'),
                OrderEditRequest::query()->where('status', 'pending')->whereHas('order', fn (Builder $query) => $query->where('workspace_id', $workspaceId))->count(),
                'ph-pencil-simple-line',
                'info',
                $orderList(),
            );
        }

        if ($can['refunds']) {
            $items[] = $this->attentionItem(
                __('Refund requests'),
                RefundRequest::query()->where('workspace_id', $workspaceId)->whereIn('status', RefundRequest::OPEN_STATUSES)->count(),
                'ph-arrow-u-up-left',
                'error',
                route('user.commerce.refunds.index'),
            );
        }

        if ($can['products']) {
            $stock = $this->inventory->summary($workspaceId);
            $items[] = $this->attentionItem(__('Out of stock'), $stock['out'], 'ph-prohibit', 'error', route('user.commerce.inventory.index', ['status' => 'out']), __('sizes / colors'));
            $items[] = $this->attentionItem(__('Low stock'), $stock['low'], 'ph-warning', 'warning', route('user.commerce.inventory.index', ['status' => 'low']), __('sizes / colors'));
        }

        return array_values(array_filter($items, fn (array $item): bool => $item['count'] > 0));
    }

    /**
     * @return array{label: string, count: int, detail: ?string, icon: string, tone: string, url: string}
     */
    private function attentionItem(string $label, int $count, string $icon, string $tone, string $url, ?string $detail = null): array
    {
        return compact('label', 'count', 'detail', 'icon', 'tone', 'url');
    }

    private function balanceDue(int $workspaceId): int
    {
        return (int) $this->placed($workspaceId)->whereIn('payment_state', ['unpaid', 'partially_paid'])->whereNotNull('total')
            ->withSum('payments as paid_sum', 'amount')->toBase()->get()
            ->sum(fn (object $order): int => max(0, $this->minor($order->total, $order->currency) - $this->minor($order->paid_sum ?? 0, $order->currency)));
    }

    /**
     * Order counts and sales for this period and the one before it, from one grouped query.
     *
     * @param  array<string, bool>  $can
     * @return array<string, mixed>
     */
    private function orders(int $workspaceId, array $can): array
    {
        $length = $this->days === 1 ? 13 : 10;
        $rows = $this->placed($workspaceId)
            ->where(fn (Builder $query) => $query->whereBetween('created_at', [$this->from, $this->to])->orWhereBetween('created_at', [$this->previousFrom, $this->previousTo]))
            ->toBase()
            ->selectRaw("substr(created_at, 1, {$length}) as bucket, currency, status, source, count(*) as orders, sum(total) as amount")
            ->groupByRaw("substr(created_at, 1, {$length}), currency, status, source")
            ->get()
            ->each(function (object $row): void {
                $row->minor = $this->minor($row->amount ?? 0, $row->currency);
                $row->priced = $this->convertible($row->currency);
            });
        [$current, $previous] = $rows->partition(fn (object $row): bool => $row->bucket >= $this->from->toDateString());

        $series = ['labels' => [], 'orders' => [], 'sales' => [], 'previous' => []];
        foreach ($this->buckets() as [$key, $previousKey, $label]) {
            $series['labels'][] = $label;
            $series['orders'][] = (int) $current->where('bucket', $key)->sum('orders');
            $series['sales'][] = (float) OrderMoney::decimal((int) $current->where('bucket', $key)->sum('minor'), $this->precision);
            $series['previous'][] = (float) OrderMoney::decimal((int) $previous->where('bucket', $previousKey)->sum('minor'), $this->precision);
        }
        if (! $can['money']) {
            unset($series['sales'], $series['previous']);
        }

        return [
            'count' => (int) $current->sum('orders'),
            'previous_count' => (int) $previous->sum('orders'),
            'sales' => (int) $current->sum('minor'),
            'previous_sales' => (int) $previous->sum('minor'),
            'priced_count' => (int) $current->where('priced', true)->sum('orders'),
            'previous_priced_count' => (int) $previous->where('priced', true)->sum('orders'),
            'series' => $series,
            'statuses' => $this->breakdown($current->groupBy('status')->map(fn (Collection $rows): int => (int) $rows->sum('orders')), fn (string $status): string => $this->statusLabel($status)),
            'sources' => $this->breakdown(
                $current->groupBy('source')->map(fn (Collection $rows): int => (int) $rows->sum($can['money'] ? 'minor' : 'orders')),
                fn (string $source): string => $this->sourceLabel($source),
                $can['money'],
            ),
            ...$this->orderInsights($workspaceId, $can),
            'recent' => $this->placed($workspaceId)->with('contact:id,name,phone')->latest()->latest('id')->limit(6)->get()
                ->map(fn (Order $order): array => [
                    'id' => $order->id,
                    'number' => $order->number,
                    'customer' => $can['names'] ? ($order->contact?->name ?: ($order->customer_snapshot['name'] ?? $order->contact?->phone ?? __('Guest Customer'))) : null,
                    'total' => $can['money'] ? $order->currency.' '.number_format((float) ($order->total ?? $order->subtotal ?? 0), $order->moneyPrecision()) : null,
                    'status' => $this->statusLabel($order->status),
                    'status_tone' => $this->statusTone($order->status),
                    'payment' => __((string) str($order->payment_state)->replace('_', ' ')->ucfirst()),
                    'at' => $order->created_at,
                ]),
        ];
    }

    /**
     * @param  array<string, bool>  $can
     * @param  array<string, mixed>|null  $orders
     * @param  array<string, mixed>|null  $customers
     * @return array<int, array{label: string, value: string, icon: string, trend: array{text: string, tone: string}}>
     */
    private function stats(int $workspaceId, array $can, ?array $orders, ?array $customers): array
    {
        $stats = [];
        $add = function (string $label, string $value, string $icon, array $trend) use (&$stats): void {
            $stats[] = compact('label', 'value', 'icon', 'trend');
        };

        if ($orders && $can['money']) {
            $add(__('Sales'), $this->money($orders['sales']), 'ph-currency-circle-dollar', $this->trend($orders['sales'], $orders['previous_sales']));
        }
        if ($orders) {
            $add(__('Orders'), number_format($orders['count']), 'ph-receipt', $this->trend($orders['count'], $orders['previous_count']));
        }
        if ($orders && $can['money']) {
            $average = $orders['priced_count'] ? intdiv($orders['sales'], $orders['priced_count']) : 0;
            $previousAverage = $orders['previous_priced_count'] ? intdiv($orders['previous_sales'], $orders['previous_priced_count']) : 0;
            $add(__('Average order value'), $this->money($average), 'ph-chart-line-up', $this->trend($average, $previousAverage));
        }
        if ($orders && $can['payments']) {
            $received = $this->received($workspaceId, $this->from, $this->to);
            $add(__('Payments received'), $this->money($received), 'ph-hand-coins', $this->trend($received, $this->received($workspaceId, $this->previousFrom, $this->previousTo)));
        }
        if ($orders) {
            foreach ($this->orderProgress($workspaceId, $can, $orders['count']) as $stat) {
                $add(...$stat);
            }
            $pieces = fn (Carbon $from, Carbon $to): int => (int) OrderItem::query()->whereIn('order_id', $this->placed($workspaceId)->whereBetween('created_at', [$from, $to])->select('id'))->sum('quantity');
            $sold = $pieces($this->from, $this->to);
            $add(__('Pieces sold'), number_format($sold), 'ph-t-shirt', $this->trend($sold, $pieces($this->previousFrom, $this->previousTo)));
        }
        if ($customers) {
            $add(__('Active buyers'), number_format($customers['buyers']), 'ph-users', $this->trend($customers['buyers'], $customers['previous_buyers']));
            $visitors = $this->visitors->views($workspaceId, $this->from, $this->to)->distinct()->count('visitor_id');
            $previousVisitors = $this->visitors->views($workspaceId, $this->previousFrom, $this->previousTo)->distinct()->count('visitor_id');
            $add(__('Store visitors'), number_format($visitors), 'ph-eye', $this->trend($visitors, $previousVisitors));
        }

        return $stats;
    }

    /**
     * Where the period's orders stand now, each as a share of those orders. These are not compared with the
     * previous period: older orders have had longer to be paid and delivered.
     *
     * @param  array<string, bool>  $can
     * @return array<int, array{0: string, 1: string, 2: string, 3: array{text: string, tone: string}}>
     */
    private function orderProgress(int $workspaceId, array $can, int $placed): array
    {
        $rows = $this->between(Order::query()->where('workspace_id', $workspaceId)->where('status', '!=', 'draft'), 'created_at')->toBase()
            ->selectRaw('status, payment_state, (shipped_at is not null) as shipped, count(*) as orders')
            ->groupByRaw('status, payment_state, (shipped_at is not null)')->get();
        [$cancelled, $active] = $rows->partition(fn (object $row): bool => $row->status === 'cancelled');
        $cancelledCount = (int) $cancelled->sum('orders');
        $stat = fn (string $label, int $count, string $icon, int $total): array => [
            $label, number_format($count), $icon,
            ['text' => __(':percent of orders', ['percent' => ($total ? round($count / $total * 100) : 0).'%']), 'tone' => 'neutral'],
        ];

        return [
            ...($can['payments'] ? [
                $stat(__('Paid orders'), (int) $active->where('payment_state', 'paid')->sum('orders'), 'ph-check-circle', $placed),
                $stat(__('Not paid yet'), (int) $active->whereIn('payment_state', ['unpaid', 'partially_paid', 'submitted'])->sum('orders'), 'ph-hourglass-medium', $placed),
            ] : []),
            $stat(__('Shipped orders'), (int) $active->filter(fn (object $row): bool => $row->shipped || $row->status === 'shipped')->sum('orders'), 'ph-truck', $placed),
            $stat(__('Completed orders'), (int) $active->whereIn('status', ['completed', 'delivered'])->sum('orders'), 'ph-flag-checkered', $placed),
            $stat(__('Cancelled orders'), $cancelledCount, 'ph-x-circle', $placed + $cancelledCount),
        ];
    }

    /**
     * Recorded payments, plus whatever recorded payments do not cover on orders confirmed as paid in the period:
     * confirming a storefront payment marks the order paid without adding a payment record.
     */
    private function received(int $workspaceId, Carbon $from, Carbon $to): int
    {
        $confirmed = (int) Order::query()->where('workspace_id', $workspaceId)->whereBetween('paid_at', [$from, $to])->whereNotNull('total')
            ->withSum('payments as paid_sum', 'amount')->toBase()->get()
            ->sum(fn (object $order): int => max(0, $this->minor($order->total, $order->currency) - $this->minor($order->paid_sum ?? 0, $order->currency)));

        return $confirmed + (int) OrderPayment::query()->where('workspace_id', $workspaceId)->whereHas('order')
            ->whereBetween('recorded_at', [$from, $to])
            ->toBase()->selectRaw('currency, sum(amount) as amount')->groupBy('currency')->get()
            ->sum(fn (object $row): int => $this->minor($row->amount, $row->currency));
    }

    private function refunded(int $workspaceId): int
    {
        return (int) $this->between(Order::query()->where('workspace_id', $workspaceId), 'refunded_at')
            ->toBase()->selectRaw('currency, sum(refunded_amount) as amount')->groupBy('currency')->get()
            ->sum(fn (object $row): int => $this->minor($row->amount, $row->currency));
    }

    /**
     * @param  array<string, bool>  $can
     * @return array{top: ?Collection<int, array<string, mixed>>, low: Collection<int, array<string, mixed>>}
     */
    private function products(int $workspaceId, array $can): array
    {
        $top = null;
        if ($can['orders']) {
            $top = OrderItem::query()
                ->join('commerce_orders as orders', 'orders.id', '=', 'commerce_order_items.order_id')
                ->leftJoin('commerce_product_variants as variants', 'variants.id', '=', 'commerce_order_items.variant_id')
                ->leftJoin('commerce_products as products', 'products.id', '=', 'variants.product_id')
                ->where('orders.workspace_id', $workspaceId)
                ->whereNull('orders.deleted_at')
                ->whereNotIn('orders.status', self::NOT_PLACED)
                ->whereBetween('orders.created_at', [$this->from, $this->to])
                ->toBase()
                ->selectRaw('variants.product_id, products.selling_mode, commerce_order_items.product_name, orders.currency, sum(commerce_order_items.quantity) as pieces, sum(commerce_order_items.line_total) as amount')
                ->groupBy('variants.product_id', 'products.selling_mode', 'commerce_order_items.product_name', 'orders.currency')
                ->get()
                ->groupBy(fn (object $row): string => (string) ($row->product_id ?? $row->product_name))
                ->map(fn (Collection $rows): array => [
                    'name' => $rows->first()->product_name,
                    'kind' => $this->kindLabel($rows->first()->selling_mode),
                    'pieces' => (int) $rows->sum('pieces'),
                    'minor' => (int) $rows->sum(fn (object $row): int => $this->minor($row->amount ?? 0, $row->currency)),
                ])
                ->sortByDesc('pieces')->take(5)->values();
            $max = max(1, (int) $top->max('pieces'));
            $top = $top->map(fn (array $row): array => [
                'name' => $row['name'],
                'kind' => $row['kind'],
                'pieces' => $row['pieces'],
                'sales' => $can['money'] ? $this->money($row['minor']) : null,
                'share' => round($row['pieces'] / $max * 100, 1),
            ]);
        }

        return [
            'top' => $top,
            'low' => $this->lowStock($workspaceId),
            ...($can['orders'] ? $this->productInsights($workspaceId, $can) : []),
        ];
    }

    /**
     * Where orders go, how they are paid and when they arrive.
     *
     * @param  array<string, bool>  $can
     * @return array{payments: ?Collection<int, array<string, mixed>>, countries: Collection<int, array<string, mixed>>, weekdays: array<string, array<int, int|string>>, hours: array<string, array<int, int|string>>}
     */
    private function orderInsights(int $workspaceId, array $can): array
    {
        $rows = $this->between($this->placed($workspaceId), 'created_at')->toBase()
            ->select(['payment_state', 'currency', 'total', 'created_at', 'shipping_address->country as country'])->get()
            ->each(function (object $row) use ($can): void {
                $row->amount = $can['money'] ? $this->minor($row->total ?? 0, $row->currency) : 1;
                $row->at = Carbon::parse($row->created_at);
                $row->country = strtoupper(trim((string) $row->country));
            });
        $countries = $this->contacts->countryOptions();
        $hours = $rows->countBy(fn (object $row): int => $row->at->hour);
        $weekdays = $rows->countBy(fn (object $row): int => $row->at->dayOfWeekIso);

        return [
            'payments' => $can['payments'] ? $this->breakdown($rows->groupBy('payment_state')->map(fn (Collection $rows): int => (int) $rows->sum('amount')), fn (string $state): string => $this->statusLabel($state), $can['money']) : null,
            'countries' => $this->breakdown(
                $rows->reject(fn (object $row): bool => in_array($row->country, ['', 'NULL'], true))->groupBy('country')->map(fn (Collection $rows): int => (int) $rows->sum('amount')),
                fn (string $code): string => $countries[$code]['name'] ?? $code,
                $can['money'],
                5,
            ),
            'weekdays' => [
                'labels' => array_map(fn (int $day): string => today()->startOfWeek(Carbon::MONDAY)->addDays($day - 1)->translatedFormat('D'), range(1, 7)),
                'orders' => array_map(fn (int $day): int => $weekdays->get($day, 0), range(1, 7)),
            ],
            'hours' => [
                'labels' => array_map(fn (int $hour): string => sprintf('%02d:00', $hour), range(0, 23)),
                'orders' => array_map(fn (int $hour): int => $hours->get($hour, 0), range(0, 23)),
            ],
        ];
    }

    /**
     * What sells, by category, selling mode, size and color.
     *
     * @param  array<string, bool>  $can
     * @return array<string, Collection<int, array<string, mixed>>>
     */
    private function productInsights(int $workspaceId, array $can): array
    {
        $rows = OrderItem::query()
            ->join('commerce_orders as orders', 'orders.id', '=', 'commerce_order_items.order_id')
            ->leftJoin('commerce_product_variants as variants', 'variants.id', '=', 'commerce_order_items.variant_id')
            ->leftJoin('commerce_products as products', 'products.id', '=', 'variants.product_id')
            ->where('orders.workspace_id', $workspaceId)
            ->whereNull('orders.deleted_at')
            ->whereNotIn('orders.status', self::NOT_PLACED)
            ->whereBetween('orders.created_at', [$this->from, $this->to])
            ->toBase()
            ->select(['products.category_id', 'products.selling_mode', 'orders.currency', 'commerce_order_items.quantity', 'commerce_order_items.line_total', 'commerce_order_items.attributes->size as size', 'commerce_order_items.attributes->color as color'])
            ->get()
            ->each(fn (object $row): int => $row->amount = $can['money'] ? $this->minor($row->line_total ?? 0, $row->currency) : (int) $row->quantity);
        $categories = Category::query()->whereIn('id', $rows->pluck('category_id')->filter()->unique())->pluck('name', 'id');
        $pieces = fn (string $attribute): Collection => $this->breakdown(
            $rows->groupBy(fn (object $row): string => mb_strtolower(trim((string) $row->{$attribute})))->except(['', 'null'])->map(fn (Collection $rows): int => (int) $rows->sum('quantity')),
            fn (string $value): string => $attribute === 'size' ? mb_strtoupper($value) : mb_convert_case($value, MB_CASE_TITLE),
            limit: 5,
        );

        return [
            'categories' => $this->breakdown($rows->groupBy(fn (object $row): int => (int) $row->category_id)->map(fn (Collection $rows): int => (int) $rows->sum('amount')), fn (string $id): string => $categories->get((int) $id) ?? __('No category'), $can['money'], 5),
            'modes' => $this->breakdown($rows->groupBy(fn (object $row): string => (string) $row->selling_mode)->map(fn (Collection $rows): int => (int) $rows->sum('amount')), fn (string $mode): string => $this->kindLabel($mode) ?? __('Other'), $can['money']),
            'sizes' => $pieces('size'),
            'colors' => $pieces('color'),
        ];
    }

    /**
     * Storefront visits: the trend, how far visitors get towards an order, and who they are.
     *
     * @param  array<string, bool>  $can
     * @return array<string, mixed>
     */
    private function traffic(int $workspaceId, array $can): array
    {
        $length = $this->days === 1 ? 13 : 10;
        $perBucket = fn (Carbon $from, Carbon $to): Collection => $this->visitors->views($workspaceId, $from, $to)->toBase()
            ->selectRaw("substr(viewed_at, 1, {$length}) as bucket, count(distinct visitor_id) as visitors")
            ->groupByRaw("substr(viewed_at, 1, {$length})")->pluck('visitors', 'bucket');
        $current = $perBucket($this->from, $this->to);
        $previous = $perBucket($this->previousFrom, $this->previousTo);
        $series = ['labels' => [], 'visitors' => [], 'previous' => []];
        foreach ($this->buckets() as [$key, $previousKey, $label]) {
            $series['labels'][] = $label;
            $series['visitors'][] = (int) $current->get($key, 0);
            $series['previous'][] = (int) $previous->get($previousKey, 0);
        }

        $reached = fn (string ...$paths): int => $this->visitors->views($workspaceId, $this->from, $this->to)
            ->when($paths !== [], fn (Builder $query) => $query->where(function (Builder $query) use ($paths): void {
                foreach ($paths as $path) {
                    $query->orWhere('path', 'like', $path);
                }
            }))->distinct()->count('visitor_id');
        $steps = [
            [__('Visited the store'), $reached()],
            [__('Viewed a product'), $reached('/products/_%', '/share/product/_%')],
            [__('Reached checkout'), $reached('/checkout%')],
        ];
        $countries = $this->contacts->countryOptions();
        $number = fn (Collection $totals, callable $label): Collection => $this->breakdown($totals, $label, limit: 5);

        return [
            'series' => $series,
            'funnel' => $steps[0][1] ? collect($steps)->map(fn (array $step): array => [
                'label' => $step[0],
                'value' => number_format($step[1]),
                'share' => round($step[1] / $steps[0][1] * 100, 1),
            ]) : collect(),
            'devices' => $number(
                $this->visitors->breakdown($workspaceId, $this->from, $this->to, 'device')->pluck('visitors', 'key'),
                fn (string $device): string => __((string) str($device)->ucfirst()),
            ),
            'countries' => $number(
                $this->visitors->topCountries($workspaceId, $this->from, $this->to, 50)->pluck('visitors', 'country_code'),
                fn (string $code): string => $countries[strtoupper($code)]['name'] ?? $code,
            ),
            'referrers' => $number($this->visitors->topReferrers($workspaceId, $this->from, $this->to, 50), fn (string $host): string => $host),
            'viewed' => $can['products'] ? $this->mostViewed($workspaceId) : null,
        ];
    }

    /**
     * Product pages by number of views; the bar compares each with the most viewed one.
     *
     * @return Collection<int, array{label: string, value: string, share: float}>
     */
    private function mostViewed(int $workspaceId): Collection
    {
        $views = $this->visitors->views($workspaceId, $this->from, $this->to)->where('path', 'like', '/products/_%')
            ->toBase()->selectRaw('path, count(*) as total')->groupBy('path')->get()
            ->groupBy(fn (object $row): string => rawurldecode(basename((string) strtok($row->path, '?'))))
            ->map(fn (Collection $rows): int => (int) $rows->sum('total'));
        $products = Product::query()->where('workspace_id', $workspaceId)->whereIn('slug', $views->keys()->map(fn (int|string $slug): string => (string) $slug))
            ->get(['name', 'slug', 'selling_mode'])
            ->sortByDesc(fn (Product $product): int => $views->get($product->slug, 0))->take(5)->values();
        $max = max(1, (int) $views->get($products->first()?->slug, 0));

        return $products->map(fn (Product $product): array => [
            'label' => collect([$this->kindLabel($product->selling_mode), $product->name])->filter()->implode(' · '),
            'value' => number_format($views->get($product->slug, 0)),
            'share' => round($views->get($product->slug, 0) / $max * 100, 1),
        ]);
    }

    /**
     * Products that need restocking, those with the most sold-out variants first.
     *
     * @return Collection<int, array{name: string, kind: ?string, out: int, low: int, url: string}>
     */
    private function lowStock(int $workspaceId): Collection
    {
        $rows = $this->inventory->variants($workspaceId)
            ->where('stock_quantity', '<=', $this->inventory->threshold($workspaceId))
            ->toBase()->selectRaw('product_id, sum(case when stock_quantity <= 0 then 1 else 0 end) as out_count, sum(case when stock_quantity > 0 then 1 else 0 end) as low_count')
            ->groupBy('product_id')->orderByDesc('out_count')->orderByDesc('low_count')->orderBy('product_id')->limit(5)->get();
        $products = Product::query()->whereIn('id', $rows->pluck('product_id'))->get(['id', 'name', 'selling_mode'])->keyBy('id');

        return $rows->map(fn (object $row): array => [
            'name' => (string) $products->get($row->product_id)?->name,
            'kind' => $this->kindLabel($products->get($row->product_id)?->selling_mode),
            'out' => (int) $row->out_count,
            'low' => (int) $row->low_count,
            'url' => route('user.commerce.inventory.index', ['q' => (string) $products->get($row->product_id)?->name]),
        ]);
    }

    /** Retail and wholesale versions of a product often share a name, so lists show which one it is. */
    private function kindLabel(?string $mode): ?string
    {
        return match ($mode) {
            'retail' => __('Retail'),
            'wholesale' => __('Wholesale'),
            default => null,
        };
    }

    /**
     * Registered customers plus everyone who bought, matched to orders through their contact.
     *
     * @param  array<string, bool>  $can
     * @return array<string, mixed>
     */
    private function customers(int $workspaceId, array $can): array
    {
        $registered = 'coalesce(registered_at, created_at)';
        $all = fn (): Builder => Customer::query()->where('workspace_id', $workspaceId);
        $placedOrders = fn (Builder $query): Builder => $query->where('workspace_id', $workspaceId)->whereNotIn('status', self::NOT_PLACED);
        $buyers = fn (Carbon $from, Carbon $to): Builder => $this->placed($workspaceId)->whereNotNull('contact_id')->whereBetween('created_at', [$from, $to]);

        $length = $this->days === 1 ? 13 : 10;
        $daily = $all()->whereRaw("{$registered} between ? and ?", [$this->from, $this->to])
            ->toBase()->selectRaw("substr({$registered}, 1, {$length}) as bucket, count(*) as total")
            ->groupByRaw("substr({$registered}, 1, {$length})")->pluck('total', 'bucket');
        $growth = ['labels' => [], 'customers' => []];
        foreach ($this->buckets() as [$key, , $label]) {
            $growth['labels'][] = $label;
            $growth['customers'][] = (int) $daily->get($key, 0);
        }

        $new = (int) $daily->sum();
        $previousNew = $all()->whereRaw("{$registered} between ? and ?", [$this->previousFrom, $this->previousTo])->count();
        $buyerCount = $buyers($this->from, $this->to)->distinct()->count('contact_id');
        $returning = $buyers($this->from, $this->to)
            ->whereIn('contact_id', $this->placed($workspaceId)->whereNotNull('contact_id')->where('created_at', '<', $this->from)->select('contact_id'))
            ->distinct()->count('contact_id');

        return [
            'total' => $all()->count(),
            'new' => $new,
            'new_trend' => $this->trend($new, $previousNew),
            'buyers' => $buyerCount,
            'previous_buyers' => $buyers($this->previousFrom, $this->previousTo)->distinct()->count('contact_id'),
            'returning' => $returning,
            'returning_rate' => $buyerCount ? round($returning / $buyerCount * 100, 1) : 0.0,
            'never_ordered' => $all()->whereDoesntHave('orders', $placedOrders)->count(),
            'open_carts' => Cart::query()->where('workspace_id', $workspaceId)->whereNotNull('customer_id')->whereNull('completed_at')->where('expires_at', '>', now())->whereHas('items')->count(),
            'growth' => $growth,
            'buyer_split' => $buyerCount ? $this->breakdown(collect(['new' => $buyerCount - $returning, 'returning' => $returning]), fn (string $key): string => $key === 'new' ? __('First-time buyers') : __('Returning buyers')) : collect(),
            'channels' => $this->breakdown(
                $all()->toBase()->selectRaw("coalesce(source, 'storefront') as channel, count(*) as total")->groupByRaw("coalesce(source, 'storefront')")->pluck('total', 'channel')
                    ->groupBy(fn (int $total, string $channel): string => (new Customer(['source' => $channel]))->channelLabel(), true)
                    ->map(fn (Collection $totals): int => (int) $totals->sum()),
                fn (string $label): string => $label,
            ),
            'top' => $this->topCustomers($workspaceId, $can),
            'newest' => $all()->with('contact:id,name,phone')->withCount(['orders' => $placedOrders])
                ->orderByRaw("{$registered} desc")->orderByDesc('id')->limit(5)->get()
                ->map(fn (Customer $customer): array => [
                    'name' => $customer->contact?->name ?: ($customer->verified_phone ?: __('Customer')),
                    'url' => route('user.commerce.customers.show', $customer),
                    'channel' => $customer->channelLabel(),
                    'icon' => $customer->channelIcon(),
                    'orders' => (int) $customer->orders_count,
                    'at' => $customer->registered_at ?? $customer->created_at,
                ]),
        ];
    }

    /**
     * Ranked by order value, or by number of orders for users who may not see prices.
     *
     * @param  array<string, bool>  $can
     * @return Collection<int, array{name: string, url: ?string, orders: int, sales: ?string}>
     */
    private function topCustomers(int $workspaceId, array $can): Collection
    {
        $rows = $this->between($this->placed($workspaceId), 'created_at')->whereNotNull('contact_id')
            ->toBase()->selectRaw('contact_id, currency, count(*) as orders, sum(total) as amount')->groupBy('contact_id', 'currency')->get()
            ->groupBy('contact_id')
            ->map(fn (Collection $rows): array => [
                'orders' => (int) $rows->sum('orders'),
                'minor' => (int) $rows->sum(fn (object $row): int => $this->minor($row->amount ?? 0, $row->currency)),
            ])
            ->sortByDesc($can['money'] ? 'minor' : 'orders')->take(5);
        $contacts = Order::query()->getRelation('contact')->getRelated()->newQuery()->whereIn('id', $rows->keys())->get(['id', 'name', 'phone'])->keyBy('id');
        $accounts = Customer::query()->where('workspace_id', $workspaceId)->whereIn('contact_id', $rows->keys())->pluck('id', 'contact_id');

        return $rows->map(fn (array $row, int $contactId): array => [
            'name' => $contacts->get($contactId)?->name ?: ($contacts->get($contactId)?->phone ?: __('Customer')),
            'url' => match (true) {
                $accounts->has($contactId) => route('user.commerce.customers.show', $accounts->get($contactId)),
                $can['orders'] => route('user.commerce.orders.index', ['contact_id' => $contactId]),
                default => null,
            },
            'orders' => $row['orders'],
            'sales' => $can['money'] ? $this->money($row['minor']) : null,
        ])->values();
    }

    /**
     * @return Builder<Order>
     */
    private function placed(int $workspaceId): Builder
    {
        return Order::query()->where('workspace_id', $workspaceId)->whereNotIn('status', self::NOT_PLACED);
    }

    private function between(Builder $query, string $column): Builder
    {
        return $query->whereBetween($column, [$this->from, $this->to]);
    }

    /**
     * Chart points: hours for a single day, otherwise days, each with its match in the previous period.
     *
     * @return array<int, array{0: string, 1: string, 2: string}>
     */
    private function buckets(): array
    {
        $hourly = $this->days === 1;
        $buckets = [];
        for ($at = $this->from->copy(); $at->lte($this->to); $hourly ? $at->addHour() : $at->addDay()) {
            $format = $hourly ? 'Y-m-d H' : 'Y-m-d';
            $buckets[] = [$at->format($format), $at->copy()->subDays($this->days)->format($format), $at->format($hourly ? 'H:00' : 'M j')];
        }

        return $buckets;
    }

    private function convertible(string $currency): bool
    {
        $currency = strtoupper($currency);

        return $currency === $this->currency || ((float) $this->rates->get($currency) > 0 && (float) $this->rates->get($this->currency) > 0);
    }

    /** An amount in the store currency's minor units; amounts without an exchange rate count as zero and are reported. */
    private function minor(string|int|float $amount, string $currency): int
    {
        $currency = strtoupper($currency);
        if (! $this->convertible($currency)) {
            $this->unconverted[$currency] = true;

            return 0;
        }
        if ($currency !== $this->currency) {
            $amount = number_format((float) $amount / $this->rates->get($currency) * $this->rates->get($this->currency), 4, '.', '');
        }

        return OrderMoney::minor($amount, $this->precision);
    }

    private function money(int $minor): string
    {
        return $this->currency.' '.number_format((float) OrderMoney::decimal($minor, $this->precision), $this->precision);
    }

    /**
     * @return array{text: string, tone: string}
     */
    private function trend(int $current, int $previous): array
    {
        if ($current === $previous) {
            return ['text' => __('No change'), 'tone' => 'neutral'];
        }
        if ($previous === 0) {
            return ['text' => __('New'), 'tone' => 'up'];
        }
        $percent = ($current - $previous) / $previous * 100;

        return [
            'text' => __(':direction :percent', ['direction' => $percent > 0 ? '↑' : '↓', 'percent' => number_format(abs($percent), 1).'%']),
            'tone' => $percent > 0 ? 'up' : 'down',
        ];
    }

    /**
     * @param  Collection<string, int>  $totals
     * @return Collection<int, array{label: string, value: string, share: float}>
     */
    private function breakdown(Collection $totals, callable $label, bool $money = false, ?int $limit = null): Collection
    {
        $sum = max(1, (int) $totals->sum());
        $totals = $totals->sortDesc();
        $rest = $limit && $totals->count() > $limit ? (int) $totals->skip($limit)->sum() : 0;
        $rows = $rest ? $totals->take($limit) : $totals;

        return $rows->map(fn (int $total, string $key): array => [
            'label' => $label($key),
            'value' => $money ? $this->money($total) : number_format($total),
            'share' => round($total / $sum * 100, 1),
        ])->values()->when($rest > 0, fn (Collection $rows): Collection => $rows->push([
            'label' => __('Other'),
            'value' => $money ? $this->money($rest) : number_format($rest),
            'share' => round($rest / $sum * 100, 1),
        ]));
    }

    private function statusLabel(string $status): string
    {
        return __((string) str($status)->replace('_', ' ')->ucfirst());
    }

    private function statusTone(string $status): string
    {
        return match ($status) {
            'paid', 'completed', 'delivered' => 'badge-success',
            'awaiting_payment', 'quoted', 'needs_details', 'requested' => 'badge-warning',
            'processing', 'packed', 'shipped' => 'badge-info',
            'payment_declined' => 'badge-error',
            default => 'badge-neutral',
        };
    }

    private function sourceLabel(string $source): string
    {
        return match ($source) {
            'storefront', 'storefront_checkout' => __('Online store'),
            'pos' => __('POS'),
            'native_whatsapp' => __('WhatsApp'),
            'website' => __('Website'),
            'manual' => __('Manual'),
            'legacy_import' => __('Imported'),
            default => __((string) str($source)->replace('_', ' ')->ucfirst()),
        };
    }
}
