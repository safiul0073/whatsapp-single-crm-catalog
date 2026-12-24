<?php

namespace App\Modules\Commerce\Jobs;

use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Services\FollowUpService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendFollowUp implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Sent at most once: a missed question is better than the same one twice. */
    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function __construct(public int $orderId, public int $days)
    {
        $this->onQueue('commerce-orders');
    }

    public function uniqueId(): string
    {
        return 'follow-up:'.$this->orderId.':'.$this->days;
    }

    public function handle(FollowUpService $followUps): void
    {
        $order = Order::query()->find($this->orderId);
        if ($order) {
            $followUps->send($order, $this->days);
        }
    }
}
