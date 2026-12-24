<?php

namespace App\Modules\Commerce\Providers;

use App\Modules\Chatbots\Models\ChatbotWidget;
use App\Modules\Commerce\AiTools\ProductShowcaseCollector;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductColor;
use App\Modules\Commerce\Models\ProductMedia;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Commerce\Storefront\Console\ImportLegacy;
use App\Modules\Commerce\Storefront\Console\ProvisionStore;
use App\Modules\Commerce\Storefront\Console\RecalculateCustomerBadges;
use App\Modules\Commerce\Storefront\Console\RefreshProductRatings;
use App\Modules\Commerce\Storefront\Console\SeasonalCategories;
use App\Modules\Commerce\Storefront\Jobs\RefreshCustomerBadges;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\LiveStream;
use App\Modules\Commerce\Storefront\Models\ReferralSetting;
use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Modules\Commerce\Storefront\Services\CmsService;
use App\Modules\Commerce\Storefront\Services\CustomerService;
use App\Modules\Commerce\Storefront\Services\ProvisionStoreService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Media\Events\ImageVariantsGenerated;
use App\Modules\Shared\Support\BasePanelModuleProvider;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CommerceServiceProvider extends BasePanelModuleProvider
{
    protected function bootModule(array $module): void
    {
        Route::middleware('api')->group(__DIR__.'/../Routes/storefront.php');
        RateLimiter::for('storefront', fn ($r) => self::storefrontLimit($r, 240));
        RateLimiter::for('storefront-auth', fn ($r) => Limit::perMinute(20)->by(self::storefrontClientKey($r)));
        RateLimiter::for('storefront-tools', fn ($r) => Limit::perMinute(120)->by(self::storefrontClientKey($r)));
        RateLimiter::for('storefront-live', fn ($r) => Limit::perMinute(120)->by(self::storefrontVisitorKey($r)));
        RateLimiter::for('storefront-calls', fn ($r) => Limit::perMinute(240)->by(self::storefrontVisitorKey($r)));
        RateLimiter::for('storefront-proposals', fn ($r) => Limit::perMinute(60)->by(self::storefrontClientKey($r)));
        RateLimiter::for('storefront-trend-lab', fn ($r) => Limit::perMinute(60)->by(self::storefrontClientKey($r)));
        Workspace::created(function ($workspace): void {
            if (Schema::hasTable('commerce_store_domains')) {
                app(ProvisionStoreService::class)->provision($workspace);
            }
        });
        Order::created(function ($order): void {
            if ($order->contact_id && Schema::hasTable('commerce_customers')) {
                $contact = Contact::query()->where('workspace_id', $order->workspace_id)->find($order->contact_id);
                if ($contact) {
                    app(CustomerService::class)->enroll($contact);
                }
            }
        });
        Customer::created(fn (Customer $customer) => RefreshCustomerBadges::forCustomer($customer, 'starting'));
        Product::saved(fn ($product) => RevalidateStorefront::dispatch($product->workspace_id, ['all'])->afterCommit());
        ProductVariant::saved(fn ($variant) => RevalidateStorefront::dispatch($variant->workspace_id, ['all'])->afterCommit());
        ProductMedia::saved(fn ($media) => RevalidateStorefront::dispatch($media->workspace_id, ['all'])->afterCommit());
        ProductMedia::deleted(fn ($media) => RevalidateStorefront::dispatch($media->workspace_id, ['all'])->afterCommit());
        Category::saved(fn ($category) => RevalidateStorefront::dispatch($category->workspace_id, ['all'])->afterCommit());
        Category::deleted(fn ($category) => RevalidateStorefront::dispatch($category->workspace_id, ['all'])->afterCommit());
        ReferralSetting::saved(fn (ReferralSetting $settings) => RevalidateStorefront::dispatch((int) $settings->workspace_id, ['referral/program'])->afterCommit());
        StorefrontSetting::saved(function (StorefrontSetting $setting): void {
            CmsService::forgetSettingsCache((int) $setting->workspace_id);
            StoreFeatures::flush();
        });
        StorefrontSetting::deleted(function (StorefrontSetting $setting): void {
            CmsService::forgetSettingsCache((int) $setting->workspace_id);
            StoreFeatures::flush();
        });
        LiveStream::saved(fn (LiveStream $stream) => CmsService::forgetSettingsCache((int) $stream->workspace_id));
        LiveStream::deleted(fn (LiveStream $stream) => CmsService::forgetSettingsCache((int) $stream->workspace_id));
        if (class_exists(ChatbotWidget::class)) {
            ChatbotWidget::saved(fn (ChatbotWidget $widget) => CmsService::forgetSettingsCache((int) $widget->workspace_id));
            ChatbotWidget::deleted(fn (ChatbotWidget $widget) => CmsService::forgetSettingsCache((int) $widget->workspace_id));
        }
        Event::listen(ImageVariantsGenerated::class, function (ImageVariantsGenerated $event): void {
            Product::query()->where('primary_media_id', $event->mediaId)->pluck('workspace_id')
                ->merge(ProductMedia::query()->where('media_id', $event->mediaId)->pluck('workspace_id'))
                ->merge(ProductColor::query()->where('swatch_media_id', $event->mediaId)->join('commerce_products', 'commerce_products.id', '=', 'commerce_product_colors.product_id')->pluck('commerce_products.workspace_id'))
                ->unique()
                ->each(fn (int $workspaceId) => RevalidateStorefront::dispatch($workspaceId, ['all']));
        });
        $this->commands([ProvisionStore::class, ImportLegacy::class, RefreshProductRatings::class, SeasonalCategories::class, RecalculateCustomerBadges::class]);
    }

    public function register(): void
    {
        $this->app->scoped(CountryPricingService::class);
        $this->app->scoped(ProductShowcaseCollector::class);
        $this->app->scoped(StorefrontUrl::class);
    }

    /**
     * The Next.js storefront renders pages server-side, so many API calls share its IP.
     * Platform-authenticated calls are limited per forwarded visitor IP (600/min), and
     * server-only calls without one get a larger per-store budget. Mobile and other
     * callers keep the plain per-IP limit and cannot pick a bucket via the header.
     */
    public static function storefrontLimit(Request $r, int $default): Limit
    {
        $host = (string) $r->header('X-Store-Host', '');
        if ($r->attributes->get('storefront_platform') === true) {
            $client = trim((string) $r->header('X-Storefront-Client-IP', ''));

            return $client !== ''
                ? Limit::perMinute(600)->by(hash('sha256', 'visitor:'.$host.':'.$client))
                : Limit::perMinute(3000)->by(hash('sha256', 'server:'.$host));
        }

        return Limit::perMinute($default)->by(hash('sha256', $host.':'.$r->ip()));
    }

    /** Shoppers behind one mobile network share an IP, so live chat counts each browser. The `storefront` limit still covers the IP. */
    public static function storefrontVisitorKey(Request $r): string
    {
        $visitor = $r->input('visitor_key');

        return is_string($visitor) && Str::isUuid($visitor)
            ? hash('sha256', $r->header('X-Store-Host', '').':visitor:'.strtolower($visitor))
            : self::storefrontClientKey($r);
    }

    public static function storefrontClientKey(Request $r): string
    {
        $client = $r->attributes->get('storefront_platform') === true ? trim((string) $r->header('X-Storefront-Client-IP', '')) : '';

        return hash('sha256', $r->header('X-Store-Host', '').':'.($client !== '' ? $client : $r->ip()));
    }
}
