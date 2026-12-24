<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Storefront\Jobs\NotifyCustomerAlert;
use App\Modules\SystemNotifications\Services\SystemNotificationService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Sends refund, withdrawal and Trend Lab updates once the surrounding transaction has committed.
 */
class ReferralNotifier
{
    public function __construct(private SystemNotificationService $notifications) {}

    /**
     * @param  array<string, string>  $data
     * @param  bool  $optional  news the customer can turn off per channel
     */
    public function customer(int $workspace, ?int $customer, string $title, string $body, array $data = [], bool $optional = false): void
    {
        if (! $customer) {
            return;
        }
        DB::afterCommit(fn () => rescue(function () use ($workspace, $customer, $title, $body, $data, $optional): void {
            $job = new NotifyCustomerAlert($workspace, $customer, $title, $body, $data);
            $job->optional = $optional;
            dispatch($job);
        }, report: true));
    }

    public function owner(int $workspace, string $title, string $body, string $url): void
    {
        DB::afterCommit(fn () => rescue(function () use ($workspace, $title, $body, $url): void {
            $owner = Workspace::query()->find($workspace)?->owner;
            if ($owner) {
                $this->notifications->send($owner, ['title' => $title, 'body' => $body, 'url' => $url], 'commerce');
            }
        }, report: true));
    }
}
