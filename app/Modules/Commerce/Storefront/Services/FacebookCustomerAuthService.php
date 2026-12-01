<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Modules\Contacts\Models\Contact;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Contracts\User as SocialUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\FacebookProvider;
use Throwable;

/**
 * Facebook sign-in for storefront customers, using each store's own Facebook app.
 */
class FacebookCustomerAuthService
{
    public function __construct(private CustomerService $customers) {}

    public function available(int $workspace): bool
    {
        return $this->credentials($workspace) !== null;
    }

    public function authorizeUrl(int $workspace, string $state, string $redirect): string
    {
        $provider = $this->provider($workspace, $redirect);
        $configId = $this->credentials($workspace)['config_id'] ?? null;
        $parameters = ['state' => $state];
        if ($configId) {
            // Facebook Login for Business apps take their permissions from a login configuration instead of scopes.
            $provider->setScopes([]);
            $parameters['config_id'] = $configId;
        }

        return $provider->with($parameters)->redirect()->getTargetUrl();
    }

    /**
     * Exchange the OAuth code and return the matching (or newly created) customer.
     */
    public function resolve(int $workspace, string $redirect, ?Customer $current): Customer
    {
        $provider = $this->provider($workspace, $redirect);
        try {
            $user = $provider->user();
        } catch (Throwable) {
            abort(422, 'Facebook sign-in failed. Please try again.');
        }
        $facebookId = (string) $user->getId();
        abort_if($facebookId === '', 422, 'Facebook sign-in failed. Please try again.');

        return DB::transaction(function () use ($workspace, $facebookId, $user, $current): Customer {
            $customer = Customer::query()->where('workspace_id', $workspace)->where('facebook_id', $facebookId)->lockForUpdate()->first();
            if (! $customer && $current && $current->workspace_id === $workspace) {
                abort_if($current->facebook_id && $current->facebook_id !== $facebookId, 409, 'A different Facebook account is already linked.');
                $current->update(['facebook_id' => $facebookId]);
                $customer = $current;
            }
            if (! $customer) {
                $customer = $this->create($workspace, $facebookId, $user);
            }
            abort_if($customer->contact->blocked_at, 403);

            return $customer;
        });
    }

    public function validRedirect(int $workspace, string $redirect): bool
    {
        $host = strtolower((string) parse_url($redirect, PHP_URL_HOST));
        $path = (string) parse_url($redirect, PHP_URL_PATH);

        return $host !== '' && $path === '/api/auth/facebook/callback'
            && StoreDomain::query()->where('workspace_id', $workspace)->where('host', $host)->exists();
    }

    private function create(int $workspace, string $facebookId, SocialUser $user): Customer
    {
        $email = $user->getEmail();
        // Contacts are unique by email; never attach to an existing contact by an unverified email.
        if ($email && Contact::query()->where('workspace_id', $workspace)->where('email', $email)->exists()) {
            $email = null;
        }
        $contact = Contact::query()->create([
            'workspace_id' => $workspace,
            'name' => $user->getName() ?: 'Facebook customer',
            'email' => $email,
            'source' => 'website',
        ]);
        $customer = $this->customers->enroll($contact);
        $customer->update(['facebook_id' => $facebookId, 'registered_at' => $customer->registered_at ?? now()]);

        return $customer;
    }

    private function provider(int $workspace, string $redirect): FacebookProvider
    {
        $credentials = $this->credentials($workspace);
        abort_unless($credentials !== null, 403, 'Facebook login is disabled.');

        /** @var FacebookProvider $provider */
        $provider = Socialite::buildProvider(FacebookProvider::class, ['client_id' => $credentials['client_id'], 'client_secret' => $credentials['client_secret'], 'redirect' => $redirect]);

        return $provider->stateless();
    }

    /**
     * @return array{client_id: string, client_secret: string, config_id: string|null}|null
     */
    private function credentials(int $workspace): ?array
    {
        $config = (array) (StorefrontSetting::query()->where('workspace_id', $workspace)->first()?->config ?? []);
        if (! ($config['facebook_login'] ?? false) || blank($config['facebook_app_id'] ?? null) || blank($config['facebook_app_secret'] ?? null)) {
            return null;
        }
        try {
            $secret = Crypt::decryptString($config['facebook_app_secret']);
        } catch (DecryptException) {
            return null;
        }

        return ['client_id' => (string) $config['facebook_app_id'], 'client_secret' => $secret, 'config_id' => filled($config['facebook_config_id'] ?? null) ? (string) $config['facebook_config_id'] : null];
    }
}
