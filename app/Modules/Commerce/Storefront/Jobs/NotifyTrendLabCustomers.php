<?php

namespace App\Modules\Commerce\Storefront\Jobs;

use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Commerce\Storefront\Models\TrendIdea;
use App\Modules\Commerce\Storefront\Models\TrendUpdate;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells everyone who suggested, voted for or would buy an idea that it moved on.
 */
class NotifyTrendLabCustomers implements ShouldQueue
{
    use Queueable;

    /** A second try would tell the first customers twice. */
    public int $tries = 1;

    public function __construct(public int $updateId)
    {
        $this->onQueue('commerce-orders');
    }

    public function handle(StorefrontUrl $urls): void
    {
        $update = TrendUpdate::query()->with('idea')->find($this->updateId);
        $idea = $update?->idea;
        if (! $idea || $idea->status !== TrendIdea::PUBLISHED) {
            return;
        }
        $title = __('Trend Lab: :title', ['title' => $idea->title]);
        $body = implode("\n\n", array_filter([
            __('“:title” is now at this step: :stage.', ['title' => $idea->title, 'stage' => TrendIdea::stageLabels()[$update->stage]]),
            $update->message,
            $urls->path($idea->workspace_id, 'trend-lab/'.$idea->id),
        ]));

        $idea->interests()->pluck('customer_id')->push($idea->customer_id)->filter()->unique()
            ->each(function (int $customer) use ($idea, $title, $body): void {
                $job = new NotifyCustomerAlert($idea->workspace_id, $customer, $title, $body, ['type' => 'trend_idea', 'trend_idea_id' => (string) $idea->id]);
                $job->optional = true;
                dispatch($job);
            });
    }
}
