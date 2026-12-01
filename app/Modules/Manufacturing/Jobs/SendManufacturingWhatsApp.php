<?php

namespace App\Modules\Manufacturing\Jobs;

use App\Modules\Manufacturing\Models\InquiryEvent;
use App\Modules\Manufacturing\Services\ManufacturingWhatsAppService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendManufacturingWhatsApp implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $uniqueFor = 600;

    public function __construct(public int $eventId) {}

    public function uniqueId(): string
    {
        return 'mfg-whatsapp:'.$this->eventId;
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(ManufacturingWhatsAppService $whatsapp): void
    {
        $event = InquiryEvent::query()->with('inquiry.contact')->find($this->eventId);
        if ($event?->inquiry) {
            $whatsapp->send($event);
        }
    }
}
