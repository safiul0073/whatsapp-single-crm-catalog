<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Chatbots\Models\ChatbotWidget;
use App\Modules\Commerce\Models\Brand;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Storefront\Http\Resources\ProductResource;
use App\Modules\Commerce\Storefront\Models\LiveStream;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontContent;
use App\Modules\Commerce\Storefront\Models\StorefrontPage;
use App\Modules\Commerce\Storefront\Models\StorefrontSection;
use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Modules\Commerce\Storefront\Models\StorefrontSlider;
use App\Modules\Manufacturing\AiTools\ManufacturingGuideTool;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CmsService
{
    public const TYPES = ['hero_slider', 'category_grid', 'category_carousel', 'product_carousel', 'promo_banner', 'cta', 'content_grid', 'brand_strip', 'testimonials', 'rich_text', 'newsletter', 'countdown_deal', 'benefit_banner', 'live_videos'];

    public const SECRET_KEYS = ['platform_secret', 'session_secret', 'revalidation_secret', 'preview_secret'];

    public function validateSection(array $section): array
    {
        Validator::make($section, ['type' => 'required|in:'.implode(',', self::TYPES), 'config' => 'required|array', 'active' => 'boolean', 'visibility' => 'in:all,desktop,mobile', 'starts_at' => 'nullable|date', 'ends_at' => 'nullable|date|after:starts_at'])->validate();
        $common = ['title' => 'nullable|string|max:200', 'subtitle' => 'nullable|string|max:1000', 'button_text' => 'nullable|string|max:80', 'button_link' => ['nullable', 'string', 'max:2048', 'regex:#^(?:/(?!/)|https?://|#)#']];
        $rules = match ($section['type']) {
            'hero_slider' => ['slider_id' => 'required|integer'],
            'product_carousel' => ['source' => 'required|in:featured,new-arrivals,best-sellers,deals,category,brand,manual', 'category' => 'nullable|string|max:150', 'brand' => 'nullable|string|max:150', 'product_ids' => 'nullable|array|max:24', 'product_ids.*' => 'integer', 'limit' => 'nullable|integer|min:1|max:24'],
            'live_videos' => ['limit' => 'nullable|integer|min:1|max:24'],
            'promo_banner','content_grid','testimonials' => ['items' => 'nullable|array|max:12', 'items.*.title' => 'nullable|string|max:200', 'items.*.text' => 'nullable|string|max:2000', 'items.*.image' => ['nullable', 'string', 'max:2048', 'regex:#^(?:/(?!/)|https?://)#'], 'items.*.link' => ['nullable', 'string', 'max:2048', 'regex:#^(?:/(?!/)|https?://|#)#']],
            'benefit_banner' => ['items' => 'nullable|array|max:12', 'items.*.title' => 'nullable|string|max:200', 'items.*.text' => 'nullable|string|max:2000'],
            'rich_text' => ['text' => 'required|string|max:30000'],
            'countdown_deal' => ['ends_at' => 'required|date', 'image' => ['nullable', 'string', 'max:2048', 'regex:#^(?:/(?!/)|https?://)#']],
            default => [],
        };
        $section['config'] = Validator::make($section['config'], array_merge($common, $rules))->validate();

        return $section;
    }

    public const CHAT_CHANNEL_DEFAULTS = [
        'enabled' => false, 'position' => 'bottom-right', 'layout' => 'stacked', 'tooltip' => 'Need help? Chat with us',
        'whatsapp' => ['enabled' => false, 'phone' => '', 'message' => ''],
        'messenger' => ['enabled' => false, 'page_id' => ''],
        'telegram' => ['enabled' => false, 'username' => ''],
        'custom_chatbot' => ['enabled' => false, 'source' => 'marketing_chatbot', 'title' => 'AI Assistant', 'icon' => 'bot', 'widget_token' => '', 'script_url' => '', 'direct_url' => ''],
    ];

    public static function settingsCacheKey(int $workspace): string
    {
        return 'storefront_cms_settings_'.$workspace;
    }

    public static function forgetSettingsCache(int $workspace): void
    {
        Cache::forget(self::settingsCacheKey($workspace));
    }

    public function settings(int $workspace): array
    {
        return Cache::remember(
            self::settingsCacheKey($workspace),
            60,
            fn (): array => $this->buildSettings($workspace),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSettings(int $workspace): array
    {
        $rawConfig = (array) (StorefrontSetting::query()->where('workspace_id', $workspace)->first()?->config ?? []);
        $settings = array_replace(
            [
                'name' => 'Fashion Fiest',
                'primary' => '#0866FF',
                'hover' => '#0055D4',
                'footer_color' => '#0A2540',
                'canvas' => '#F0F2F5',
                'logo' => null,
                'favicon' => null,
                'logo_height' => 68,
                'logo_show_name' => false,
                'announcement' => '',
                'recent_orders_ticker' => true,
                'welcome_guide' => true,
                'contact_email' => 'sales@fashionfiest.com',
                'contact_phone' => '+1 (800) 555-0199',
                'footer_text' => 'Direct from factory wholesale and retail streetwear, premium heavyweight hoodies, tees, and denim.',
                'socials' => [],
                'app_download_enabled' => true,
                'wholesale_enabled' => true,
                'retail_enabled' => true,
                'app_download_title' => 'Experience On Mobile',
                'app_download_subtitle' => 'Download our mobile apps for faster checkout and exclusive drops.',
                'app_ios_url' => '',
                'app_android_url' => '',
            ],
            array_diff_key($rawConfig, array_flip(['password_login', 'guest_checkout', 'facebook_login', 'facebook_app_id', 'facebook_app_secret', 'facebook_config_id', 'blog_ids', 'faq_ids', 'deployment', 'tracking', 'push']))
        );
        $settings['wholesale_enabled'] = (bool) $settings['wholesale_enabled'];
        $settings['retail_enabled'] = ! $settings['wholesale_enabled'] || (bool) $settings['retail_enabled'];
        $settings['logo'] = $this->mediaUrl($settings['logo']);
        $settings['favicon'] = $this->mediaUrl($settings['favicon']);
        $settings['pwa'] = $this->pwaSettings($settings);
        $seo = array_replace(
            ['title' => '', 'description' => '', 'keywords' => '', 'og_image' => '', 'twitter_handle' => '', 'google_verification' => '', 'bing_verification' => '', 'noindex' => false],
            (array) ($settings['seo'] ?? [])
        );
        if ($seo['og_image'] !== '' && ! str_starts_with($seo['og_image'], 'http')) {
            $clean = preg_replace('#^/?storage/#', '', ltrim($seo['og_image'], '/'));
            $seo['og_image'] = rtrim(config('app.url'), '/').'/storage/'.$clean;
        }
        $seo['noindex'] = (bool) $seo['noindex'];
        $settings['seo'] = $seo;
        if (! empty($settings['app_ios_url']) && ! str_starts_with($settings['app_ios_url'], 'http') && ! str_starts_with($settings['app_ios_url'], '#')) {
            $clean = preg_replace('#^/?storage/#', '', ltrim($settings['app_ios_url'], '/'));
            $settings['app_ios_url'] = rtrim(config('app.url'), '/').'/storage/'.$clean;
        }
        if (! empty($settings['app_android_url']) && ! str_starts_with($settings['app_android_url'], 'http') && ! str_starts_with($settings['app_android_url'], '#')) {
            $clean = preg_replace('#^/?storage/#', '', ltrim($settings['app_android_url'], '/'));
            $settings['app_android_url'] = rtrim(config('app.url'), '/').'/storage/'.$clean;
        }
        $settings['app_download_enabled'] = (bool) ($settings['app_download_enabled'] ?? true);
        $settings['logo_height'] = max(32, min(120, (int) ($settings['logo_height'] ?? 68)));
        $settings['logo_show_name'] = (bool) ($settings['logo_show_name'] ?? false);
        $settings['recent_orders_ticker'] = (bool) ($settings['recent_orders_ticker'] ?? true);
        $settings['welcome_guide'] = (bool) ($settings['welcome_guide'] ?? true);

        $settings['tracking'] = app(TrackingSettingsService::class)->publicFromConfig($rawConfig);
        $settings['chat_channels'] = array_replace_recursive(self::CHAT_CHANNEL_DEFAULTS, $settings['chat_channels'] ?? []);
        $bot = &$settings['chat_channels']['custom_chatbot'];
        if ($bot['enabled'] && $bot['source'] === 'marketing_chatbot') {
            $widget = ChatbotWidget::query()
                ->where('workspace_id', $workspace)->where('public_token', $bot['widget_token'])->where('is_active', true)->first();
            $bot['enabled'] = $widget !== null;
            $bot['script_url'] = $widget ? route('widgets.chatbot.loader', $widget->public_token) : '';
        }

        // Only the switch: the store's sizing rules are its own business.
        $settings['smart_fit'] = ['enabled' => (bool) data_get($rawConfig, 'smart_fit.enabled', true)];

        $liveRaw = (array) ($rawConfig['live'] ?? []);
        unset($settings['live']);
        try {
            $liveEnabled = (bool) ($liveRaw['enabled'] ?? true);
            $showHeaderLiveBadge = (bool) ($liveRaw['show_header_live_badge'] ?? true);
            $activeLive = null;
            if ($liveEnabled) {
                $activeModel = LiveStream::query()
                    ->where('workspace_id', $workspace)
                    ->where('status', 'live')
                    ->latest('started_at')
                    ->get()
                    ->first(fn (LiveStream $s): bool => $s->hasPlatform('storefront'));

                if ($activeModel) {
                    $activeLive = [
                        'id' => $activeModel->id,
                        'title' => $activeModel->title,
                        'slug' => $activeModel->slug,
                        'viewer_count' => (int) $activeModel->viewer_count + (int) $activeModel->facebook_viewer_count,
                        'thumbnail_url' => $activeModel->thumbnailUrl(),
                    ];
                }
            }
            $settings['live_shopping'] = [
                'enabled' => $liveEnabled,
                'show_header_live_badge' => $showHeaderLiveBadge,
                'is_live_now' => $activeLive !== null,
                'reverb' => app(LiveStreamService::class)->reverbConfig(),
                'active_live' => $activeLive,
            ];
        } catch (\Throwable) {
            $settings['live_shopping'] = [
                'enabled' => true,
                'show_header_live_badge' => true,
                'is_live_now' => false,
                'active_live' => null,
            ];
        }
        try {
            $settings['manufacturing_enabled'] = ManufacturingGuideTool::availableFor($workspace);
        } catch (\Throwable) {
            $settings['manufacturing_enabled'] = false;
        }

        return $settings;
    }

    /**
     * Default navigation menu items per slot when a store has not saved custom items yet.
     *
     * @return array<int, array<string, mixed>>
     */
    public function defaultMenuItems(string $slot): array
    {
        return match ($slot) {
            'header', 'mobile' => [
                ['label' => 'Brand', 'href' => '/products', 'mega' => 'brand', 'badge' => '', 'children' => []],
                ['label' => 'Kids', 'href' => '/category/kids', 'mega' => 'kids', 'badge' => '', 'children' => []],
                ['label' => 'Man', 'href' => '/category/men', 'mega' => 'man', 'badge' => '', 'children' => []],
                ['label' => 'Woman', 'href' => '/category/women', 'mega' => 'woman', 'badge' => '', 'children' => []],
                ['label' => 'Accessories', 'href' => '/category/accessories', 'mega' => 'accessories', 'badge' => '', 'children' => []],
                ['label' => 'New Arrivals', 'href' => '/collections/new-arrivals', 'mega' => 'none', 'badge' => '', 'children' => []],
                ['label' => 'Live & Videos', 'href' => '/live', 'mega' => 'none', 'badge' => 'LIVE', 'children' => []],
                ['label' => 'Order Tracking', 'href' => '/track-order', 'mega' => 'none', 'badge' => '', 'children' => []],
            ],
            'footer' => [
                ['label' => 'All Products', 'href' => '/products', 'mega' => 'none', 'badge' => '', 'children' => []],
                ['label' => 'New Arrivals', 'href' => '/collections/new-arrivals', 'mega' => 'none', 'badge' => '', 'children' => []],
                ['label' => 'Special Deals', 'href' => '/collections/deals', 'mega' => 'none', 'badge' => '', 'children' => []],
                ['label' => 'Open Deals', 'href' => '/open-deals', 'mega' => 'none', 'badge' => null, 'children' => []],
                ['label' => 'Live & Videos', 'href' => '/live', 'mega' => 'none', 'badge' => 'LIVE', 'children' => []],
                ['label' => 'Journal', 'href' => '/blog', 'mega' => 'none', 'badge' => '', 'children' => []],
            ],
            default => [],
        };
    }

    /**
     * Resolve or auto-generate the workspace's Storefront deployment credentials and endpoints.
     *
     * @return array{
     *     marketing_api_url: string,
     *     media_origin: string,
     *     storefront_url: string,
     *     root_domain: string,
     *     dns_target: string,
     *     platform_secret: string,
     *     session_secret: string,
     *     revalidation_secret: string,
     *     preview_secret: string
     * }
     */
    public function credentials(int $workspace, bool $autoGenerate = true): array
    {
        $record = StorefrontSetting::query()->where('workspace_id', $workspace)->first();
        $config = (array) ($record?->config ?? []);
        $deployment = (array) ($config['deployment'] ?? []);
        $dirty = false;

        foreach (self::SECRET_KEYS as $key) {
            $stored = (string) ($deployment[$key] ?? '');
            if (strlen($stored) >= 32) {
                continue;
            }

            $envVal = (string) config("storefront.{$key}", '');
            if (strlen($envVal) >= 32) {
                $deployment[$key] = $envVal;

                continue;
            }

            if ($autoGenerate) {
                $deployment[$key] = bin2hex(random_bytes(32));
                $dirty = true;
            } else {
                $deployment[$key] = '';
            }
        }

        if ($dirty) {
            $config['deployment'] = $deployment;
            StorefrontSetting::query()->updateOrCreate(
                ['workspace_id' => $workspace],
                ['config' => $config]
            );
        }

        $defaultApiUrl = rtrim((string) config('app.url', 'http://127.0.0.1:8000'), '/');

        return [
            'marketing_api_url' => rtrim((string) ($deployment['marketing_api_url'] ?? $defaultApiUrl), '/') ?: $defaultApiUrl,
            'media_origin' => rtrim((string) ($deployment['media_origin'] ?? ($deployment['marketing_api_url'] ?? $defaultApiUrl)), '/') ?: $defaultApiUrl,
            'storefront_url' => rtrim((string) (($deployment['storefront_url'] ?? '') ?: config('storefront.url', 'http://localhost:3000')), '/'),
            'root_domain' => (string) (($deployment['root_domain'] ?? '') ?: config('storefront.root_domain', 'localhost')),
            'dns_target' => (string) (($deployment['dns_target'] ?? '') ?: config('storefront.dns_target', '')),
            'platform_secret' => (string) ($deployment['platform_secret'] ?? ''),
            'session_secret' => (string) ($deployment['session_secret'] ?? ''),
            'revalidation_secret' => (string) ($deployment['revalidation_secret'] ?? ''),
            'preview_secret' => (string) ($deployment['preview_secret'] ?? ''),
        ];
    }

    /**
     * Generate or rotate one or all cryptographic secrets for the storefront.
     */
    public function rotateCredentials(int $workspace, string $target = 'all'): array
    {
        $record = StorefrontSetting::query()->where('workspace_id', $workspace)->first();
        $config = (array) ($record?->config ?? []);
        $deployment = (array) ($config['deployment'] ?? []);

        $keysToRotate = $target === 'all'
            ? self::SECRET_KEYS
            : array_values(array_intersect(self::SECRET_KEYS, [$target]));

        foreach (self::SECRET_KEYS as $key) {
            if (in_array($key, $keysToRotate, true) || strlen((string) ($deployment[$key] ?? '')) < 32) {
                $deployment[$key] = bin2hex(random_bytes(32));
            }
        }

        $config['deployment'] = $deployment;
        StorefrontSetting::query()->updateOrCreate(
            ['workspace_id' => $workspace],
            ['config' => $config]
        );

        return $this->credentials($workspace, false);
    }

    /**
     * Save storefront deployment URLs and domain target settings.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveDeploymentEndpoints(int $workspace, array $data): array
    {
        $record = StorefrontSetting::query()->where('workspace_id', $workspace)->first();
        $config = (array) ($record?->config ?? []);
        $deployment = (array) ($config['deployment'] ?? []);

        foreach (['marketing_api_url', 'media_origin', 'storefront_url', 'root_domain', 'dns_target'] as $field) {
            if (array_key_exists($field, $data)) {
                $deployment[$field] = is_string($data[$field]) ? trim($data[$field]) : '';
            }
        }

        $config['deployment'] = $deployment;
        StorefrontSetting::query()->updateOrCreate(
            ['workspace_id' => $workspace],
            ['config' => $config]
        );

        // 1. Sync system domain host with root_domain if provided
        if (! empty($deployment['root_domain'])) {
            $sysDomain = StoreDomain::query()->where('workspace_id', $workspace)->where('type', 'system')->first();
            if ($sysDomain) {
                try {
                    $newHost = DomainResolver::normalize($sysDomain->handle.'.'.$deployment['root_domain']);
                    if ($newHost !== $sysDomain->host && ! StoreDomain::query()->where('host', $newHost)->whereKeyNot($sysDomain->id)->exists()) {
                        $sysDomain->update(['host' => $newHost]);
                    }
                } catch (\Throwable) {
                }
            }
        }

        // 2. Automatically register storefront_url host as an active domain for this store
        if (! empty($deployment['storefront_url'])) {
            $parsedHost = parse_url($deployment['storefront_url'], PHP_URL_HOST);
            if ($parsedHost && ! in_array(strtolower($parsedHost), ['localhost', '127.0.0.1'], true)) {
                try {
                    $sfHost = DomainResolver::normalize($parsedHost);
                    $existing = StoreDomain::query()->where('host', $sfHost)->first();
                    if ($existing && $existing->workspace_id === $workspace) {
                        StoreDomain::query()->where('workspace_id', $workspace)->update(['is_primary' => false]);
                        $existing->update([
                            'status' => 'active',
                            'is_primary' => true,
                            'verified_at' => $existing->verified_at ?? now(),
                        ]);
                    } elseif (! $existing) {
                        StoreDomain::query()->where('workspace_id', $workspace)->update(['is_primary' => false]);
                        StoreDomain::query()->create([
                            'workspace_id' => $workspace,
                            'host' => $sfHost,
                            'handle' => $sfHost,
                            'type' => 'custom',
                            'is_primary' => true,
                            'status' => 'active',
                            'verification_token' => Str::random(48),
                            'verified_at' => now(),
                        ]);
                    }
                } catch (\Throwable) {
                }
            }
        }

        return $this->credentials($workspace, true);
    }

    public function page(int $workspace, string $slug, bool $preview = false): array
    {
        $p = StorefrontPage::query()->where('workspace_id', $workspace)->where('slug', $slug)->firstOrFail();
        abort_unless($preview || ($p->status === 'published' && $p->published_at?->isPast()), 404);
        $sections = $preview ? StorefrontSection::query()->where('workspace_id', $workspace)->where('page_id', $p->id)->orderBy('position')->get()->toArray() : ($p->published_content['sections'] ?? []);
        $sections = array_values(array_filter($sections, fn ($s) => ($s['active'] ?? true) && (empty($s['starts_at']) || now()->gte($s['starts_at'])) && (empty($s['ends_at']) || now()->lt($s['ends_at']))));
        if ($slug === 'home') {
            $sections = $this->orderHomeSections($sections);
        }
        foreach ($sections as &$s) {
            $config = $s['config'];
            $s['data'] = match ($s['type']) {
                'hero_slider' => $this->normalizeSlides(StorefrontSlider::query()->where('workspace_id', $workspace)->find($config['slider_id'] ?? 0)?->slides ?? []),
                'product_carousel' => $this->products($workspace, $config),
                'category_grid' => Category::query()->where('workspace_id', $workspace)->where('is_active', true)->whereNull('parent_id')->get()->toArray(),
                'brand_strip' => Brand::query()->where('workspace_id', $workspace)->where('is_active', true)->get()->toArray(),
                'live_videos' => $this->liveVideos($workspace, $config),
                default => [],
            };
        }

        unset($s);
        $sections = array_values(array_filter($sections, fn (array $s): bool => ! ($s['auto'] ?? false) || $s['data'] !== []));

        return ['slug' => $p->slug, 'title' => $preview ? $p->title : ($p->published_content['title'] ?? $p->title), 'seo' => $preview ? $p->seo : ($p->published_content['seo'] ?? []), 'sections' => $sections];
    }

    public function normalizeSlides(array $slides): array
    {
        $appUrl = rtrim(config('app.url'), '/');
        foreach ($slides as &$slide) {
            foreach (['image', 'mobile_image', 'video'] as $key) {
                if (! empty($slide[$key]) && ! str_starts_with($slide[$key], 'http://') && ! str_starts_with($slide[$key], 'https://')) {
                    $slide[$key] = $appUrl.'/storage/'.ltrim($slide[$key], '/');
                }
            }
        }

        return $slides;
    }

    /**
     * Turns a stored media path into an absolute URL served from the public disk.
     */
    private function mediaUrl(?string $path): ?string
    {
        if ($path === null || $path === '' || str_starts_with($path, 'http')) {
            return $path;
        }

        return rtrim(config('app.url'), '/').'/storage/'.preg_replace('#^/?storage/#', '', ltrim($path, '/'));
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{enabled: bool, name: string, short_name: string, icon: ?string, theme_color: string, background_color: string, offline_title: string, offline_message: string, offline_images: list<string>}
     */
    private function pwaSettings(array $settings): array
    {
        $stored = (array) ($settings['pwa'] ?? []);
        $name = (string) $settings['name'];
        $text = fn (string $key, string $default): string => trim((string) ($stored[$key] ?? '')) !== '' ? trim((string) $stored[$key]) : $default;
        $hex = fn (string $key, string $default): string => preg_match('/^#[0-9a-fA-F]{6}$/D', (string) ($stored[$key] ?? '')) ? strtoupper($stored[$key]) : strtoupper($default);

        return [
            'enabled' => (bool) ($stored['enabled'] ?? true),
            'name' => $text('name', $name),
            'short_name' => $text('short_name', mb_substr($name, 0, 12)),
            'icon' => $this->mediaUrl($stored['icon'] ?? null) ?: null,
            'theme_color' => $hex('theme_color', (string) $settings['primary']),
            'background_color' => $hex('background_color', (string) ($settings['canvas'] ?? '#F0F2F5')),
            'offline_title' => $text('offline_title', "You're offline"),
            'offline_message' => $text('offline_message', 'Check your connection. Your cart is safe, and we will pick up right where you left off.'),
            'offline_images' => array_values(array_map(fn (string $p): string => (string) $this->mediaUrl($p), array_slice(array_filter((array) ($stored['offline_images'] ?? []), fn (mixed $p): bool => is_string($p) && $p !== ''), 0, 3))),
        ];
    }

    /**
     * Home order: slider, new arrivals, top sellers, categories, then the rest.
     * Missing new-arrivals / best-sellers carousels are added automatically.
     *
     * @param  array<int, array<string, mixed>>  $sections
     * @return array<int, array<string, mixed>>
     */
    private function orderHomeSections(array $sections): array
    {
        // A carousel fills the new-arrivals / best-sellers slot by source, or by its title
        // (e.g. a "TOP SELLERS" featured carousel), so no duplicate is auto-added.
        $source = function (array $s): ?string {
            if (($s['type'] ?? null) !== 'product_carousel') {
                return null;
            }
            $src = $s['config']['source'] ?? null;
            if (in_array($src, ['new-arrivals', 'best-sellers'], true)) {
                return $src;
            }
            $title = preg_replace('/[^a-z]+/', ' ', strtolower((string) ($s['config']['title'] ?? '')));
            $title = trim((string) $title);

            return match (true) {
                (bool) preg_match('/^(top|best) ?sellers?$/', $title) => 'best-sellers',
                (bool) preg_match('/^new arrivals?$/', $title) => 'new-arrivals',
                default => $src,
            };
        };
        $rank = fn (array $s): int => match (true) {
            $s['type'] === 'hero_slider' => 0,
            $source($s) === 'new-arrivals' => 1,
            $source($s) === 'best-sellers' => 2,
            in_array($s['type'], ['category_grid', 'category_carousel'], true) => 3,
            default => 4,
        };
        foreach (['new-arrivals' => 'New Arrivals', 'best-sellers' => 'Top Sellers'] as $key => $title) {
            if (! array_filter($sections, fn (array $s): bool => $source($s) === $key)) {
                $sections[] = ['id' => 'auto-'.$key, 'type' => 'product_carousel', 'auto' => true, 'visibility' => 'all', 'active' => true, 'config' => ['source' => $key, 'title' => $title, 'limit' => 8] + ($key === 'new-arrivals' ? ['button_text' => 'View all', 'button_link' => '/collections/new-arrivals'] : [])];
            }
        }
        $indexed = array_map(null, array_keys($sections), $sections);
        usort($indexed, fn (array $a, array $b): int => [$rank($a[1]), $a[0]] <=> [$rank($b[1]), $b[0]]);

        return array_column($indexed, 1);
    }

    private function products(int $workspace, array $config): array
    {
        $q = app(CatalogService::class)->query($workspace, array_intersect_key($config, array_flip(['category', 'brand'])));
        if (($config['source'] ?? '') === 'manual') {
            $q->whereIn('id', $config['product_ids'] ?? []);
        } elseif (($config['source'] ?? '') === 'featured') {
            $ids = StorefrontContent::query()->where('workspace_id', $workspace)->where('type', 'collection')->where('slug', 'featured')->where('published_at', '<=', now())->first()?->data['product_ids'] ?? [];
            $q->whereIn('id', $ids);
        } elseif (($config['source'] ?? '') === 'best-sellers') {
            // Rank by recent sales, then all-time sales, then newest, so new or quiet stores still fill the carousel.
            $catalog = app(CatalogService::class);
            $q->leftJoinSub($catalog->soldQuantities($workspace, now()->subDays(CatalogService::BEST_SELLER_WINDOW_DAYS)), 'sold_recent', 'sold_recent.product_id', '=', 'commerce_products.id')
                ->leftJoinSub($catalog->soldQuantities($workspace), 'sold_all', 'sold_all.product_id', '=', 'commerce_products.id')
                ->orderByRaw('COALESCE(sold_recent.sold_qty, 0) DESC')
                ->orderByRaw('COALESCE(sold_all.sold_qty, 0) DESC');
        } elseif (($config['source'] ?? '') === 'deals') {
            $q->whereHas('variants', fn ($variants) => $variants->where('status', 'active')->whereColumn('compare_at_price', '>', 'price'));
        }

        return ProductResource::collection($q->latest('id')->limit($config['limit'] ?? 8)->get())->resolve();
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<int, array<string, mixed>>
     */
    private function liveVideos(int $workspace, array $config): array
    {
        try {
            $limit = max(1, min(24, (int) ($config['limit'] ?? 6)));
            $liveService = app(LiveStreamService::class);

            return LiveStream::query()
                ->where('workspace_id', $workspace)
                ->whereIn('status', ['live', 'ended'])
                ->orderByRaw("CASE WHEN status = 'live' THEN 0 ELSE 1 END")
                ->latest('id')
                ->limit($limit)
                ->get()
                ->filter(fn (LiveStream $s): bool => $s->status === 'live' ? $s->hasPlatform('storefront') : filled($s->video_path))
                ->values()
                ->map(fn (LiveStream $s): array => $liveService->formatStream($s, false, false))
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    public function previewToken(int $workspace, string $slug): string
    {
        $secret = (string) config('storefront.preview_secret');
        if (strlen($secret) < 32) {
            $secret = $this->credentials($workspace, false)['preview_secret'];
        }
        abort_unless(strlen($secret) >= 32, 503, 'Configure the storefront preview secret.');
        $data = rtrim(strtr(base64_encode(json_encode(['workspace' => $workspace, 'slug' => $slug, 'expires' => now()->addMinutes(10)->timestamp], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        return $data.'.'.hash_hmac('sha256', $data, $secret);
    }

    public function verifyPreview(int $workspace, string $slug, string $token): bool
    {
        [$data, $sig] = array_pad(explode('.', $token, 2), 2, '');
        $candidates = array_filter([
            (string) config('storefront.preview_secret'),
            $this->credentials($workspace, false)['preview_secret'],
        ], fn (string $s): bool => strlen($s) >= 32);

        $matched = false;
        foreach ($candidates as $secret) {
            if (hash_equals(hash_hmac('sha256', $data, $secret), $sig)) {
                $matched = true;
                break;
            }
        }

        if (! $matched) {
            return false;
        }

        $payload = json_decode(base64_decode(strtr($data, '-_', '+/')), true);

        return is_array($payload) && ($payload['workspace'] ?? null) === $workspace && ($payload['slug'] ?? null) === $slug && ($payload['expires'] ?? 0) > time();
    }
}
