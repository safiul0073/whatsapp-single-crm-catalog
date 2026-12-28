<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** The order list's filters and tab counts, shared by the panel and the owner app. */
class OrderListService
{
    /**
     * @param  array{search?: ?string, status?: ?string, source?: ?string, payment_state?: ?string, contact_id?: int|string|null, from?: ?string, to?: ?string}  $filters  dates are read in the signed-in person's timezone
     * @param  bool  $searchCustomers  false keeps names, phones and emails out of the search
     * @return Builder<Order>
     */
    public function query(int $workspaceId, array $filters, bool $searchCustomers = true): Builder
    {
        $query = Order::query()->where('workspace_id', $workspaceId);

        if (filled($filters['search'] ?? null)) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search, $searchCustomers) {
                $q->where('number', 'like', "%{$search}%")
                    ->orWhere('tracking_code', 'like', "%{$search}%")
                    ->orWhere('tracking_number', 'like', "%{$search}%");
                if (! $searchCustomers) {
                    return;
                }
                $q->orWhere('customer_snapshot->name', 'like', "%{$search}%")
                    ->orWhere('customer_snapshot->phone', 'like', "%{$search}%")
                    ->orWhere('customer_snapshot->email', 'like', "%{$search}%")
                    ->orWhereHas('contact', function ($cq) use ($search) {
                        $cq->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        if (filled($filters['status'] ?? null)) {
            $status = (string) $filters['status'];
            if ($status === 'awaiting_payment') {
                $query->whereIn('status', ['awaiting_payment', 'quoted', 'needs_details']);
            } elseif ($status === 'processing') {
                $query->whereIn('status', ['processing', 'packed']);
            } elseif ($status === 'completed') {
                $query->whereIn('status', ['completed', 'delivered']);
            } else {
                $query->where('status', $status);
            }
        }

        if (filled($filters['source'] ?? null)) {
            $query->where('source', (string) $filters['source']);
        }

        if (filled($filters['payment_state'] ?? null)) {
            $query->where('payment_state', (string) $filters['payment_state']);
        }

        if (filled($filters['contact_id'] ?? null)) {
            $query->where('contact_id', (int) $filters['contact_id']);
        }

        if (filled($filters['from'] ?? null)) {
            $query->where('created_at', '>=', Carbon::parse($filters['from'], display_timezone())->startOfDay()->utc());
        }

        if (filled($filters['to'] ?? null)) {
            $query->where('created_at', '<=', Carbon::parse($filters['to'], display_timezone())->endOfDay()->utc());
        }

        return $query;
    }

    /**
     * @return Collection<string, int>
     */
    public function statusCounts(int $workspaceId): Collection
    {
        return Order::query()
            ->where('workspace_id', $workspaceId)
            ->selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');
    }
}
