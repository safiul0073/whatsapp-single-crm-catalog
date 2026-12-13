<?php

namespace App\Modules\MetaSocial\Services;

use App\Modules\Settings\Models\Setting;
use Illuminate\Support\Facades\Cache;

class MetaSocialSettingsService
{
    protected const CACHE_KEY = 'meta_social_settings';

    protected array $defaults = [
        'meta_social_graph_api_version' => 'v20.0',
        'meta_social_app_id' => '',
        'meta_social_app_secret' => '',
        'meta_social_default_verify_token' => '',
        'meta_social_webhook_base_url' => '',
        'meta_social_embedded_signup_enabled' => '0',
        'meta_social_messenger_config_id' => '',
        'meta_social_instagram_config_id' => '',
        'meta_social_webhook_forward_urls' => '',
    ];

    /**
     * Legacy Messenger/Instagram keys now owned by the shared Meta app settings.
     */
    protected array $sharedKeys = [
        'meta_social_graph_api_version' => 'meta_graph_api_version',
        'meta_social_app_id' => 'meta_app_id',
        'meta_social_app_secret' => 'meta_app_secret',
        'meta_social_default_verify_token' => 'meta_default_verify_token',
        'meta_social_webhook_base_url' => 'meta_webhook_base_url',
    ];

    public function __construct(protected MetaAppSettingsService $metaApp) {}

    public function all(): array
    {
        return Cache::remember(self::CACHE_KEY, 86400, function (): array {
            $values = Setting::query()
                ->whereIn('key', array_keys($this->defaults))
                ->pluck('value', 'key')
                ->toArray();

            return array_replace($this->defaults, $values);
        });
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (isset($this->sharedKeys[$key]) && ($shared = $this->metaApp->filled($this->sharedKeys[$key])) !== null) {
            return $shared;
        }

        return $this->all()[$key] ?? $default;
    }

    public function update(array $settings): void
    {
        foreach (array_intersect_key($settings, $this->defaults) as $key => $value) {
            Setting::query()->updateOrCreate(['key' => $key], ['value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value]);
        }

        Cache::forget(self::CACHE_KEY);
    }

    public function graphApiVersion(): string
    {
        return MetaAppSettingsService::normalizeGraphApiVersion((string) $this->get('meta_social_graph_api_version', 'v20.0'), 'v20.0');
    }

    public function webhookBaseUrl(): ?string
    {
        $value = trim((string) $this->get('meta_social_webhook_base_url', ''));

        return $value !== '' ? rtrim($value, '/') : null;
    }

    /**
     * Base URLs of other platforms on the same Meta app that should receive Page and Instagram
     * events this platform has no account for (Meta allows only one callback URL for them).
     *
     * @return list<string>
     */
    public function forwardUrls(): array
    {
        $own = rtrim((string) config('app.url'), '/');

        return collect(preg_split('/[\s,]+/', (string) $this->get('meta_social_webhook_forward_urls', '')) ?: [])
            ->map(fn (string $url): string => rtrim(trim($url), '/'))
            ->filter(fn (string $url): bool => str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false && $url !== $own)
            ->unique()
            ->values()
            ->all();
    }

    public function enabled(string $key): bool
    {
        return filter_var($this->get($key, false), FILTER_VALIDATE_BOOLEAN);
    }

    public function embeddedSignupReady(string $provider): bool
    {
        $configKey = $provider === 'instagram' ? 'meta_social_instagram_config_id' : 'meta_social_messenger_config_id';

        return $this->enabled('meta_social_embedded_signup_enabled')
            && trim((string) $this->get('meta_social_app_id', '')) !== ''
            && trim((string) $this->get('meta_social_app_secret', '')) !== ''
            && trim((string) $this->get($configKey, '')) !== '';
    }
}
