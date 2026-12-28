<?php

use App\Modules\Commerce\Jobs\NotifyOrderEvent;
use App\Modules\Commerce\Jobs\SendCustomerWhatsAppWelcome;
use App\Modules\Commerce\Jobs\SendOrderReviewRequest;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderEvent;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Models\WhatsAppCustomerRegistration;
use App\Modules\Commerce\Services\FollowUpService;
use App\Modules\Commerce\Services\OrderInventoryService;
use App\Modules\Commerce\Services\OrderWhatsAppTemplateFallbackService;
use App\Modules\Commerce\Storefront\Services\LiveSalesAlertService;
use App\Modules\Commerce\Storefront\Services\ReferralService;
use App\Modules\Commerce\Storefront\Services\VisitorTrackingService;
use App\Modules\Currencies\Services\CurrenciesService;
use App\Modules\MarketingChannels\Services\ChannelReadiness\ChannelReadinessService;
use App\Modules\MetaSocial\Services\MetaPagePostService;
use App\Modules\SchedulerQueue\Jobs\RunManagedSchedulerJob;
use App\Modules\Shipping\Jobs\SyncShipmentTracking;
use App\Modules\Shipping\Services\TrackingService;
use App\Modules\TikTok\Services\TikTokPostService;
use App\Modules\TikTok\Services\TikTokTokenService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

if (config('services.order_scheduler_scope') !== 'commerce') {
    Schedule::job(new RunManagedSchedulerJob)->everyMinute();
}

Schedule::call(fn () => app(OrderInventoryService::class)->expire())->name('commerce-expire-reservations')->everyMinute()->withoutOverlapping();

Schedule::call(function (): void {
    OrderEvent::query()->where('notification_attempts', '<', 10)->where(function ($query): void {
        $query->whereNull('staff_notified_at')->orWhereNull('customer_notified_at')->orWhereNull('whatsapp_notified_at')
            ->orWhere(fn ($owner) => $owner->whereNull('owner_whatsapp_notified_at')->where('key', 'placed')->where('created_at', '>', now()->subDay()));
    })->eachById(fn ($event) => NotifyOrderEvent::dispatch($event->id));
})->name('commerce-recover-event-notifications')->everyFiveMinutes()->withoutOverlapping();

Schedule::call(function (): void {
    Order::query()->where('status', 'completed')->whereNull('review_request_sent_at')
        ->whereBetween('delivered_at', [now()->subDays(7), now()->subHours(1)])
        ->eachById(function (Order $order): void {
            $settings = StoreOrderSetting::forWorkspace($order->workspace_id);
            if ($settings->review_request_enabled && $order->delivered_at->lte(now()->subHours((int) $settings->review_request_delay_hours)) && $order->deliveryConfirmed()) {
                SendOrderReviewRequest::dispatch($order->id);
            }
        });
})->name('commerce-recover-review-requests')->hourly()->withoutOverlapping();

Schedule::call(fn () => app(FollowUpService::class)->queueDue())->name('commerce-follow-ups')->hourlyAt(20)->withoutOverlapping();

Schedule::call(function (): void {
    WhatsAppCustomerRegistration::query()->where('welcome_status', 'processing')->where('updated_at', '<', now()->subMinutes(10))->update(['welcome_status' => 'uncertain']);
    WhatsAppCustomerRegistration::query()->whereIn('welcome_status', ['pending', 'failed'])->where('welcome_attempts', '<', 3)->each(fn ($registration) => SendCustomerWhatsAppWelcome::dispatch($registration->id));
})->name('commerce-recover-customer-welcome')->everyFiveMinutes()->withoutOverlapping();

Schedule::call(fn () => app(LiveSalesAlertService::class)->stuckCheckouts())->name('commerce-stuck-checkouts')->everyMinute()->withoutOverlapping();

Schedule::call(fn () => app(LiveSalesAlertService::class)->sweep())->name('commerce-live-sales-alerts')->everyFiveMinutes()->withoutOverlapping();

Schedule::call(fn () => app(ReferralService::class)->awardTargetSlabs())->name('commerce-referral-target-bonuses')->dailyAt('00:30')->withoutOverlapping();

Schedule::call(fn () => app(TikTokTokenService::class)->refreshDue())->name('tiktok-refresh-tokens')->hourly()->withoutOverlapping();

// Re-check what each connected Meta channel still needs (display name review, payment, permissions, token expiry).
Schedule::call(fn () => app(ChannelReadinessService::class)->checkConnected())->name('channel-readiness-recheck')->dailyAt('03:15')->withoutOverlapping();

Schedule::call(function (): void {
    $cutoff = now()->subDays(config('commerce.visit_retention_days'));
    app(VisitorTrackingService::class)->prune($cutoff);
})->name('commerce-prune-storefront-visits')->dailyAt('02:45')->withoutOverlapping();

// Courier tracking for booked shipments; only reads tracking, never books or pays.
Schedule::call(fn () => app(TrackingService::class)->due()->each(fn ($shipment) => SyncShipmentTracking::dispatch($shipment->id)))->name('shipping-sync-tracking')->everyThirtyMinutes()->withoutOverlapping();

// Storefront prices are shown in the visitor's currency, so exchange rates must stay fresh.
Schedule::call(fn () => app(CurrenciesService::class)->syncExchangeRates())->name('currencies-sync-exchange-rates')->dailyAt('01:15')->withoutOverlapping();

Schedule::command('shipping:sync-live-rates')->name('shipping-sync-live-rates')->dailyAt('03:00')->withoutOverlapping()->runInBackground();

Schedule::call(fn () => app(MetaPagePostService::class)->publishDue())->name('meta-page-posts')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => app(TikTokPostService::class)->refreshPending())->name('tiktok-post-status')->everyMinute()->withoutOverlapping();
Schedule::command('horizon:snapshot')->everyFiveMinutes();

Artisan::command('commerce:order-template-drafts', function (): void {
    $count = 0;
    Workspace::query()->eachById(function (Workspace $workspace) use (&$count): void {
        app(OrderWhatsAppTemplateFallbackService::class)->ensureDraftTemplate($workspace->id);
        $count++;
    });
    $this->info("Order update template draft ready in {$count} stores.");
})->purpose('Add the ready-made WhatsApp order update template as a draft for every store');
