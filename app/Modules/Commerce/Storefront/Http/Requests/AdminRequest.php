<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Modules\Commerce\Storefront\Services\FeatureIconCatalog;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canAny(['commerce.storefront.settings', 'commerce.storefront.pages', 'commerce.storefront.marketing', 'commerce.storefront.domains', 'commerce.storefront.reviews', 'commerce.storefront.credentials']) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['config', 'sections', 'items', 'slides', 'data'] as $key) {
            if (is_string($this->input($key))) {
                $this->merge([$key => json_decode($this->input($key), true)]);
            }
        }

        if (! $this->has('data') && $this->filled('type')) {
            $data = match ($this->input('type')) {
                'blog' => [
                    'title' => (string) $this->input('title'),
                    'excerpt' => (string) $this->input('excerpt'),
                    'content' => (string) $this->input('content'),
                    'category' => (string) $this->input('category', 'Journal'),
                    'cover_image' => (string) $this->input('cover_image', ''),
                ],
                'faq' => [
                    'question' => (string) $this->input('question'),
                    'answer' => (string) $this->input('answer'),
                    'category' => (string) $this->input('category', 'General'),
                ],
                'collection' => [
                    'title' => (string) $this->input('title'),
                    'product_ids' => array_filter(array_map('intval', (array) $this->input('product_ids', []))),
                ],
                default => [],
            };
            $this->merge(['data' => $data]);
        }
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'settings' => [
                'config' => 'required|array',
                'config.name' => 'required|string|max:150',
                'config.feature_icons' => 'nullable|array|max:30',
                'config.feature_icons.*.icon' => ['required', 'string', 'max:80', FeatureIconCatalog::ICON_RULE],
                'config.feature_icons.*.label' => 'required|string|max:40',
                'config.primary' => 'required|regex:/^#[0-9a-fA-F]{6}$/D',
                'config.hover' => 'required|regex:/^#[0-9a-fA-F]{6}$/D',
                'config.footer_color' => 'required|regex:/^#[0-9a-fA-F]{6}$/D',
                'config.password_login' => 'boolean',
                'config.guest_checkout' => 'boolean',
                'config.facebook_login' => 'boolean',
                'config.facebook_app_id' => 'nullable|required_if:config.facebook_login,1|regex:/^\d{5,30}$/D',
                'config.facebook_app_secret' => 'nullable|string|max:255',
                'config.facebook_config_id' => 'nullable|regex:/^\d{5,30}$/D',
                'config.logo' => 'nullable|string|max:2048',
                'config.favicon' => 'nullable|string|max:2048',
                'config.logo_height' => 'nullable|integer|min:32|max:120',
                'config.logo_show_name' => 'boolean',
                'config.announcement' => 'nullable|string|max:250',
                'config.contact_email' => 'nullable|email',
                'config.contact_phone' => 'nullable|string|max:30',
                'config.address' => 'nullable|string|max:300',
                'config.tax_id' => 'nullable|string|max:60',
                'config.invoice_footer' => 'nullable|string|max:500',
                'config.footer_text' => 'nullable|string|max:500',
                'config.app_download_enabled' => 'nullable|boolean',
                'config.recent_orders_ticker' => 'nullable|boolean',
                'config.welcome_guide' => 'nullable|boolean',
                'config.wholesale_enabled' => 'nullable|boolean',
                'business_type' => ['nullable', 'string', Rule::in(array_keys((array) config('business_types.types')))],
                'config.retail_enabled' => 'nullable|boolean',
                'config.app_download_title' => 'nullable|string|max:120',
                'config.app_download_subtitle' => 'nullable|string|max:200',
                'config.seo' => 'nullable|array',
                'config.seo.title' => 'nullable|string|max:70',
                'config.seo.description' => 'nullable|string|max:320',
                'config.seo.keywords' => 'nullable|string|max:300',
                'config.seo.og_image' => 'nullable|string|max:2048',
                'config.seo.twitter_handle' => ['nullable', 'regex:/^@?[A-Za-z0-9_]{1,15}$/D'],
                'config.seo.google_verification' => ['nullable', 'regex:/^[A-Za-z0-9_\-]{1,120}$/D'],
                'config.seo.bing_verification' => ['nullable', 'regex:/^[A-Za-z0-9_\-]{1,120}$/D'],
                'config.seo.noindex' => 'nullable|boolean',
                'config.app_ios_url' => 'nullable|string|max:2048',
                'config.app_android_url' => 'nullable|string|max:2048',
                'config.pwa' => 'nullable|array',
                'config.pwa.enabled' => 'nullable|boolean',
                'config.pwa.name' => 'nullable|string|max:60',
                'config.pwa.short_name' => 'nullable|string|max:12',
                'config.pwa.icon' => 'nullable|string|max:2048',
                'config.pwa.theme_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/D'],
                'config.pwa.background_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/D'],
                'config.pwa.offline_title' => 'nullable|string|max:80',
                'config.pwa.offline_message' => 'nullable|string|max:250',
                'config.pwa.offline_images' => 'nullable|array|max:3',
                'config.pwa.offline_images.*' => 'nullable|string|max:2048',
                'android_app_file' => 'nullable|file|max:153600',
                'ios_app_file' => 'nullable|file|max:153600',
            ],
            'uploadApp' => [
                'file' => 'required|file|max:153600',
                'platform' => 'nullable|in:android,ios',
            ],
            'savePage' => ['slug' => 'required|regex:/^[a-z0-9][a-z0-9-]*$/D|max:120', 'title' => 'required|string|max:200', 'sections' => 'present|array|max:50', 'sections.*' => 'array', 'seo' => 'nullable|array', 'seo.title' => 'nullable|string|max:200', 'seo.description' => 'nullable|string|max:300'],
            'slider' => ['name' => 'required|string|max:150', 'slides' => 'present|array|max:20', 'slides.*.title' => 'required|string|max:200', 'slides.*.subtitle' => 'nullable|string|max:1000', 'slides.*.image' => 'required|string|max:2048', 'slides.*.mobile_image' => 'nullable|string|max:2048', 'slides.*.video' => 'nullable|string|max:2048', 'slides.*.button_text' => 'nullable|string|max:80', 'slides.*.button_link' => ['nullable', 'string', 'regex:#^(?:/(?!/)|https://)#'], 'slides.*.active' => 'boolean', 'slides.*.starts_at' => 'nullable|date', 'slides.*.ends_at' => 'nullable|date'],
            'menu' => [
                'slot' => 'required|in:header,footer,mobile',
                'items' => 'present|array|max:50',
                'items.*.label' => 'required|string|max:100',
                'items.*.href' => ['required', 'string', 'regex:#^(?:/(?!/)|https://)#'],
                'items.*.mega' => 'nullable|string|in:auto,none,brand,kids,man,woman,accessories,custom,category',
                'items.*.badge' => 'nullable|string|max:30',
                'items.*.children' => 'nullable|array|max:30',
                'items.*.children.*.label' => 'required|string|max:100',
                'items.*.children.*.href' => ['required', 'string', 'regex:#^(?:/(?!/)|https://)#'],
            ],
            'addDomain' => ['host' => 'required|string|max:253'],
            'coupon' => ['code' => 'required|regex:/^[A-Z0-9_-]+$/D|max:100', 'type' => 'required|in:fixed,percentage', 'value' => ['required', 'numeric', 'min:0', $this->input('type') === 'percentage' ? 'max:100' : 'max:100000000'], 'min_order' => 'nullable|numeric|min:0', 'max_discount' => 'nullable|numeric|min:0', 'usage_limit' => 'nullable|integer|min:1', 'per_customer_limit' => 'nullable|integer|min:1', 'starts_at' => 'nullable|date', 'expires_at' => 'nullable|date|after:starts_at', 'active' => 'boolean', 'product_ids' => 'nullable|array', 'product_ids.*' => 'integer', 'category_ids' => 'nullable|array', 'category_ids.*' => 'integer'],
            'toggleCoupon' => ['active' => 'nullable|boolean'],
            'deleteCoupon' => [],
            'content' => ['type' => 'required|in:blog,faq,collection', 'slug' => 'required|regex:/^[a-z0-9][a-z0-9-]*$/D|max:120', 'data' => 'required|array', 'data.title' => 'nullable|string|max:200', 'data.excerpt' => 'nullable|string|max:1000', 'data.content' => 'nullable|string|max:100000', 'data.category' => 'nullable|string|max:100', 'data.cover_image' => 'nullable|string|max:2048', 'data.question' => 'nullable|string|max:300', 'data.answer' => 'nullable|string|max:30000', 'data.product_ids' => 'nullable|array|max:100', 'data.product_ids.*' => 'integer', 'published' => 'boolean'],
            'renameDomain' => ['handle' => 'required|regex:/^[a-z0-9][a-z0-9-]{2,40}$/D'],
            'review' => ['status' => 'required|in:approved,rejected'],
            'generateCredentials' => ['target' => 'nullable|in:all,platform_secret,session_secret,revalidation_secret,preview_secret'],
            'updateCredentials' => [
                'marketing_api_url' => 'required|url:http,https|max:500',
                'media_origin' => 'required|url:http,https|max:500',
                'storefront_url' => 'required|url:http,https|max:500',
                'root_domain' => 'nullable|string|max:253',
                'dns_target' => 'nullable|string|max:253',
            ],
            default => [],
        };
    }

    /**
     * A store must keep selling something: retail and wholesale cannot both be switched off.
     */
    public function after(): array
    {
        return [function ($validator): void {
            if ($this->route()->getActionMethod() !== 'settings' || $validator->errors()->isNotEmpty()) {
                return;
            }
            $config = (array) $this->input('config', []);
            if (! array_key_exists('retail_enabled', $config) && ! array_key_exists('wholesale_enabled', $config)) {
                return;
            }
            $existing = (array) (StorefrontSetting::query()
                ->where('workspace_id', app(WorkspaceResolver::class)->current($this->user())?->id)
                ->first()?->config ?? []);
            $retail = (bool) ($config['retail_enabled'] ?? $existing['retail_enabled'] ?? true);
            $wholesale = (bool) ($config['wholesale_enabled'] ?? $existing['wholesale_enabled'] ?? true);
            if (! $retail && ! $wholesale) {
                $validator->errors()->add('config.retail_enabled', __('Keep at least one of Retail or Wholesale selling switched on.'));
            }
        }];
    }
}
