<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Chatbots\Models\ChatbotWidget;
use App\Modules\Commerce\Mail\InquiryReplyMail;
use App\Modules\Commerce\Models\Brand;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Models\MobileCustomerDevice;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Commerce\Storefront\Http\Requests\AdminRequest;
use App\Modules\Commerce\Storefront\Http\Requests\ChatChannelsRequest;
use App\Modules\Commerce\Storefront\Http\Requests\LiveAdminRequest;
use App\Modules\Commerce\Storefront\Http\Requests\PushSettingsRequest;
use App\Modules\Commerce\Storefront\Http\Requests\PushTestRequest;
use App\Modules\Commerce\Storefront\Http\Requests\ReplyInquiryRequest;
use App\Modules\Commerce\Storefront\Http\Requests\TrackingSettingsRequest;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Jobs\VerifyStoreDomainJob;
use App\Modules\Commerce\Storefront\Models\Coupon;
use App\Modules\Commerce\Storefront\Models\CouponUsage;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\LiveSalesProposal;
use App\Modules\Commerce\Storefront\Models\LiveStream;
use App\Modules\Commerce\Storefront\Models\ProductReview;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontContent;
use App\Modules\Commerce\Storefront\Models\StorefrontMenu;
use App\Modules\Commerce\Storefront\Models\StorefrontPage;
use App\Modules\Commerce\Storefront\Models\StorefrontSection;
use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Modules\Commerce\Storefront\Models\StorefrontSlider;
use App\Modules\Commerce\Storefront\Services\CmsService;
use App\Modules\Commerce\Storefront\Services\DomainResolver;
use App\Modules\Commerce\Storefront\Services\FacebookLiveService;
use App\Modules\Commerce\Storefront\Services\FeatureIconCatalog;
use App\Modules\Commerce\Storefront\Services\LiveStreamService;
use App\Modules\Commerce\Storefront\Services\StorePushService;
use App\Modules\Commerce\Storefront\Services\TrackingSettingsService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\MetaSocial\Http\Requests\ConnectMetaBusinessRequest;
use App\Modules\MetaSocial\Services\MetaBusinessConnectService;
use App\Modules\NotificationTemplates\Notifications\MobileAlert;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AdminController extends Controller
{
    public function __construct(
        private WorkspaceResolver $workspaces,
        private CmsService $cms,
        private LiveStreamService $lives,
        private FacebookLiveService $facebook,
    ) {}

    private function workspace(Request $r): int
    {
        return $this->workspaces->current($r->user())->id;
    }

    public function index(Request $r): View|RedirectResponse
    {
        if ($r->query('tab') === 'live') {
            return redirect()->route('user.commerce.storefront.live');
        }

        $w = $this->workspace($r);
        $credentials = $this->cms->credentials($w, true);
        $settings = StorefrontSetting::query()->where('workspace_id', $w)->first()?->config ?? $this->cms->settings($w);

        return view('commerce::user.storefront', [
            'settings' => $settings,
            'businessType' => StoreFeatures::type($w),
            'businessTypes' => (array) config('business_types.types'),
            'businessTypeLocked' => filled(data_get(Workspace::query()->whereKey($w)->value('settings'), 'business_type')),
            'featureIcons' => app(FeatureIconCatalog::class)->presets($w),
            'featureIconDefaults' => FeatureIconCatalog::DEFAULTS,
            'tracking' => app(TrackingSettingsService::class)->admin($w),
            'chatWidgets' => ChatbotWidget::query()->where('workspace_id', $w)->where('is_active', true)->orderBy('name')->get(['name', 'public_token']),
            'credentials' => $credentials,
            'push' => app(StorePushService::class)->settings($w),
            'pages' => StorefrontPage::query()->where('workspace_id', $w)->get(),
            'domains' => StoreDomain::query()->where('workspace_id', $w)->get(),
            'sliders' => StorefrontSlider::query()->where('workspace_id', $w)->get(),
            'menus' => StorefrontMenu::query()->where('workspace_id', $w)->get(),
            'defaultMenus' => [
                'header' => $this->cms->defaultMenuItems('header'),
                'footer' => $this->cms->defaultMenuItems('footer'),
                'mobile' => $this->cms->defaultMenuItems('mobile'),
            ],
            'categories' => Category::query()->where('workspace_id', $w)->orderBy('name')->get(),
            'brands' => Brand::query()->where('workspace_id', $w)->orderBy('name')->get(),
            // Coupons behind Live Chat discounts are in the discount log instead.
            'coupons' => Coupon::query()->where('workspace_id', $w)->whereNotIn('id', LiveSalesProposal::query()->where('workspace_id', $w)->whereNotNull('coupon_id')->select('coupon_id'))->get(),
            'reviews' => ProductReview::query()->where('workspace_id', $w)->where('status', 'pending')->get(),
            'contents' => StorefrontContent::query()->where('workspace_id', $w)->latest()->get(),
            'inquiries' => StorefrontContent::query()->where('workspace_id', $w)->where('type', 'contact')->latest()->get(),
            'blogs' => StorefrontContent::query()->where('workspace_id', $w)->where('type', 'blog')->latest()->get(),
            'faqs' => StorefrontContent::query()->where('workspace_id', $w)->where('type', 'faq')->latest()->get(),
            'collections' => StorefrontContent::query()->where('workspace_id', $w)->where('type', 'collection')->latest()->get(),
            'types' => CmsService::TYPES,
        ]);
    }

    public function liveStudio(Request $r): View
    {
        $w = $this->workspace($r);
        $streams = LiveStream::query()
            ->where('workspace_id', $w)
            ->whereIn('status', ['live', 'scheduled'])
            ->with('products')
            ->latest('id')
            ->get();

        return view('commerce::user.live.streams', [
            'liveSettings' => $this->lives->settings($w),
            'streams' => $streams,
            'products' => Product::query()->where('workspace_id', $w)->orderBy('name')->get(['id', 'name', 'slug']),
            'sliders' => StorefrontSlider::query()->where('workspace_id', $w)->get(),
            'storeUrl' => $this->storePublicUrl($r, $w),
            'stats' => [
                'live_now' => $streams->where('status', 'live')->count(),
                'scheduled' => $streams->where('status', 'scheduled')->count(),
                'videos_count' => LiveStream::query()->where('workspace_id', $w)->where('status', 'ended')->count(),
                'total_views' => (int) LiveStream::query()->where('workspace_id', $w)->sum('total_views'),
            ],
        ]);
    }

    public function videos(Request $r): View
    {
        $w = $this->workspace($r);
        $videos = LiveStream::query()
            ->where('workspace_id', $w)
            ->where(function ($q): void {
                $q->where('status', 'ended')
                    ->orWhereNotNull('video_path');
            })
            ->with('products')
            ->latest('id')
            ->get();

        return view('commerce::user.live.videos', [
            'liveSettings' => $this->lives->settings($w),
            'videos' => $videos,
            'products' => Product::query()->where('workspace_id', $w)->orderBy('name')->get(['id', 'name', 'slug']),
            'sliders' => StorefrontSlider::query()->where('workspace_id', $w)->get(),
            'storeUrl' => $this->storePublicUrl($r, $w),
            'stats' => [
                'total' => $videos->count(),
                'youtube' => $videos->filter(fn (LiveStream $v): bool => $v->youtubeId() !== null)->count(),
                'uploaded' => $videos->filter(fn (LiveStream $v): bool => filled($v->video_path) && ! $v->isExternalVideo())->count(),
                'in_slider' => $videos->where('is_in_slider', true)->count(),
            ],
        ]);
    }

    public function liveSettingsPage(Request $r): View
    {
        $w = $this->workspace($r);

        return view('commerce::user.live.settings', [
            'liveSettings' => $this->lives->settings($w),
            'facebookSignup' => app(MetaBusinessConnectService::class)->signupConfig(),
            'sliders' => StorefrontSlider::query()->where('workspace_id', $w)->get(),
            'storeUrl' => $this->storePublicUrl($r, $w),
        ]);
    }

    private function storePublicUrl(Request $request, int $w): ?string
    {
        $primary = StoreDomain::query()
            ->where('workspace_id', $w)
            ->where('is_primary', true)
            ->first();

        if ($primary) {
            return ($request->isSecure() ? 'https://' : 'http://').$primary->host;
        }

        $credentials = $this->cms->credentials($w, false);

        return ($credentials['storefront_url'] ?? '') ?: null;
    }

    private function redirectLivePage(Request $request, string $defaultRoute, ?string $message = null, string $level = 'success'): RedirectResponse
    {
        $allowed = [
            'live' => 'user.commerce.storefront.live',
            'videos' => 'user.commerce.storefront.videos',
            'live-settings' => 'user.commerce.storefront.live-settings',
        ];
        $target = $allowed[(string) $request->input('_return', '')] ?? $defaultRoute;

        $response = redirect()->route($target);
        if ($message) {
            $response->with($level, $message);
        }

        return $response;
    }

    private function redirectTab(Request $request, string $defaultTab, ?string $message = null, string $level = 'success'): RedirectResponse
    {
        $tab = (string) ($request->input('_tab') ?: $defaultTab);
        session()->flash('storefront_tab', $tab);
        $url = route('user.commerce.storefront.index').'?tab='.$tab.'#'.$tab;

        $response = redirect()->to($url);
        if ($message) {
            $response->with($level, $message);
        }

        return $response;
    }

    public function settings(AdminRequest $r): RedirectResponse
    {
        $w = $this->workspace($r);
        $existing = (array) (StorefrontSetting::query()->where('workspace_id', $w)->first()?->config ?? []);
        $newConfig = $r->validated('config');
        unset($newConfig['chat_channels']);
        $newConfig['wholesale_enabled'] = (bool) ($newConfig['wholesale_enabled'] ?? $existing['wholesale_enabled'] ?? true);
        $newConfig['retail_enabled'] = (bool) ($newConfig['retail_enabled'] ?? $existing['retail_enabled'] ?? true);
        $newConfig['recent_orders_ticker'] = (bool) ($newConfig['recent_orders_ticker'] ?? $existing['recent_orders_ticker'] ?? true);
        $newConfig['welcome_guide'] = (bool) ($newConfig['welcome_guide'] ?? $existing['welcome_guide'] ?? true);
        if (isset($existing['chat_channels'])) {
            $newConfig['chat_channels'] = $existing['chat_channels'];
        }
        if (isset($newConfig['seo'])) {
            $newConfig['seo']['noindex'] = (bool) ($newConfig['seo']['noindex'] ?? false);
        } elseif (isset($existing['seo'])) {
            $newConfig['seo'] = $existing['seo'];
        }
        if (isset($newConfig['pwa'])) {
            $newConfig['pwa']['enabled'] = (bool) ($newConfig['pwa']['enabled'] ?? false);
            $newConfig['pwa']['offline_images'] = array_values(array_filter((array) ($newConfig['pwa']['offline_images'] ?? [])));
        } elseif (isset($existing['pwa'])) {
            $newConfig['pwa'] = $existing['pwa'];
        }
        if (array_key_exists('feature_icons', $newConfig)) {
            $newConfig['feature_icons'] = app(FeatureIconCatalog::class)->clean((array) ($newConfig['feature_icons'] ?? []));
        } elseif ($r->boolean('feature_icons_submitted')) {
            $newConfig['feature_icons'] = [];
        } elseif (isset($existing['feature_icons'])) {
            $newConfig['feature_icons'] = $existing['feature_icons'];
        }
        $newConfig['facebook_app_secret'] = filled($newConfig['facebook_app_secret'] ?? null)
            ? Crypt::encryptString($newConfig['facebook_app_secret'])
            : ($existing['facebook_app_secret'] ?? null);
        if (isset($existing['tracking'])) {
            $newConfig['tracking'] = $existing['tracking'];
        }
        if (isset($existing['deployment'])) {
            $newConfig['deployment'] = $existing['deployment'];
        }
        if (isset($existing['live'])) {
            $newConfig['live'] = $existing['live'];
        }
        // These have their own pages; saving this form must not erase them.
        foreach (['push', 'trend_lab'] as $key) {
            if (isset($existing[$key])) {
                $newConfig[$key] = $existing[$key];
            }
        }

        if ($r->hasFile('android_app_file')) {
            $file = $r->file('android_app_file');
            $ext = strtolower($file->getClientOriginalExtension());
            $filename = 'app-android-'.time().'.'.$ext;
            $path = $file->storeAs('storefront/apps', $filename, 'public');
            $newConfig['app_android_url'] = Storage::disk('public')->url($path);
        }

        if ($r->hasFile('ios_app_file')) {
            $file = $r->file('ios_app_file');
            $ext = strtolower($file->getClientOriginalExtension());
            $filename = 'app-ios-'.time().'.'.$ext;
            $path = $file->storeAs('storefront/apps', $filename, 'public');
            $newConfig['app_ios_url'] = Storage::disk('public')->url($path);
        }

        StorefrontSetting::query()->updateOrCreate(['workspace_id' => $w], ['config' => $newConfig]);
        $workspace = Workspace::query()->findOrFail($w);
        if ($r->filled('business_type') && blank(data_get($workspace->settings, 'business_type'))) {
            $workspace->update(['settings' => [...(array) $workspace->settings, 'business_type' => $r->validated('business_type')]]);
        }
        StoreFeatures::flush();
        $this->invalidate($w);

        return $this->redirectTab($r, 'settings', 'Settings saved.');
    }

    public function uploadApp(AdminRequest $r): JsonResponse
    {
        $this->workspace($r);
        $file = $r->file('file');
        $platform = $r->input('platform', 'android') === 'ios' ? 'ios' : 'android';
        $ext = strtolower($file->getClientOriginalExtension());
        $filename = 'app-'.$platform.'-'.time().'.'.$ext;
        $path = $file->storeAs('storefront/apps', $filename, 'public');
        $url = Storage::disk('public')->url($path);

        return response()->json([
            'success' => true,
            'url' => $url,
            'path' => $path,
            'platform' => $platform,
            'filename' => $file->getClientOriginalName(),
            'size' => $file->getSize(),
        ]);
    }

    public function chatChannels(ChatChannelsRequest $r): RedirectResponse
    {
        $w = $this->workspace($r);
        $existing = (array) (StorefrontSetting::query()->where('workspace_id', $w)->first()?->config ?? []);
        $channels = array_replace_recursive(CmsService::CHAT_CHANNEL_DEFAULTS, $r->validated('chat_channels'));
        $channels['enabled'] = (bool) $channels['enabled'];
        foreach (['whatsapp', 'messenger', 'telegram', 'custom_chatbot'] as $channel) {
            $channels[$channel]['enabled'] = (bool) $channels[$channel]['enabled'];
        }
        $existing['chat_channels'] = $channels;
        StorefrontSetting::query()->updateOrCreate(['workspace_id' => $w], ['config' => $existing]);
        $this->invalidate($w);

        return $this->redirectTab($r, 'chat-channels', 'Contact channels saved.');
    }

    public function tracking(TrackingSettingsRequest $r, TrackingSettingsService $tracking): RedirectResponse
    {
        $w = $this->workspace($r);
        $tracking->save($w, $r->validated());
        $this->invalidate($w);

        return $this->redirectTab($r, 'tracking', 'Tracking settings saved.');
    }

    public function generateCredentials(AdminRequest $r): RedirectResponse
    {
        $w = $this->workspace($r);
        $target = (string) ($r->validated('target') ?? 'all');
        $this->cms->rotateCredentials($w, $target);

        return $this->redirectTab($r, 'deployment', $target === 'all' ? 'All storefront API secrets regenerated.' : 'Storefront secret key rotated.');
    }

    public function updateCredentials(AdminRequest $r): RedirectResponse
    {
        $w = $this->workspace($r);
        $this->cms->saveDeploymentEndpoints($w, $r->validated());

        return $this->redirectTab($r, 'deployment', 'Storefront deployment endpoints saved.');
    }

    public function updatePush(PushSettingsRequest $r, StorePushService $push): RedirectResponse
    {
        $push->save($this->workspace($r), $r->pushData());

        return $this->redirectTab($r, 'push', 'Push notification settings saved.');
    }

    /**
     * Sends a test alert to the phones a store customer signed in on, found by
     * the phone number they signed in with (e.g. the owner's own customer account).
     */
    public function testPush(PushTestRequest $r, StorePushService $push): RedirectResponse
    {
        $w = $this->workspace($r);
        if ($push->messaging($w) === null) {
            return $this->redirectTab($r, 'push', 'Turn push on and save a complete Firebase setup first.', 'error');
        }
        $customer = Customer::query()->where('workspace_id', $w)->where('verified_phone', $r->phone())->first();
        $devices = $customer === null ? collect() : MobileCustomerDevice::query()
            ->where('workspace_id', $w)
            ->where('customer_reference', 'storefront:'.$customer->id)
            ->get();
        if ($devices->isEmpty()) {
            return $this->redirectTab($r, 'push', 'No phone registered for '.$r->phone().': open the store app, sign in with this number and allow notifications.', 'error');
        }
        try {
            $devices->each(fn (MobileCustomerDevice $device) => $device->notifyNow(new MobileAlert('Test notification', 'Push notifications are working for this store.', ['type' => 'test'], $w)));
        } catch (\Throwable $exception) {
            report($exception);

            return $this->redirectTab($r, 'push', 'Firebase rejected the test: '.Str::limit($exception->getMessage(), 180), 'error');
        }

        return $this->redirectTab($r, 'push', 'Test notification sent to '.$devices->count().' '.Str::plural('phone', $devices->count()).'.');
    }

    public function editor(Request $r, int $id): View
    {
        $w = $this->workspace($r);

        return view('commerce::user.storefront-page', [
            'page' => StorefrontPage::query()->where('workspace_id', $w)->findOrFail($id),
            'sections' => StorefrontSection::query()->where('workspace_id', $w)->where('page_id', $id)->orderBy('position')->get(),
            'contents' => StorefrontContent::query()->where('workspace_id', $w)->latest()->limit(100)->get(),
            'sliders' => StorefrontSlider::query()->where('workspace_id', $w)->get(),
            'categories' => Category::query()->where('workspace_id', $w)->orderBy('name')->get(),
            'brands' => Brand::query()->where('workspace_id', $w)->orderBy('name')->get(),
            'products' => Product::query()->where('workspace_id', $w)->where('status', 'active')->select(['id', 'name', 'slug', 'primary_media_id'])->with('primaryMedia')->latest()->limit(100)->get(),
            'types' => CmsService::TYPES,
        ]);
    }

    public function savePage(AdminRequest $r, ?int $id = null): RedirectResponse
    {
        $w = $this->workspace($r);
        $sections = array_map(fn ($s) => $this->cms->validateSection($s), $r->validated('sections'));
        $page = null;
        DB::transaction(function () use ($r, $id, $w, $sections, &$page): void {
            $page = $id ? StorefrontPage::query()->where('workspace_id', $w)->findOrFail($id) : new StorefrontPage(['workspace_id' => $w]);
            abort_if(StorefrontPage::query()->where('workspace_id', $w)->where('slug', $r->input('slug'))->when($id, fn ($q) => $q->whereKeyNot($id))->exists(), 422, 'Page slug already exists.');
            $page->fill($r->safe()->only(['slug', 'title', 'seo']))->save();
            StorefrontSection::query()->where('workspace_id', $w)->where('page_id', $page->id)->delete();
            foreach ($sections as $i => $s) {
                StorefrontSection::query()->create(['workspace_id' => $w, 'page_id' => $page->id, ...array_intersect_key($s, array_flip(['type', 'config', 'active', 'visibility', 'starts_at', 'ends_at'])), 'position' => $i]);
            }
        });

        if ($r->boolean('publish_now') && $page) {
            $sectionRecords = StorefrontSection::query()->where('workspace_id', $w)->where('page_id', $page->id)->orderBy('position')->get()->toArray();
            $page->update(['status' => 'published', 'published_at' => now(), 'published_content' => ['title' => $page->title, 'seo' => $page->seo, 'sections' => $sectionRecords]]);
            $this->invalidate($w);

            return redirect()->route('user.commerce.storefront.pages.edit', $page->id)->with('success', 'Page saved and published live to your storefront.');
        }

        if ($r->input('save_action') === 'stay' || $id) {
            return redirect()->route('user.commerce.storefront.pages.edit', $page->id)->with('success', 'Page draft saved successfully.');
        }

        return redirect()->route('user.commerce.storefront.pages.edit', $page->id)->with('success', 'New page created! Start adding sections below.');
    }

    public function publish(AdminRequest $r, int $id): RedirectResponse
    {
        $w = $this->workspace($r);
        $p = StorefrontPage::query()->where('workspace_id', $w)->findOrFail($id);
        $sections = StorefrontSection::query()->where('workspace_id', $w)->where('page_id', $p->id)->orderBy('position')->get()->toArray();
        $p->update(['status' => 'published', 'published_at' => now(), 'published_content' => ['title' => $p->title, 'seo' => $p->seo, 'sections' => $sections]]);
        $this->invalidate($w);

        if ($r->input('_tab') === 'pages' || str_contains($r->headers->get('referer', ''), 'commerce/storefront')) {
            return $this->redirectTab($r, 'pages', 'Page published.');
        }

        return back()->with('success', 'Page published.');
    }

    public function deletePage(AdminRequest $r, int $id): RedirectResponse
    {
        $w = $this->workspace($r);
        $p = StorefrontPage::query()->where('workspace_id', $w)->findOrFail($id);
        abort_if($p->slug === 'home', 422, 'The home page cannot be deleted.');
        $p->delete();
        $this->invalidate($w);

        return $this->redirectTab($r, 'pages', 'Page deleted.');
    }

    public function preview(AdminRequest $r, StorefrontUrl $urls, int $id): RedirectResponse
    {
        $w = $this->workspace($r);
        $p = StorefrontPage::query()->where('workspace_id', $w)->findOrFail($id);
        abort_unless(StoreDomain::query()->where('workspace_id', $w)->where('is_primary', true)->where('status', 'active')->exists(), 422, 'Configure an active primary domain.');

        return redirect()->away($urls->path($w, '/api/draft?token='.urlencode($this->cms->previewToken($w, $p->slug)).'&slug='.urlencode($p->slug)));
    }

    public function slider(AdminRequest $r, ?int $id = null): RedirectResponse
    {
        $w = $this->workspace($r);
        $s = $id ? StorefrontSlider::query()->where('workspace_id', $w)->findOrFail($id) : new StorefrontSlider(['workspace_id' => $w]);
        $s->fill($r->validated())->save();
        $this->invalidate($w);

        session()->flash('storefront_slider', (string) $s->id);

        return $this->redirectTab($r, 'sliders', 'Slider saved.');
    }

    public function menu(AdminRequest $r): RedirectResponse
    {
        $w = $this->workspace($r);
        $slot = $r->validated('slot');
        StorefrontMenu::query()->updateOrCreate(['workspace_id' => $w, 'slot' => $slot], ['items' => $r->validated('items')]);
        $this->invalidate($w);

        session()->flash('storefront_tab', 'menus');

        return redirect()
            ->to(route('user.commerce.storefront.index').'?tab=menus&slot='.$slot.'#menus')
            ->with('success', 'Menu saved.');
    }

    public function addDomain(AdminRequest $r): RedirectResponse
    {
        $host = DomainResolver::normalize($r->validated('host'));
        abort_if(StoreDomain::query()->where('host', $host)->exists(), 422, 'Domain already registered.');
        $d = StoreDomain::query()->create(['workspace_id' => $this->workspace($r), 'host' => $host, 'verification_token' => Str::random(48)]);
        VerifyStoreDomainJob::dispatch($d->id);

        return $this->redirectTab($r, 'domains', 'Domain added. Configure DNS, then verify.');
    }

    public function verifyDomain(AdminRequest $r, int $id): RedirectResponse
    {
        $d = StoreDomain::query()->where('workspace_id', $this->workspace($r))->findOrFail($id);
        VerifyStoreDomainJob::dispatch($d->id);

        return $this->redirectTab($r, 'domains', 'Verification queued.');
    }

    public function primaryDomain(AdminRequest $r, int $id): RedirectResponse
    {
        $w = $this->workspace($r);
        DB::transaction(function () use ($w, $id): void {
            $this->workspacesLock($w);
            $d = StoreDomain::query()->where('workspace_id', $w)->where('status', 'active')->findOrFail($id);
            StoreDomain::query()->where('workspace_id', $w)->update(['is_primary' => false]);
            $d->update(['is_primary' => true]);
        });

        return $this->redirectTab($r, 'domains', 'Primary domain updated.');
    }

    private function workspacesLock(int $w): void
    {
        Workspace::query()->lockForUpdate()->findOrFail($w);
    }

    public function deleteDomain(AdminRequest $r, int $id): RedirectResponse
    {
        $d = StoreDomain::query()->where('workspace_id', $this->workspace($r))->findOrFail($id);
        abort_if($d->is_primary || $d->type === 'system', 422, 'Keep the system domain and choose another primary before removing this domain.');
        $d->delete();

        return $this->redirectTab($r, 'domains', 'Domain deleted.');
    }

    public function coupon(AdminRequest $r, ?int $id = null): RedirectResponse
    {
        $w = $this->workspace($r);
        $c = $id ? Coupon::query()->where('workspace_id', $w)->findOrFail($id) : new Coupon(['workspace_id' => $w]);
        $c->fill($r->validated())->save();

        return $this->redirectTab($r, 'coupons', 'Coupon saved.');
    }

    public function toggleCoupon(AdminRequest $r, int $id): RedirectResponse
    {
        $w = $this->workspace($r);
        $c = Coupon::query()->where('workspace_id', $w)->findOrFail($id);
        if ($r->has('active')) {
            $c->active = (bool) $r->input('active');
        } else {
            $c->active = ! $c->active;
        }
        $c->save();

        return $this->redirectTab($r, 'coupons', 'Coupon status updated.');
    }

    public function deleteCoupon(AdminRequest $r, int $id): RedirectResponse
    {
        $w = $this->workspace($r);
        $c = Coupon::query()->where('workspace_id', $w)->findOrFail($id);
        DB::transaction(function () use ($c): void {
            CouponUsage::query()->where('coupon_id', $c->id)->delete();
            $c->delete();
        });

        return $this->redirectTab($r, 'coupons', 'Coupon deleted successfully.');
    }

    public function review(AdminRequest $r, int $id): RedirectResponse
    {
        ProductReview::query()->where('workspace_id', $this->workspace($r))->findOrFail($id)->update($r->validated());

        return $this->redirectTab($r, 'reviews', 'Review updated.');
    }

    public function content(AdminRequest $r, ?int $id = null): RedirectResponse
    {
        $w = $this->workspace($r);
        $record = $id ? StorefrontContent::query()->where('workspace_id', $w)->whereIn('type', ['blog', 'faq', 'collection'])->findOrFail($id) : new StorefrontContent(['workspace_id' => $w]);
        $record->fill($r->safe()->only(['type', 'slug', 'data']));
        $record->published_at = $r->boolean('published') ? now() : null;
        $record->save();
        $this->invalidate($w);

        return $this->redirectTab($r, 'content', 'Content saved.');
    }

    public function deleteContent(Request $r, int $id): RedirectResponse
    {
        $w = $this->workspace($r);
        $record = StorefrontContent::query()->where('workspace_id', $w)->findOrFail($id);
        $tab = $record->type === 'contact' ? 'inquiries' : 'content';
        $record->delete();
        $this->invalidate($w);

        return $this->redirectTab($r, $tab, 'Item deleted.');
    }

    public function replyInquiry(ReplyInquiryRequest $r, int $id): RedirectResponse
    {
        $w = $this->workspace($r);
        $record = StorefrontContent::query()->where('workspace_id', $w)->where('type', 'contact')->findOrFail($id);
        $data = (array) ($record->data ?? []);
        $email = (string) ($data['email'] ?? '');
        abort_unless(filter_var($email, FILTER_VALIDATE_EMAIL), 422, 'This inquiry has no valid customer email.');

        $owner = $r->user();
        $senderName = (string) (Workspace::query()->whereKey($w)->value('name') ?: $owner->name);

        Mail::to($email)->queue(new InquiryReplyMail(
            replySubject: $r->validated('subject'),
            replyMessage: $r->validated('message'),
            ownerEmail: (string) $owner->email,
            senderName: $senderName,
            customerName: (string) ($data['name'] ?? 'there'),
            originalMessage: $data['message'] ?? null,
        ));

        $record->update(['data' => array_merge($data, [
            'replied_at' => now()->toIso8601String(),
            'reply_subject' => $r->validated('subject'),
            'reply_message' => $r->validated('message'),
            'replied_by' => $owner->email,
        ])]);

        return $this->redirectTab($r, 'inquiries', 'Reply sent to '.$email.'.');
    }

    public function renameDomain(AdminRequest $r, int $id): RedirectResponse
    {
        $w = $this->workspace($r);
        $domain = StoreDomain::query()->where('workspace_id', $w)->where('type', 'system')->findOrFail($id);
        $creds = $this->cms->credentials($w);
        $rootDomain = (string) ($creds['root_domain'] ?: config('storefront.root_domain', 'localhost'));
        $host = DomainResolver::normalize($r->validated('handle').'.'.$rootDomain);
        abort_if(StoreDomain::query()->where('host', $host)->whereKeyNot($id)->exists(), 422, 'Handle is already in use.');
        $domain->update(['handle' => $r->validated('handle'), 'host' => $host]);

        return $this->redirectTab($r, 'domains', 'Store handle updated.');
    }

    public function liveSettings(LiveAdminRequest $r): RedirectResponse
    {
        $w = $this->workspace($r);
        $this->lives->saveSettings($w, $r->validated());

        return $this->redirectLivePage($r, 'user.commerce.storefront.live-settings', 'Live streaming and Facebook Live settings saved.');
    }

    public function connectFacebookLive(ConnectMetaBusinessRequest $r, MetaBusinessConnectService $meta): RedirectResponse
    {
        $meta->connect($r->user(), $r->validated('code'));
        $pages = $this->facebook->connectedPages($this->workspace($r));

        return $this->redirectLivePage(
            $r,
            'user.commerce.storefront.live-settings',
            $pages === []
                ? __('Facebook connected, but no Page was shared. Click "Reconnect" and select your Page.')
                : __('Facebook connected. Choose the Page to stream to and save.'),
            $pages === [] ? 'error' : 'success'
        );
    }

    public function verifyFacebookLive(Request $r): RedirectResponse
    {
        $w = $this->workspace($r);
        $result = $this->facebook->verifyConnection($w);

        return $this->redirectLivePage(
            $r,
            'user.commerce.storefront.live-settings',
            $result['message'],
            $result['ready'] ? 'success' : 'error'
        );
    }

    public function storeLive(LiveAdminRequest $r): RedirectResponse
    {
        $w = $this->workspace($r);
        $validated = $r->validated();
        $stream = $this->lives->createStream(
            $w,
            $r->user()?->id,
            $validated,
            $r->file('thumbnail'),
            $r->file('video'),
        );

        $isVideo = filled($stream->video_path);

        return $this->redirectLivePage(
            $r,
            $isVideo ? 'user.commerce.storefront.videos' : 'user.commerce.storefront.live',
            $isVideo
                ? 'Video published to Storefront Live & Videos.'
                : 'Live stream scheduled.'
        );
    }

    public function toggleLiveSlider(LiveAdminRequest $r, int $id): RedirectResponse
    {
        $w = $this->workspace($r);
        $stream = LiveStream::query()->where('workspace_id', $w)->findOrFail($id);
        $validated = $r->validated();
        $enable = array_key_exists('enable', $validated)
            ? (bool) $validated['enable']
            : ! $stream->is_in_slider;

        $this->lives->syncToSlider(
            $stream,
            $enable,
            ! empty($validated['slider_id']) ? (int) $validated['slider_id'] : null
        );

        return $this->redirectLivePage(
            $r,
            'user.commerce.storefront.videos',
            $enable ? 'Video added to Storefront Hero Slider.' : 'Video removed from Storefront Hero Slider.'
        );
    }

    public function deleteLive(Request $r, int $id): RedirectResponse
    {
        $w = $this->workspace($r);
        $stream = LiveStream::query()->where('workspace_id', $w)->findOrFail($id);
        $defaultRoute = $stream->status === 'ended' ? 'user.commerce.storefront.videos' : 'user.commerce.storefront.live';

        if ($stream->is_in_slider) {
            $this->lives->syncToSlider($stream, false);
        }
        if (filled($stream->video_path) && ! $stream->isExternalVideo() && Storage::disk('public')->exists($stream->video_path)) {
            Storage::disk('public')->delete($stream->video_path);
        }
        if (filled($stream->thumbnail_path) && Storage::disk('public')->exists($stream->thumbnail_path)) {
            Storage::disk('public')->delete($stream->thumbnail_path);
        }

        $stream->delete();

        return $this->redirectLivePage($r, $defaultRoute, 'Deleted successfully.');
    }

    private function invalidate(int $w): void
    {
        RevalidateStorefront::dispatchAfterResponse($w, ['all']);
    }
}
