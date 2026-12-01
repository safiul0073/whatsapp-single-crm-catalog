<?php

namespace App\Modules\Manufacturing\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Manufacturing\Http\Requests\ManufacturingReportRequest;
use App\Modules\Manufacturing\Services\ManufacturingReportService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Closure;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Funnel, quotation win rate, merchandiser performance, revenue versus cost and on-time delivery, with CSV
 * exports. Revenue versus cost reads internal costings, so it needs costing access on top of reports access.
 */
class ReportController extends Controller
{
    public const EXPORTS = ['inquiries', 'merchandisers', 'profitability', 'delivery'];

    public function __construct(private WorkspaceResolver $workspaces, private ManufacturingReportService $reports) {}

    public function index(ManufacturingReportRequest $request): View
    {
        $workspaceId = $this->workspaceId($request);
        [$from, $to] = $request->range();
        $seesCosting = $request->user()->can('manufacturing.costing.view');
        $profitability = $seesCosting ? $this->reports->profitability($workspaceId, $from, $to) : null;

        return view('manufacturing::user.reports', [
            'from' => $from,
            'to' => $to,
            'funnel' => $this->reports->funnel($workspaceId, $from, $to),
            'quotations' => $this->reports->quotations($workspaceId, $from, $to),
            'merchandisers' => $this->reports->merchandisers($workspaceId, $from, $to),
            'delivery' => $this->reports->delivery($workspaceId, $from, $to),
            'profitability' => $profitability,
            'profitTotals' => $profitability?->groupBy('currency')->map(fn ($rows): array => [
                'revenue' => (int) $rows->sum('revenue_minor'),
                'cost' => (int) $rows->whereNotNull('cost_minor')->sum('cost_minor'),
                'costed_revenue' => (int) $rows->whereNotNull('cost_minor')->sum('revenue_minor'),
                'paid' => (int) $rows->sum('paid_minor'),
                'uncosted' => $rows->whereNull('cost_minor')->count(),
            ]),
            'money' => $this->formatter($workspaceId),
        ]);
    }

    public function export(ManufacturingReportRequest $request, string $report): StreamedResponse
    {
        abort_if($report === 'profitability' && ! $request->user()->can('manufacturing.costing.view'), 403);
        $workspaceId = $this->workspaceId($request);
        [$from, $to] = $request->range();
        $precision = StoreOrderSetting::forWorkspace($workspaceId)->precision();
        $decimal = fn (?int $minor): ?string => $minor === null ? null : OrderMoney::decimal($minor, $precision);
        $byCurrency = fn (array $values): string => collect($values)->map(fn (int $minor, string $currency): string => $currency.' '.$decimal($minor))->implode('; ');

        [$header, $rows] = match ($report) {
            'inquiries' => [
                ['Inquiry', 'Created', 'Customer', 'Phone', 'Product', 'Quantity', 'Required by', 'Status', 'Merchandiser', 'First quoted', 'Quotation status', 'Currency', 'Quotation total', 'Order', 'Order status'],
                $this->reports->inquiryRows($workspaceId, $from, $to)->map(fn (array $row): array => [...array_values(array_diff_key($row, ['quotation_total_minor' => 0, 'order' => 0, 'order_status' => 0])), $decimal($row['quotation_total_minor']), $row['order'], $row['order_status']]),
            ],
            'merchandisers' => [
                ['Merchandiser', 'Inquiries', 'Open', 'Quoted', 'Accepted', 'Rejected', 'Win rate %', 'Avg hours to quote', 'Accepted value'],
                $this->reports->merchandisers($workspaceId, $from, $to)->map(fn (array $row): array => [$row['name'], $row['assigned'], $row['open'], $row['quoted'], $row['accepted'], $row['rejected'], $row['win_rate'], $row['avg_hours_to_quote'], $byCurrency($row['accepted_value'])]),
            ],
            'profitability' => [
                ['Order', 'Inquiry', 'Product', 'Quantity', 'Merchandiser', 'Status', 'Currency', 'Revenue', 'Cost', 'Margin', 'Margin %', 'Paid', 'Confirmed'],
                $this->reports->profitability($workspaceId, $from, $to)->map(fn (array $row): array => [$row['order'], $row['inquiry'], $row['product'], $row['qty'], $row['merchandiser'], $row['status'], $row['currency'], $decimal($row['revenue_minor']), $decimal($row['cost_minor']), $decimal($row['margin_minor']), $row['margin_percent'], $decimal($row['paid_minor']), $row['created_at']]),
            ],
            'delivery' => [
                ['Order', 'Promised', 'Shipped', 'Days late', 'On time'],
                $this->reports->delivery($workspaceId, $from, $to)['rows']->map(fn (array $row): array => [$row['order'], $row['promised'], $row['shipped'], $row['days_late'], $row['on_time'] === null ? '' : ($row['on_time'] ? 'yes' : 'no')]),
            ],
        };

        return response()->streamDownload(function () use ($header, $rows): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header);
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($value) => is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value, $row));
            }
            fclose($out);
        }, 'manufacturing-'.$report.'-'.$from->format('Ymd').'-'.$to->format('Ymd').'.csv', ['Content-Type' => 'text/csv']);
    }

    private function workspaceId(ManufacturingReportRequest $request): int
    {
        $workspace = $this->workspaces->current($request->user());
        abort_unless($workspace, 404);

        return (int) $workspace->id;
    }

    /**
     * @return Closure(array<string, int>|int|null, ?string=): string
     */
    private function formatter(int $workspaceId): Closure
    {
        $settings = StoreOrderSetting::forWorkspace($workspaceId);
        $precision = $settings->precision();

        return function (array|int|null $value, ?string $currency = null) use ($precision, $settings): string {
            if ($value === null) {
                return '—';
            }
            $values = is_array($value) ? $value : [$currency ?? $settings->currency => $value];

            return $values === [] ? '—' : collect($values)->map(fn (int $minor, string $code): string => OrderMoney::decimal($minor, $precision).' '.$code)->implode(' · ');
        };
    }
}
