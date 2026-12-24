<?php

namespace App\Modules\Commerce\Storefront\Jobs;

use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Services\CustomerBadgeService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Recalculates customer badges for one customer, the customer behind one order, or a whole store.
 */
class RefreshCustomerBadges implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $workspaceId, public ?int $customerId = null, public ?int $orderId = null, public string $reason = 'recalculated') {}

    public static function forCustomer(Customer $customer, string $reason = 'recalculated'): void
    {
        self::dispatch((int) $customer->workspace_id, (int) $customer->id, null, $reason)->afterCommit();
    }

    public static function forOrder(Order $order): void
    {
        self::dispatch((int) $order->workspace_id, null, (int) $order->id, 'order')->afterCommit();
    }

    public static function forWorkspace(int $workspaceId): void
    {
        self::dispatch($workspaceId)->afterCommit();
    }

    public function handle(CustomerBadgeService $badges): void
    {
        if ($this->orderId !== null) {
            $order = Order::query()->where('workspace_id', $this->workspaceId)->find($this->orderId);
            if ($order) {
                $badges->refreshForOrder($order, $this->reason);
            }

            return;
        }
        if ($this->customerId !== null) {
            $customer = Customer::query()->where('workspace_id', $this->workspaceId)->find($this->customerId);
            if ($customer) {
                $badges->refresh($customer, $this->reason);
            }

            return;
        }
        $badges->refreshWorkspace($this->workspaceId);
    }
}
