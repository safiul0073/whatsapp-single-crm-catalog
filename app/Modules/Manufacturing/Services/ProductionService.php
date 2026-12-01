<?php

namespace App\Modules\Manufacturing\Services;

use App\Models\User;
use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\ProductionStage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Production tracking: fabric, cutting, printing, embroidery, sewing, QC, finishing,
 * packing and shipment, each with dates, progress, notes and photos/videos.
 */
class ProductionService
{
    public function __construct(private InquiryService $inquiries, private MediaService $media) {}

    /**
     * @param  array{status: string, progress?: int|string|null, planned_start?: string|null, planned_end?: string|null, notes?: string|null, customer_visible?: bool}  $data
     * @param  list<UploadedFile>  $files
     */
    public function update(ProductionStage $stage, array $data, array $files, bool $mediaVisible, User $actor): ProductionStage
    {
        $order = ManufacturingOrder::query()->findOrFail($stage->order_id);
        $stage->setRelation('order', $order);
        $working = in_array($data['status'], ['in_progress', 'done'], true);
        if ($working && ! in_array($order->status, [ManufacturingOrder::IN_PRODUCTION, ManufacturingOrder::READY_TO_SHIP], true)) {
            throw ValidationException::withMessages(['status' => __('Production has not started yet: the advance payment is still due.')]);
        }
        if ($stage->key === 'shipment' && $data['status'] === 'done' && $order->status !== ManufacturingOrder::SHIPPED) {
            throw ValidationException::withMessages(['status' => __('Record a shipment to complete this stage.')]);
        }

        return DB::transaction(function () use ($stage, $data, $files, $mediaVisible, $actor, $order): ProductionStage {
            $previous = $stage->status;
            $progress = $data['status'] === 'done' ? 100 : ($data['status'] === 'pending' ? 0 : max(0, min(99, (int) ($data['progress'] ?? $stage->progress))));
            $stage->update([
                'status' => $data['status'],
                'progress' => $progress,
                'planned_start' => $data['planned_start'] ?? null,
                'planned_end' => $data['planned_end'] ?? null,
                'notes' => $data['notes'] ?? null,
                'customer_visible' => (bool) ($data['customer_visible'] ?? true),
                'started_at' => $stage->started_at ?? (in_array($data['status'], ['in_progress', 'done'], true) ? now() : null),
                'completed_at' => $data['status'] === 'done' ? ($stage->completed_at ?? now()) : null,
            ]);
            $added = $this->media->storeMany($order->inquiry, 'stage', $stage->id, $files, 'staff', $actor->id, $mediaVisible && $stage->customer_visible);
            $visibility = $stage->customer_visible ? 'customer' : 'internal';
            if ($previous !== $stage->status) {
                $label = match ($stage->status) {
                    'in_progress' => __(':stage started', ['stage' => $stage->label]),
                    'done' => __(':stage completed', ['stage' => $stage->label]),
                    'skipped' => __(':stage skipped', ['stage' => $stage->label]),
                    default => __(':stage reset to pending', ['stage' => $stage->label]),
                };
                $this->inquiries->event($order->inquiry, 'stage_'.$stage->key.'_'.$stage->status, $label, $visibility, 'staff', $actor->id, ['stage' => $stage->key]);
            } elseif ($added !== []) {
                $this->inquiries->event($order->inquiry, 'stage_'.$stage->key.'_media', trans_choice(':stage: :count new update|:stage: :count new updates', count($added), ['stage' => $stage->label, 'count' => count($added)]), $mediaVisible ? $visibility : 'internal', 'staff', $actor->id, ['stage' => $stage->key]);
            }
            $this->checkReadyToShip($order, $actor);

            return $stage;
        });
    }

    /**
     * Moves the order to ready-to-ship once every stage before shipment is done or skipped.
     */
    public function checkReadyToShip(ManufacturingOrder $order, User $actor): void
    {
        if ($order->status !== ManufacturingOrder::IN_PRODUCTION) {
            return;
        }
        $open = $order->stages()->where('key', '!=', 'shipment')->whereNotIn('status', ['done', 'skipped'])->exists();
        if (! $open) {
            $order->update(['status' => ManufacturingOrder::READY_TO_SHIP]);
            $this->inquiries->event($order->inquiry, 'order_ready_to_ship', __('Order :number is packed and ready to ship', ['number' => $order->number]), 'customer', 'staff', $actor->id);
        }
    }

    /**
     * Completed share of the work, ignoring skipped stages.
     */
    public function percentComplete(ManufacturingOrder $order): int
    {
        $stages = $order->stages->where('status', '!=', 'skipped');

        return $stages->isEmpty() ? 0 : (int) round($stages->sum('progress') / $stages->count());
    }
}
