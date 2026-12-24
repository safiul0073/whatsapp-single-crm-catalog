<?php

namespace App\Modules\Commerce\Storefront\Jobs;

use App\Modules\Commerce\Storefront\Services\LiveSalesAlertService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells the team what one visitor did, away from the visitor's own request.
 */
class SendLiveSalesAlert implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** @param  int|null  $subjectId  The message or call the alert is about. */
    public function __construct(public string $type, public int $visitorId, public ?int $subjectId = null)
    {
        $this->onQueue('commerce-orders');
    }

    public function handle(LiveSalesAlertService $alerts): void
    {
        $alerts->deliver($this->type, $this->visitorId, $this->subjectId);
    }
}
