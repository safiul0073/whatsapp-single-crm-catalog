<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Models\User;
use App\Modules\AuditLog\Services\AuditLogService;
use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Commerce\Storefront\Models\Customer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Lets store staff open the storefront signed in as a customer, through a one-time link and a short session.
 */
class StaffCustomerLoginService
{
    /** Token ability that marks a session opened by staff instead of the customer. */
    public const ABILITY = 'staff-session';

    private const CODE_SECONDS = 60;

    private const SESSION_MINUTES = 60;

    public function __construct(private StorefrontUrl $urls, private AuditLogService $audit, private CustomerService $customers) {}

    /**
     * Returns a storefront address that signs the browser in once, within a minute.
     */
    public function link(Customer $customer, User $staff): string
    {
        $code = Str::random(64);
        Cache::put($this->key($code), ['workspace_id' => $customer->workspace_id, 'customer_id' => $customer->id, 'staff_id' => $staff->id], self::CODE_SECONDS);
        $this->audit->logCustom('commerce.customer.staff_login', ['workspace_id' => $customer->workspace_id, 'customer_id' => $customer->id, 'staff_id' => $staff->id]);

        return $this->urls->path($customer->workspace_id, 'api/auth/staff?code='.$code);
    }

    /**
     * Exchanges a one-time code for a customer session. The customer's own last login is left untouched.
     *
     * @return array{token: string, expires_at: string, customer: array<string, mixed>}
     */
    public function exchange(int $workspaceId, string $code): array
    {
        // The lock makes the code single-use on cache stores whose pull is not atomic.
        $grant = Cache::add($this->key($code).':used', true, self::CODE_SECONDS * 2) ? Cache::pull($this->key($code)) : null;
        abort_unless(is_array($grant) && $grant['workspace_id'] === $workspaceId, 422, 'This login link has expired. Open the customer again from the dashboard.');

        $customer = Customer::query()->with('contact')->where('workspace_id', $workspaceId)->find($grant['customer_id']);
        abort_unless($customer?->contact && ! $customer->contact->blocked_at, 422, 'This customer account is not available.');

        $expires = now()->addMinutes(self::SESSION_MINUTES);

        return [
            'token' => $customer->createToken('staff:'.$grant['staff_id'], ['storefront', self::ABILITY], $expires)->plainTextToken,
            'expires_at' => $expires->toIso8601String(),
            'customer' => $this->customers->profile($customer),
        ];
    }

    private function key(string $code): string
    {
        return 'commerce:staff-customer-login:'.hash('sha256', $code);
    }
}
