<?php

namespace App\Modules\Manufacturing\Services;

use App\Models\User;
use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\Shipment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ShipmentService
{
    public function __construct(private InquiryService $inquiries, private MediaService $media) {}

    /**
     * The balance must be paid before goods leave the factory.
     *
     * @param  array{carrier: string, tracking_number?: string|null, tracking_url?: string|null, cartons?: int|string|null, notes?: string|null}  $data
     * @param  list<UploadedFile>  $files
     */
    public function ship(ManufacturingOrder $order, array $data, array $files, User $actor): Shipment
    {
        if ($order->status !== ManufacturingOrder::READY_TO_SHIP) {
            throw ValidationException::withMessages(['shipment' => __('Finish every production stage before shipping.')]);
        }
        if (! $order->fullyPaid()) {
            throw ValidationException::withMessages(['shipment' => __('The balance must be paid before shipping.')]);
        }

        return DB::transaction(function () use ($order, $data, $files, $actor): Shipment {
            $shipment = $order->shipments()->create([
                'carrier' => $data['carrier'],
                'tracking_number' => $data['tracking_number'] ?? null,
                'tracking_url' => $data['tracking_url'] ?? null,
                'cartons' => $data['cartons'] ?? null,
                'notes' => $data['notes'] ?? null,
                'shipped_at' => now(),
            ]);
            $this->media->storeMany($order->inquiry, 'shipment', $shipment->id, $files, 'staff', $actor->id);
            $order->stages()->where('key', 'shipment')->update(['status' => 'done', 'progress' => 100, 'started_at' => now(), 'completed_at' => now()]);
            $order->update(['status' => ManufacturingOrder::SHIPPED]);
            $this->inquiries->event($order->inquiry, 'order_shipped', __('Order :number shipped with :carrier', ['number' => $order->number, 'carrier' => $shipment->carrier]).($shipment->tracking_number ? ' · '.$shipment->tracking_number : ''), 'customer', 'staff', $actor->id);

            return $shipment;
        });
    }
}
