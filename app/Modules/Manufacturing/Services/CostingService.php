<?php

namespace App\Modules\Manufacturing\Services;

use App\Models\User;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Manufacturing\Models\Costing;
use App\Modules\Manufacturing\Models\Inquiry;
use Illuminate\Support\Facades\DB;

/**
 * Internal production costing. Each save is a new version, so quotations keep pointing at
 * the exact costing they were priced from.
 */
class CostingService
{
    public function __construct(private InquiryService $inquiries) {}

    /**
     * @param  array{quantity?: int|string|null, margin_percent: int|float|string, notes?: string|null, lines: list<array{category: string, description?: string|null, basis: string, qty: int|float|string, unit_cost: int|float|string}>}  $data
     */
    public function save(Inquiry $inquiry, array $data, User $actor): Costing
    {
        $precision = $this->precision($inquiry);
        $quantity = max(1, (int) ($data['quantity'] ?? $inquiry->total_qty));
        $lines = [];
        $total = 0;
        foreach (array_values($data['lines']) as $position => $line) {
            $unitCost = OrderMoney::minor((string) $line['unit_cost'], $precision);
            $amount = $this->lineAmount((string) $line['qty'], $unitCost, $line['basis'], $quantity);
            $total += $amount;
            $lines[] = [
                'category' => $line['category'],
                'description' => $line['description'] ?? null,
                'basis' => $line['basis'],
                'qty' => (string) $line['qty'],
                'unit_cost_minor' => $unitCost,
                'amount_minor' => $amount,
                'position' => $position,
            ];
        }
        $unitCost = intdiv($total + $quantity - 1, $quantity);
        $margin = (string) $data['margin_percent'];

        return DB::transaction(function () use ($inquiry, $data, $actor, $quantity, $lines, $total, $unitCost, $margin): Costing {
            $version = (int) Costing::query()->where('inquiry_id', $inquiry->id)->lockForUpdate()->max('version') + 1;
            $costing = $inquiry->costings()->create([
                'version' => $version,
                'quantity' => $quantity,
                'total_cost_minor' => $total,
                'unit_cost_minor' => $unitCost,
                'margin_percent' => $margin,
                'unit_price_minor' => $this->priceWithMargin($unitCost, $margin),
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
            ]);
            $costing->lines()->createMany($lines);
            if (in_array($inquiry->status, [Inquiry::SUBMITTED, Inquiry::UNDER_REVIEW, Inquiry::REVISION_REQUESTED, Inquiry::REJECTED], true)) {
                $this->inquiries->transition($inquiry, Inquiry::COSTING, 'staff', $actor->id);
            }
            $this->inquiries->event($inquiry, 'costing_saved', __('Costing v:version saved', ['version' => $version]), 'internal', 'staff', $actor->id);

            return $costing->load('lines');
        });
    }

    /**
     * Line total for the whole order. Per-piece lines are consumption × unit cost × pieces;
     * per-order lines (setup, screens, freight) are charged once.
     */
    public function lineAmount(string $qty, int $unitCostMinor, string $basis, int $pieces): int
    {
        $milli = (int) round(((float) $qty) * 1000);
        $perUnit = intdiv($milli * $unitCostMinor + 500, 1000);

        return $basis === 'per_order' ? $perUnit : $perUnit * $pieces;
    }

    public function priceWithMargin(int $unitCostMinor, string $marginPercent): int
    {
        $basisPoints = (int) round(((float) $marginPercent) * 100);

        return intdiv($unitCostMinor * (10000 + $basisPoints) + 5000, 10000);
    }

    public function precision(Inquiry $inquiry): int
    {
        return (new StoreOrderSetting(['currency' => $inquiry->currency]))->precision();
    }
}
