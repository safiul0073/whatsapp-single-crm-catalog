<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Storefront\Jobs\ResolveVisitorGeo;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\LiveSalesChat;
use App\Modules\Commerce\Storefront\Models\StorefrontPageView;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class VisitorTrackingService
{
    public function __construct(protected UserAgentParser $agents) {}

    /**
     * @param  array{visitor_key: string, path: string, referrer?: string|null}  $data
     */
    public function record(Request $request, int $workspaceId, array $data): StorefrontVisitor
    {
        $ip = $this->clientIp($request);
        $agent = Str::limit((string) ($request->header('X-Client-User-Agent') ?: $request->userAgent()), 495, '');
        $country = strtoupper((string) $request->header('X-Client-Country'));
        $country = preg_match('/^[A-Z]{2}$/', $country) && ! in_array($country, ['XX', 'T1'], true) ? $country : null;
        $city = $this->place($request->header('X-Client-City'));
        $region = $this->place($request->header('X-Client-Region'));
        $customerId = $this->customerId($request, $workspaceId);
        $now = now();

        $visitor = StorefrontVisitor::query()->firstOrNew(['workspace_id' => $workspaceId, 'visitor_key' => $data['visitor_key']]);
        if ($customerId && $visitor->exists && $visitor->customer_id && $visitor->customer_id !== $customerId && $this->isRealSignIn($visitor)) {
            $visitor = $this->startFreshVisitor($visitor);
        }
        $ipChanged = $visitor->ip !== $ip;
        $visitor->fill([
            'ip' => $ip,
            'user_agent' => $agent ?: null,
            'device' => $this->agents->device($agent),
            'os' => $this->agents->os($agent),
            'browser' => $this->agents->browser($agent),
            'last_seen_at' => $now,
        ]);
        if (! $visitor->exists) {
            $visitor->first_seen_at = $now;
        }
        if ($customerId) {
            $visitor->customer_id = $customerId;
        }
        if ($country) {
            $visitor->country_code = $country;
        }
        if ($city) {
            $visitor->city = $city;
            $visitor->region = $region ?? $visitor->region;
        }
        $visitor->save();

        StorefrontPageView::query()->create([
            'workspace_id' => $workspaceId,
            'visitor_id' => $visitor->id,
            'customer_id' => $customerId ?? $visitor->customer_id,
            'path' => Str::limit($data['path'], 495, ''),
            'referrer' => isset($data['referrer']) ? Str::limit($data['referrer'], 495, '') : null,
            'ip' => $ip,
            'country_code' => $visitor->country_code,
            'city' => $visitor->city,
            'region' => $visitor->region,
            'device' => $visitor->device,
            'os' => $visitor->os,
            'browser' => $visitor->browser,
            'viewed_at' => $now,
        ]);

        $retryGeo = ! $visitor->city && Cache::add('commerce:geoip:retry:'.$visitor->id, true, now()->addHour());
        if ($ip && ($ipChanged || $retryGeo)) {
            ResolveVisitorGeo::dispatch($visitor->id, $ip);
        }

        return $visitor;
    }

    /**
     * Old page views are always removed. A visitor is kept while they are a known customer or have a
     * chat, so the customer's profile and conversation outlive the page view retention period.
     */
    public function prune(CarbonInterface $cutoff): void
    {
        StorefrontPageView::query()->where('viewed_at', '<', $cutoff)->delete();
        DB::table(ProductFunnelService::TABLE)->where('happened_on', '<', $cutoff->toDateString())->delete();
        StorefrontVisitor::query()
            ->where('last_seen_at', '<', $cutoff)
            ->whereNull('customer_id')
            ->whereNotIn('id', LiveSalesChat::query()->select('visitor_id'))
            ->delete();
    }

    /** False when staff only typed the customer's details in and nobody has signed in as them yet. */
    private function isRealSignIn(StorefrontVisitor $visitor): bool
    {
        $customer = $visitor->customer;

        return $customer !== null && ! ($customer->source === 'admin' && $customer->last_login_at === null);
    }

    /**
     * Another customer signed in on this browser. The previous customer keeps their visitor record,
     * chat and history under a retired key, and the browser starts again as a new visitor.
     */
    private function startFreshVisitor(StorefrontVisitor $previous): StorefrontVisitor
    {
        $key = $previous->visitor_key;
        $previous->forceFill(['visitor_key' => (string) Str::uuid()])->save();

        return new StorefrontVisitor(['workspace_id' => $previous->workspace_id, 'visitor_key' => $key]);
    }

    /** Normalises a geo header forwarded by the storefront edge (Cloudflare / Vercel, possibly URL-encoded). */
    private function place(?string $value): ?string
    {
        $value = trim(strip_tags(rawurldecode((string) $value)));

        return $value === '' || mb_strlen($value) > 120 || ! preg_match('/^[\p{L}\p{M}\p{N} .,\'()-]+$/u', $value) ? null : $value;
    }

    private function clientIp(Request $request): ?string
    {
        $ip = trim((string) $request->header('X-Client-Ip'));

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : $request->ip();
    }

    /** Resolves the customer without rejecting the request when the token is missing or invalid. */
    public function customerId(Request $request, int $workspaceId): ?int
    {
        $bearer = $request->bearerToken();
        if (! $bearer) {
            return null;
        }
        $token = PersonalAccessToken::findToken($bearer);
        if (! $token || ! $token->can('storefront') || ($token->expires_at && $token->expires_at->isPast())) {
            return null;
        }
        // Staff browsing as a customer must not count as that customer's visit.
        if ($token->can(StaffCustomerLoginService::ABILITY)) {
            return null;
        }
        $customer = $token->tokenable;

        return $customer instanceof Customer && $customer->workspace_id === $workspaceId ? $customer->id : null;
    }
}
