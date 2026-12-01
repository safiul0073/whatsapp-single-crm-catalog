<?php

namespace App\Modules\Manufacturing\Services;

use App\Models\User;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\Quotation;
use App\Modules\Manufacturing\Models\Shipment;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Back-office manufacturing reports for one workspace and date range. Money stays in minor units per currency;
 * the revenue versus cost report reads internal costings and must only reach members who may view costing.
 */
class ManufacturingReportService
{
    public function __construct(private InquiryService $inquiries) {}

    /**
     * Inquiries created in the range, by current status, and how far they got.
     *
     * @return array{total: int, by_status: array<string, array{label: string, count: int}>, quoted: int, accepted: int, conversion: int|null, avg_hours_to_quote: float|null}
     */
    public function funnel(int $workspaceId, CarbonInterface $from, CarbonInterface $to): array
    {
        $inquiries = Inquiry::query()->where('workspace_id', $workspaceId)->whereBetween('created_at', [$from, $to])
            ->with(['quotations' => fn ($query) => $query->whereNotNull('sent_at')->select('id', 'inquiry_id', 'sent_at')])
            ->get(['id', 'status', 'created_at']);
        $quoted = $inquiries->filter(fn (Inquiry $inquiry): bool => $inquiry->quotations->isNotEmpty());
        $accepted = $inquiries->where('status', Inquiry::ACCEPTED)->count();
        $hours = $quoted->map(fn (Inquiry $inquiry): float => $inquiry->created_at->diffInMinutes($inquiry->quotations->min('sent_at')) / 60);

        return [
            'total' => $inquiries->count(),
            'by_status' => collect(Inquiry::STATUSES)->mapWithKeys(fn (string $status): array => [$status => [
                'label' => $this->inquiries->statusLabel($status),
                'count' => $inquiries->where('status', $status)->count(),
            ]])->all(),
            'quoted' => $quoted->count(),
            'accepted' => $accepted,
            'conversion' => $inquiries->isNotEmpty() ? (int) round($accepted * 100 / $inquiries->count()) : null,
            'avg_hours_to_quote' => $hours->isNotEmpty() ? round($hours->avg(), 1) : null,
        ];
    }

    /**
     * Quotations sent in the range and how customers answered.
     *
     * @return array{sent: int, accepted: int, rejected: int, revision_requested: int, open: int, win_rate: int|null, accepted_value: array<string, int>}
     */
    public function quotations(int $workspaceId, CarbonInterface $from, CarbonInterface $to): array
    {
        $quotations = $this->sentQuotations($workspaceId, $from, $to);
        $accepted = $quotations->where('status', Quotation::ACCEPTED);
        $decided = $accepted->count() + $quotations->where('status', Quotation::REJECTED)->count();

        return [
            'sent' => $quotations->count(),
            'accepted' => $accepted->count(),
            'rejected' => $quotations->where('status', Quotation::REJECTED)->count(),
            'revision_requested' => $quotations->whereIn('status', [Quotation::REVISION_REQUESTED, Quotation::SUPERSEDED])->count(),
            'open' => $quotations->where('status', Quotation::SENT)->count(),
            'win_rate' => $decided > 0 ? (int) round($accepted->count() * 100 / $decided) : null,
            'accepted_value' => $this->sumByCurrency($accepted, 'total_minor'),
        ];
    }

    /**
     * Per assigned member: inquiries received in the range, quoted, won, lost and won value.
     *
     * @return Collection<int, array{id: int|null, name: string, assigned: int, open: int, quoted: int, accepted: int, rejected: int, win_rate: int|null, avg_hours_to_quote: float|null, accepted_value: array<string, int>}>
     */
    public function merchandisers(int $workspaceId, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $inquiries = Inquiry::query()->where('workspace_id', $workspaceId)->whereBetween('created_at', [$from, $to])
            ->with(['quotations' => fn ($query) => $query->whereNotNull('sent_at')->select('id', 'inquiry_id', 'status', 'total_minor', 'currency', 'sent_at')])
            ->get(['id', 'status', 'assigned_to', 'assigned_at', 'created_at']);
        $names = User::query()->whereIn('id', $inquiries->pluck('assigned_to')->filter()->unique())->get()->mapWithKeys(fn (User $user): array => [$user->id => $user->name]);

        return $inquiries->groupBy(fn (Inquiry $inquiry): int => (int) $inquiry->assigned_to)->map(function (Collection $group, int $userId) use ($names): array {
            $quoted = $group->filter(fn (Inquiry $inquiry): bool => $inquiry->quotations->isNotEmpty());
            $accepted = $group->where('status', Inquiry::ACCEPTED);
            $rejected = $group->where('status', Inquiry::REJECTED)->count();
            $hours = $quoted->map(fn (Inquiry $inquiry): float => ($inquiry->assigned_at ?? $inquiry->created_at)->diffInMinutes($inquiry->quotations->min('sent_at')) / 60)->filter(fn (float $value): bool => $value >= 0);

            return [
                'id' => $userId ?: null,
                'name' => $userId ? (string) ($names[$userId] ?? __('Former member')) : __('Unassigned'),
                'assigned' => $group->count(),
                'open' => $group->whereIn('status', Inquiry::OPEN_STATUSES)->count(),
                'quoted' => $quoted->count(),
                'accepted' => $accepted->count(),
                'rejected' => $rejected,
                'win_rate' => ($accepted->count() + $rejected) > 0 ? (int) round($accepted->count() * 100 / ($accepted->count() + $rejected)) : null,
                'avg_hours_to_quote' => $hours->isNotEmpty() ? round($hours->avg(), 1) : null,
                'accepted_value' => $this->sumByCurrency($accepted->flatMap(fn (Inquiry $inquiry) => $inquiry->quotations->where('status', Quotation::ACCEPTED)), 'total_minor'),
            ];
        })->sortByDesc('assigned')->values();
    }

    /**
     * INTERNAL: orders confirmed in the range with their quoted value, the costing they were priced from,
     * the gross margin and what has been collected.
     *
     * @return Collection<int, array{order: string, inquiry: string, product: string, qty: int, merchandiser: string|null, status: string, currency: string, revenue_minor: int, cost_minor: int|null, margin_minor: int|null, margin_percent: float|null, paid_minor: int, created_at: string}>
     */
    public function profitability(int $workspaceId, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return ManufacturingOrder::query()->where('workspace_id', $workspaceId)->whereBetween('created_at', [$from, $to])
            ->with(['inquiry:id,number,product_name,total_qty,assigned_to', 'inquiry.assignee:id,name,first_name,last_name', 'quotation:id,costing_id', 'quotation.costing:id,total_cost_minor'])
            ->latest('id')->get()
            ->map(function (ManufacturingOrder $order): array {
                $revenue = (int) $order->total_minor;
                $cost = $order->quotation?->costing ? (int) $order->quotation->costing->total_cost_minor : null;

                return [
                    'order' => $order->number,
                    'inquiry' => (string) $order->inquiry?->number,
                    'product' => (string) $order->inquiry?->product_name,
                    'qty' => (int) $order->inquiry?->total_qty,
                    'merchandiser' => $order->inquiry?->assignee?->name,
                    'status' => $order->statusLabel(),
                    'currency' => $order->currency,
                    'revenue_minor' => $revenue,
                    'cost_minor' => $cost,
                    'margin_minor' => $cost === null ? null : $revenue - $cost,
                    'margin_percent' => $cost === null || $revenue === 0 ? null : round(($revenue - $cost) * 100 / $revenue, 1),
                    'paid_minor' => (int) $order->paid_minor,
                    'created_at' => $order->created_at->toDateString(),
                ];
            });
    }

    /**
     * Orders first shipped in the range against the promised ship date (or the customer's required-by date).
     *
     * @return array{rows: Collection<int, array{order: string, promised: string|null, shipped: string, days_late: int|null, on_time: bool|null}>, shipped: int, on_time: int, late: int, on_time_rate: int|null}
     */
    public function delivery(int $workspaceId, CarbonInterface $from, CarbonInterface $to): array
    {
        $firstShipped = Shipment::query()->selectRaw('order_id, min(shipped_at) as first_shipped_at')
            ->whereHas('order', fn ($query) => $query->where('workspace_id', $workspaceId))
            ->groupBy('order_id')
            ->havingBetween('first_shipped_at', [$from, $to])
            ->pluck('first_shipped_at', 'order_id');
        $orders = ManufacturingOrder::query()->whereIn('id', $firstShipped->keys())->with('inquiry:id,required_by')->get(['id', 'number', 'inquiry_id', 'expected_ship_date']);
        $rows = $orders->map(function (ManufacturingOrder $order) use ($firstShipped): array {
            $promised = $order->expected_ship_date ?? $order->inquiry?->required_by;
            $shipped = Carbon::parse($firstShipped[$order->id]);
            $daysLate = $promised ? (int) $promised->copy()->startOfDay()->diffInDays($shipped->copy()->startOfDay(), false) : null;

            return [
                'order' => $order->number,
                'promised' => $promised?->toDateString(),
                'shipped' => $shipped->toDateString(),
                'days_late' => $daysLate === null ? null : max(0, $daysLate),
                'on_time' => $daysLate === null ? null : $daysLate <= 0,
            ];
        })->sortBy('shipped')->values();
        $measured = $rows->whereNotNull('on_time');
        $onTime = $measured->where('on_time', true)->count();

        return [
            'rows' => $rows,
            'shipped' => $rows->count(),
            'on_time' => $onTime,
            'late' => $measured->count() - $onTime,
            'on_time_rate' => $measured->isNotEmpty() ? (int) round($onTime * 100 / $measured->count()) : null,
        ];
    }

    /**
     * Inquiries created in the range for the CSV export, without any costing data.
     *
     * @return Collection<int, array<string, int|string|null>>
     */
    public function inquiryRows(int $workspaceId, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return Inquiry::query()->where('workspace_id', $workspaceId)->whereBetween('created_at', [$from, $to])
            ->with(['contact:id,name,phone', 'assignee:id,name,first_name,last_name', 'quotations' => fn ($query) => $query->whereNotNull('sent_at')->select('id', 'inquiry_id', 'status', 'total_minor', 'currency', 'sent_at', 'version'), 'order:id,inquiry_id,number,status'])
            ->oldest('id')->get()
            ->map(function (Inquiry $inquiry): array {
                $latest = $inquiry->quotations->sortByDesc('version')->first();

                return [
                    'number' => $inquiry->number,
                    'created_at' => $inquiry->created_at->toDateTimeString(),
                    'customer' => $inquiry->contact?->name,
                    'phone' => $inquiry->contact?->phone,
                    'product' => $inquiry->product_name,
                    'qty' => (int) $inquiry->total_qty,
                    'required_by' => $inquiry->required_by?->toDateString(),
                    'status' => $this->inquiries->statusLabel($inquiry->status),
                    'merchandiser' => $inquiry->assignee?->name,
                    'first_quoted_at' => $inquiry->quotations->min('sent_at')?->toDateTimeString(),
                    'quotation_status' => $latest?->status,
                    'currency' => $latest?->currency ?? $inquiry->currency,
                    'quotation_total_minor' => $latest?->total_minor,
                    'order' => $inquiry->order?->number,
                    'order_status' => $inquiry->order?->statusLabel(),
                ];
            });
    }

    /**
     * @return Collection<int, Quotation>
     */
    private function sentQuotations(int $workspaceId, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return Quotation::query()->whereHas('inquiry', fn ($query) => $query->where('workspace_id', $workspaceId))
            ->whereBetween('sent_at', [$from, $to])->get(['id', 'inquiry_id', 'status', 'total_minor', 'currency']);
    }

    /**
     * @param  iterable<int, mixed>  $rows
     * @return array<string, int>
     */
    private function sumByCurrency(iterable $rows, string $column): array
    {
        return collect($rows)->groupBy('currency')->map(fn (Collection $group): int => (int) $group->sum($column))->all();
    }
}
