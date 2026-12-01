<?php

namespace App\Modules\Manufacturing\Services;

use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\Manufacturing\Models\NumberSequence;
use App\Modules\Manufacturing\Models\Quotation;
use App\Modules\Manufacturing\Models\Sample;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Sequential, per-workspace document numbers (MFG-00001, QT-00001). Must be called
 * inside a transaction: the settings row is locked until it commits.
 */
class ManufacturingNumberService
{
    /**
     * Numbers kept in mfg_number_sequences, with their prefixes.
     */
    public const SEQUENCE_PREFIXES = ['order' => 'MO-', 'proforma' => 'PI-', 'po' => 'PO-', 'sample' => 'SMP-'];

    public function next(int $workspaceId, string $type): string
    {
        if (isset(self::SEQUENCE_PREFIXES[$type])) {
            return $this->nextFromSequence($workspaceId, $type);
        }
        [$prefixColumn, $sequenceColumn] = match ($type) {
            'inquiry' => ['inquiry_prefix', 'next_inquiry_sequence'],
            'quotation' => ['quotation_prefix', 'next_quotation_sequence'],
            default => throw new InvalidArgumentException("Unknown number type [{$type}]."),
        };

        return DB::transaction(function () use ($workspaceId, $type, $prefixColumn, $sequenceColumn): string {
            ManufacturingSetting::forWorkspace($workspaceId);
            $settings = ManufacturingSetting::query()->where('workspace_id', $workspaceId)->lockForUpdate()->firstOrFail();
            $prefix = (string) $settings->{$prefixColumn};
            $digits = max(3, min(10, (int) $settings->number_digits));
            $sequence = max(1, (int) $settings->{$sequenceColumn});

            do {
                $number = sprintf('%s%0'.$digits.'d', $prefix, $sequence);
                $sequence++;
            } while ($this->taken($workspaceId, $type, $number));

            $settings->forceFill([$sequenceColumn => $sequence])->save();

            return $number;
        });
    }

    private function nextFromSequence(int $workspaceId, string $type): string
    {
        return DB::transaction(function () use ($workspaceId, $type): string {
            NumberSequence::query()->firstOrCreate(['workspace_id' => $workspaceId, 'type' => $type]);
            $row = NumberSequence::query()->where('workspace_id', $workspaceId)->where('type', $type)->lockForUpdate()->firstOrFail();
            $digits = max(3, min(10, (int) (ManufacturingSetting::query()->where('workspace_id', $workspaceId)->value('number_digits') ?? 5)));
            $sequence = max(1, (int) $row->next_value);
            do {
                $number = sprintf('%s%0'.$digits.'d', self::SEQUENCE_PREFIXES[$type], $sequence);
                $sequence++;
            } while ($this->taken($workspaceId, $type, $number));
            $row->forceFill(['next_value' => $sequence])->save();

            return $number;
        });
    }

    private function taken(int $workspaceId, string $type, string $number): bool
    {
        $inWorkspace = fn ($query) => $query->withTrashed()->where('workspace_id', $workspaceId);

        return match ($type) {
            'inquiry' => Inquiry::withTrashed()->where('workspace_id', $workspaceId)->where('number', $number)->exists(),
            'quotation' => Quotation::query()->where('number', $number)->whereHas('inquiry', $inWorkspace)->exists(),
            'order' => ManufacturingOrder::query()->where('workspace_id', $workspaceId)->where('number', $number)->exists(),
            'proforma' => ManufacturingOrder::query()->where('workspace_id', $workspaceId)->where('proforma_number', $number)->exists(),
            'po' => ManufacturingOrder::query()->where('workspace_id', $workspaceId)->where('po_number', $number)->exists(),
            'sample' => Sample::query()->where('number', $number)->whereHas('inquiry', $inWorkspace)->exists(),
        };
    }
}
