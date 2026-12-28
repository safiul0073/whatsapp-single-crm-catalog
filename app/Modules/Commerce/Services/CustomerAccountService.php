<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Contacts\Models\Contact;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Store customer accounts: the list staff search and filter, and adding, changing and removing an account.
 */
class CustomerAccountService
{
    /** Orders that count as a sale. */
    public const SOLD_STATUSES = ['paid', 'processing', 'packed', 'shipped', 'completed'];

    /**
     * @param  array{badge?: int|null, search?: string|null, from?: Carbon|null, to?: Carbon|null, sales?: string|null}  $filters  dates in the signed-in person's timezone
     */
    public function list(int $workspaceId, array $filters): LengthAwarePaginator
    {
        $query = Customer::query()
            ->with(['contact', 'addresses', 'currentBadgeAward.badge'])
            ->withCount('orders')
            ->where('workspace_id', $workspaceId);

        if ($filters['badge'] ?? null) {
            $query->whereHas('currentBadgeAward', fn ($q) => $q->where('badge_id', $filters['badge']));
        }

        if (filled($filters['search'] ?? null)) {
            $search = addcslashes(trim($filters['search']), '\\%_');
            $query->where(function ($q) use ($search): void {
                $q->where('verified_phone', 'like', "%{$search}%")
                    ->orWhereHas('contact', function ($cq) use ($search): void {
                        $cq->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('city', 'like', "%{$search}%")
                            ->orWhere('country', 'like', "%{$search}%");
                    });
            });
        }

        if ($filters['from'] ?? null) {
            $query->where('registered_at', '>=', $filters['from']->copy()->startOfDay()->utc());
        }

        if ($filters['to'] ?? null) {
            $query->where('registered_at', '<=', $filters['to']->copy()->endOfDay()->utc());
        }

        $soldOrders = fn ($q) => $q->whereIn('status', self::SOLD_STATUSES);

        match ($filters['sales'] ?? null) {
            'sold' => $query->whereHas('orders', $soldOrders),
            'unsold' => $query->whereDoesntHave('orders', $soldOrders),
            default => null,
        };

        return $query->latest('registered_at')->latest('id')->paginate(25)->withQueryString();
    }

    /**
     * What each contact has spent, one row per currency.
     *
     * @param  Collection<int, int|null>  $contactIds
     * @return Collection<int, Collection<int, Order>>
     */
    public function spending(int $workspaceId, Collection $contactIds): Collection
    {
        return Order::query()
            ->where('workspace_id', $workspaceId)
            ->whereIn('contact_id', $contactIds->filter()->unique()->values())
            ->whereIn('status', self::SOLD_STATUSES)
            ->selectRaw('contact_id, currency, sum(total) as total_spent')
            ->groupBy('contact_id', 'currency')
            ->get()
            ->groupBy('contact_id');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(int $workspaceId, array $data): Customer
    {
        return DB::transaction(function () use ($workspaceId, $data): Customer {
            $contact = Contact::query()->where('workspace_id', $workspaceId)->where('phone', $data['phone'])->first();
            if ($contact) {
                $contact->update(array_filter([
                    'name' => $data['name'],
                    'email' => $data['email'] ?? null,
                ]));
            } else {
                $contact = Contact::query()->create([
                    'workspace_id' => $workspaceId,
                    'phone' => $data['phone'],
                    'name' => $data['name'],
                    'email' => $data['email'] ?? null,
                    'country' => $data['address']['country'] ?? null,
                    'city' => $data['address']['city'] ?? null,
                ]);
            }

            $customer = Customer::query()->create(array_filter([
                'workspace_id' => $workspaceId,
                'contact_id' => $contact->id,
                'source' => 'admin',
                'registered_at' => now(),
                'password' => $data['password'] ?? null,
            ], fn ($value): bool => $value !== null));

            $this->saveDefaultAddress($customer, $data);

            return $customer;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  bool  $clearsBlanks  an address part left empty is removed; the classic panel keeps its old value
     */
    public function update(Customer $customer, array $data, bool $clearsBlanks = false): void
    {
        DB::transaction(function () use ($customer, $data, $clearsBlanks): void {
            $contact = $customer->contact;
            $phoneChanged = $contact?->phone !== $data['phone'];

            $contact?->update([
                'name' => $data['name'],
                'phone' => $data['phone'],
                'email' => $data['email'] ?? null,
            ]);

            if ($phoneChanged && $customer->verified_phone !== $data['phone']) {
                $customer->verified_phone = null;
                $customer->verified_at = null;
            }
            if (filled($data['password'] ?? null)) {
                $customer->password = $data['password'];
            }
            $customer->save();

            $this->saveDefaultAddress($customer, $data, $clearsBlanks);
        });
    }

    /** Removes the store login and saved addresses. The contact and past orders are kept. */
    public function delete(Customer $customer): void
    {
        DB::transaction(function () use ($customer): void {
            $customer->tokens()->delete();
            $customer->addresses()->delete();
            $customer->delete();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function saveDefaultAddress(Customer $customer, array $data, bool $clearsBlanks = false): void
    {
        $address = collect($data['address'] ?? [])->only(['line1', 'line2', 'city', 'state', 'postal_code', 'country'])->filter(fn ($value): bool => filled($value));
        if (blank($address->get('line1'))) {
            return;
        }

        $record = $customer->addresses()->where('is_default', true)->first() ?? $customer->addresses()->oldest('id')->first();
        $payload = ['name' => $data['name'], 'phone' => $data['phone'], ...$address->all()];

        if ($record) {
            $kept = collect($record->address)->except($clearsBlanks ? ['line2', 'city', 'state', 'postal_code', 'country'] : []);
            $record->update(['address' => [...$kept, ...$payload], 'is_default' => true]);

            return;
        }

        $customer->addresses()->create([
            'workspace_id' => $customer->workspace_id,
            'label' => 'Home',
            'address' => $payload,
            'is_default' => true,
        ]);
    }
}
