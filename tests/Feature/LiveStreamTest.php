<?php

use App\Models\User;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Storefront\Events\LiveCommentCreated;
use App\Modules\Commerce\Storefront\Events\LiveProductPinned;
use App\Modules\Commerce\Storefront\Events\LiveStreamStatusChanged;
use App\Modules\Commerce\Storefront\Events\LiveWebRtcSignal;
use App\Modules\Commerce\Storefront\Models\LiveStream;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontPage;
use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Modules\Commerce\Storefront\Models\StorefrontSlider;
use App\Modules\Commerce\Storefront\Services\CustomerService;
use App\Modules\Commerce\Storefront\Services\LiveStreamService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\MetaSocial\Services\MetaPageTokenResolver;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
        'storefront.platform_secret' => str_repeat('p', 40),
        'storefront.preview_secret' => str_repeat('v', 40),
        'cache.default' => 'array',
    ]);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Schema::table('users', fn ($t) => $t->softDeletes());
    (require database_path('migrations/2026_02_09_055051_create_permission_tables.php'))->up();
    Queue::fake();
    Event::fake([
        LiveStreamStatusChanged::class,
        LiveWebRtcSignal::class,
        LiveCommentCreated::class,
        LiveProductPinned::class,
    ]);
    Storage::fake('public');

    $ownerId = DB::table('users')->insertGetId(['name' => 'Store Owner']);
    $this->owner = new User;
    $this->owner->forceFill(['id' => $ownerId, 'first_name' => 'Store', 'last_name' => 'Owner']);
    $this->owner->exists = true;

    $this->store = Workspace::query()->create([
        'name' => 'One',
        'slug' => 'one',
        'status' => 'active',
        'owner_id' => $ownerId,
    ]);
    StoreDomain::query()->create([
        'workspace_id' => $this->store->id,
        'host' => 'one.localhost',
        'is_primary' => true,
        'status' => 'active',
        'verification_token' => 'test',
        'type' => 'system',
    ]);

    $this->headers = [
        'X-Storefront-Secret' => str_repeat('p', 40),
        'X-Store-Host' => 'one.localhost',
    ];

    $this->contact = Contact::withoutEvents(fn () => Contact::query()->create([
        'workspace_id' => $this->store->id,
        'name' => 'Alice Customer',
        'phone' => '+8801700000000',
        'source' => 'website',
        'opt_in_status' => 'unknown',
    ]));
    $this->customer = app(CustomerService::class)->enroll($this->contact, true);
    $this->customerHeaders = [
        ...$this->headers,
        'Authorization' => 'Bearer '.$this->customer->createToken('test', ['storefront'], now()->addDay())->plainTextToken,
    ];

    $this->product = Product::query()->create([
        'workspace_id' => $this->store->id,
        'name' => 'Heavyweight Hoodie',
        'slug' => 'heavyweight-hoodie',
        'sku' => 'hoodie-01',
        'status' => 'active',
        'visibility' => 'published',
        'selling_mode' => 'retail',
        'single_piece_price' => 45,
    ]);
    ProductVariant::query()->create([
        'workspace_id' => $this->store->id,
        'product_id' => $this->product->id,
        'sku' => 'hoodie-01-l',
        'meta_retailer_id' => 'hoodie-01-l',
        'size' => 'L',
        'price' => 45,
        'stock_quantity' => 10,
        'status' => 'active',
    ]);
});

afterEach(function (): void {
    DB::disconnect('sqlite');
});

it('allows owner mobile app to go live on storefront, relay webrtc signals, pin products, save mp4 to public storage, and promote to hero slider', function (): void {
    Sanctum::actingAs($this->owner);

    // 1. Create live stream from mobile app
    $createRes = $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives", [
        'title' => 'Winter Drop Live Showcase',
        'description' => 'Live fitting and exclusive discounts',
        'broadcast_platforms' => ['storefront'],
        'product_ids' => [$this->product->id],
        'add_to_slider' => true,
    ])->assertCreated();

    $liveId = $createRes->json('data.id');
    $slug = $createRes->json('data.slug');
    expect($slug)->toBe('winter-drop-live-showcase');

    // 2. Start live stream
    $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/{$liveId}/start", [
        'broadcast_platforms' => ['storefront'],
    ])->assertOk()->assertJsonPath('data.status', 'live');

    Event::assertDispatched(LiveStreamStatusChanged::class, fn ($e) => $e->status === 'live' && $e->streamId === $liveId);

    // 3. Storefront sees active live stream & mobile storefront endpoint also sees it
    $this->getJson('/api/storefront/v1/lives/active', $this->headers)
        ->assertOk()
        ->assertJsonPath('data.active_live.slug', $slug);

    $this->getJson('/api/v1/mobile/storefront/lives', ['X-Store-Host' => 'one.localhost'])
        ->assertOk()
        ->assertJsonCount(1, 'data.live_streams');

    // 4. WebRTC Signaling (Viewer -> Owner and Owner -> Viewer via Reverb)
    $this->postJson("/api/storefront/v1/lives/{$slug}/signal", [
        'type' => 'viewer-join',
        'sender_peer_id' => 'viewer_123',
        'payload' => ['sdp' => 'mock-offer'],
    ], $this->headers)->assertOk();

    Event::assertDispatched(LiveWebRtcSignal::class, fn ($e) => $e->type === 'viewer-join' && $e->senderPeerId === 'viewer_123');

    $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/{$liveId}/signal", [
        'type' => 'offer',
        'sender_peer_id' => 'owner_broadcaster',
        'target_peer_id' => 'viewer_123',
        'payload' => ['sdp' => "v=0\r\na=ssrc:1 msid:a b\r\n"],
    ])->assertOk();

    // TrimStrings strips the SDP's final CRLF; browsers reject it without one.
    Event::assertDispatched(LiveWebRtcSignal::class, fn ($e) => $e->type === 'offer'
        && $e->payload['sdp'] === "v=0\r\na=ssrc:1 msid:a b\r\n");

    // 5. Pin product in real time
    $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/{$liveId}/pin-product", [
        'product_id' => $this->product->id,
    ])->assertOk()->assertJsonPath('data.pinned_product_id', $this->product->id);

    Event::assertDispatched(LiveProductPinned::class, fn ($e) => $e->pinnedProductId === $this->product->id);

    // 6. Customer posts live comment & likes stream
    $this->postJson("/api/storefront/v1/lives/{$slug}/comments", [
        'body' => 'Does this hoodie come in XL?',
    ], $this->customerHeaders)->assertCreated()->assertJsonPath('data.author_name', 'Alice Customer');

    Event::assertDispatched(LiveCommentCreated::class);

    $this->postJson("/api/storefront/v1/lives/{$slug}/react", [
        'action' => 'like',
    ], $this->headers)->assertOk()->assertJsonPath('data.likes_count', 1);

    // 7. Stop stream and upload recorded MP4 video to public storage + promote to Hero Slider
    $videoFile = UploadedFile::fake()->create('live-recording.mp4', 2048, 'video/mp4');
    $thumbFile = UploadedFile::fake()->image('cover.jpg');

    $stopRes = $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/{$liveId}/stop", [
        'video' => $videoFile,
        'thumbnail' => $thumbFile,
        'add_to_slider' => true,
        'duration_seconds' => 185,
    ])->assertOk();

    expect($stopRes->json('data.status'))->toBe('ended')
        ->and($stopRes->json('data.is_in_slider'))->toBeTrue()
        ->and($stopRes->json('data.duration_seconds'))->toBe(185)
        ->and($stopRes->json('data.video_url'))->toContain('/storage/commerce/lives/');

    $streamModel = LiveStream::query()->findOrFail($liveId);
    Storage::disk('public')->assertExists($streamModel->video_path);
    Storage::disk('public')->assertExists($streamModel->thumbnail_path);

    // 8. Verify Hero Slider now contains the saved video slide
    $slider = StorefrontSlider::query()->where('workspace_id', $this->store->id)->first();
    expect($slider)->not->toBeNull()
        ->and($slider->slides[0]['video'])->toBe($streamModel->video_path)
        ->and($slider->slides[0]['button_link'])->toBe('/live/'.$slug);

    // 9. Storefront /lives archive now lists the recorded stream
    $this->getJson('/api/storefront/v1/lives', $this->headers)
        ->assertOk()
        ->assertJsonCount(0, 'data.live_streams')
        ->assertJsonCount(1, 'data.recorded_streams')
        ->assertJsonPath('data.recorded_streams.0.slug', $slug);
});

it('simultaneously streams to facebook live and storefront when facebook settings are up to date, and syncs facebook comments', function (): void {
    Sanctum::actingAs($this->owner);

    Http::fake([
        'https://graph.facebook.com/*/123456789/live_videos' => Http::response([
            'id' => 'fb_live_999',
            'stream_url' => 'rtmps://live-api-s.facebook.com:443/rtmp/FB-KEY-999',
            'secure_stream_url' => 'rtmps://live-api-s.facebook.com:443/rtmp/FB-KEY-999',
            'permalink_url' => '/FashionFiest/videos/fb_live_999',
        ], 200),
        'https://graph.facebook.com/*/123456789*' => Http::response([
            'id' => '123456789',
            'name' => 'FashionFiest Official Page',
        ], 200),
        'https://graph.facebook.com/*/fb_live_999*' => function ($request) {
            if ($request->method() === 'POST') {
                return Http::response(['id' => 'fb_live_999'], 200);
            }

            return Http::response([
                'live_views' => 42,
                'comments' => [
                    'data' => [
                        [
                            'id' => 'fb_comment_1',
                            'from' => ['name' => 'Facebook Shopper'],
                            'message' => 'Watching live from Facebook!',
                            'created_time' => now()->toIso8601String(),
                        ],
                    ],
                ],
            ], 200);
        },
    ]);

    // 1. Save & verify Facebook settings
    $this->putJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/settings", [
        'enabled' => true,
        'default_platforms' => ['storefront', 'facebook'],
        'facebook' => [
            'enabled' => true,
            'use_connected_messenger_page' => false,
            'page_id' => '123456789',
            'page_name' => 'FashionFiest Official Page',
            'page_access_token' => 'EAAB_VALID_PAGE_TOKEN',
            'sync_facebook_comments' => true,
        ],
    ])->assertOk();

    $verifyRes = $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/facebook/verify")
        ->assertOk();
    expect($verifyRes->json('data.ready'))->toBeTrue()
        ->and($verifyRes->json('data.page_name'))->toBe('FashionFiest Official Page');

    // 2. Create & Start simultaneous broadcast (Storefront + Facebook Live)
    $createRes = $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives", [
        'title' => 'Dual Platform Simulcast Live',
        'broadcast_platforms' => ['storefront', 'facebook'],
    ])->assertCreated();

    $liveId = $createRes->json('data.id');

    $startRes = $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/{$liveId}/start", [
        'broadcast_platforms' => ['storefront', 'facebook'],
    ])->assertOk();

    expect($startRes->json('data.status'))->toBe('live')
        ->and($startRes->json('data.facebook_status'))->toBe('live')
        ->and($startRes->json('data.facebook_live_id'))->toBe('fb_live_999')
        ->and($startRes->json('data.facebook_permalink_url'))->toBe('https://www.facebook.com/FashionFiest/videos/fb_live_999');

    // 3. Sync Facebook Live comments and viewer count into unified DB & Reverb
    $syncRes = $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/{$liveId}/facebook/sync")
        ->assertOk();
    expect($syncRes->json('data.imported_comments'))->toBe(1)
        ->and($syncRes->json('data.facebook_viewer_count'))->toBe(42);

    // 4. Stop simultaneous stream
    $stopRes = $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/{$liveId}/stop")
        ->assertOk();
    expect($stopRes->json('data.status'))->toBe('ended')
        ->and($stopRes->json('data.facebook_status'))->toBe('ended');
});

it('streams to a facebook page picked from connect with facebook without storing its token', function (): void {
    Sanctum::actingAs($this->owner);

    $resolver = Mockery::mock(MetaPageTokenResolver::class);
    $resolver->shouldReceive('pages')->andReturn([['id' => '555', 'name' => 'Connected Brand Page']]);
    $resolver->shouldReceive('forPage')->with($this->store->id, '555')->andReturn('EAAB_CONNECTED_TOKEN');
    app()->instance(MetaPageTokenResolver::class, $resolver);

    Http::fake([
        'https://graph.facebook.com/*/555/live_videos' => Http::response(['id' => 'fb_live_555', 'secure_stream_url' => 'rtmps://fb/555'], 200),
        '*' => Http::response([], 200),
    ]);

    $this->putJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/settings", [
        'facebook' => ['enabled' => true, 'page_id' => '555'],
    ])->assertOk();

    $fb = StorefrontSetting::query()->where('workspace_id', $this->store->id)->first()->config['live']['facebook'];
    expect($fb['page_access_token'])->toBe('')
        ->and($fb['page_name'])->toBe('Connected Brand Page');

    $liveId = $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives", [
        'title' => 'Connected Page Live',
        'broadcast_platforms' => ['storefront', 'facebook'],
    ])->assertCreated()->json('data.id');

    $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/{$liveId}/start", [
        'broadcast_platforms' => ['storefront', 'facebook'],
    ])->assertOk()->assertJsonPath('data.facebook_live_id', 'fb_live_555');

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/555/live_videos')
        && $request->hasHeader('Authorization', 'Bearer EAAB_CONNECTED_TOKEN'));
});

it('stores a manually entered facebook page token encrypted', function (): void {
    Sanctum::actingAs($this->owner);

    $this->putJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/settings", [
        'facebook' => ['enabled' => true, 'page_id' => '123', 'page_access_token' => 'EAAB_MANUAL'],
    ])->assertOk();

    $stored = StorefrontSetting::query()->where('workspace_id', $this->store->id)->first()->config['live']['facebook']['page_access_token'];
    expect($stored)->not->toBe('EAAB_MANUAL')
        ->and(Crypt::decryptString($stored))->toBe('EAAB_MANUAL');
});

it('blocks facebook-only broadcast when facebook settings are not configured', function (): void {
    Sanctum::actingAs($this->owner);

    $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives", [
        'title' => 'FB Only Stream Without Config',
        'broadcast_platforms' => ['facebook'],
    ])->assertStatus(422);
});

it('exposes active live status in cms settings, renders live_videos cms sections, and cleans up public storage on delete', function (): void {
    Sanctum::actingAs($this->owner);

    $videoFile = UploadedFile::fake()->create('studio-drop.mp4', 1024, 'video/mp4');
    $createRes = $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives", [
        'title' => 'CMS Header & Section Test Live',
        'broadcast_platforms' => ['storefront'],
        'video' => $videoFile,
        'add_to_slider' => true,
    ])->assertCreated();

    $liveId = $createRes->json('data.id');

    $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/{$liveId}/start", [
        'broadcast_platforms' => ['storefront'],
    ])->assertOk();

    // CMS settings endpoint reflects active live status for header indicator
    $this->getJson('/api/storefront/v1/cms/settings', $this->headers)
        ->assertOk()
        ->assertJsonPath('data.live_shopping.enabled', true)
        ->assertJsonPath('data.live_shopping.is_live_now', true)
        ->assertJsonPath('data.live_shopping.active_live.id', $liveId);

    // Verify the LiveStreamService settings & formatted stream structure used by the Owner Panel
    $liveService = app(LiveStreamService::class);
    $ownerLiveSettings = $liveService->settings($this->store->id);
    // phpunit.xml broadcasts through the null driver, so clients must not try to connect.
    expect($ownerLiveSettings['enabled'])->toBeTrue()
        ->and($ownerLiveSettings['reverb']['enabled'])->toBeFalse();

    // Toggle slider off and back on via mobile owner endpoint
    $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/{$liveId}/toggle-slider", [
        'enable' => false,
    ])->assertOk()->assertJsonPath('data.is_in_slider', false);

    $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/{$liveId}/toggle-slider", [
        'enable' => true,
    ])->assertOk()->assertJsonPath('data.is_in_slider', true);

    $streamModel = LiveStream::query()->findOrFail($liveId);
    $videoPath = $streamModel->video_path;
    Storage::disk('public')->assertExists($videoPath);

    // Delete stream and verify public storage file & slider slide are cleaned up
    $this->deleteJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/{$liveId}")
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    Storage::disk('public')->assertMissing($videoPath);
    expect(LiveStream::query()->find($liveId))->toBeNull();
});

it('enables reverb websocket details only when broadcasting through reverb', function (): void {
    config(['broadcasting.default' => 'reverb']);
    expect(app(LiveStreamService::class)->reverbConfig()['enabled'])->toBeTrue();

    config(['broadcasting.default' => 'log']);
    expect(app(LiveStreamService::class)->reverbConfig()['enabled'])->toBeFalse();
});

it('sends every comma separated turn relay url as one ice server entry', function (): void {
    StorefrontSetting::query()->updateOrCreate(['workspace_id' => $this->store->id], [
        'config' => ['live' => [
            'turn_url' => 'turn:relay.test:3478?transport=udp, turn:relay.test:3478?transport=tcp,turns:relay.test:5349',
            'turn_username' => 'relay-user',
            'turn_credential' => 'relay-pass',
        ]],
    ]);

    $iceServers = app(LiveStreamService::class)->settings($this->store->id)['ice_servers'];

    expect(end($iceServers))->toBe([
        'urls' => [
            'turn:relay.test:3478?transport=udp',
            'turn:relay.test:3478?transport=tcp',
            'turns:relay.test:5349',
        ],
        'username' => 'relay-user',
        'credential' => 'relay-pass',
    ]);
});

it('keeps the stream key out of public storefront live payloads', function (): void {
    $stream = LiveStream::query()->create([
        'workspace_id' => $this->store->id,
        'title' => 'Key check',
        'slug' => 'key-check',
        'stream_key' => 'secret-stream-key',
        'status' => 'ended',
        'broadcast_platforms' => ['storefront'],
    ]);

    $service = app(LiveStreamService::class);

    expect($service->formatStream($stream, true, false))->not->toHaveKey('stream_key')
        ->and($service->formatStream($stream, true, true)['stream_key'])->toBe('secret-stream-key');
});

it('keeps an ended stream\'s end time and duration when a recording is uploaded later', function (): void {
    $stream = LiveStream::query()->create([
        'workspace_id' => $this->store->id,
        'title' => 'Ended earlier',
        'slug' => 'ended-earlier',
        'stream_key' => 'ended-earlier-key',
        'status' => 'ended',
        'broadcast_platforms' => ['storefront'],
        'started_at' => now()->subDays(3),
        'ended_at' => now()->subDays(3)->addHour(),
        'duration_seconds' => 3600,
    ]);

    $ended = app(LiveStreamService::class)->stopStream($stream, UploadedFile::fake()->create('later.mp4', 512, 'video/mp4'));

    expect($ended->duration_seconds)->toBe(3600)
        ->and($ended->ended_at->isSameMinute(now()->subDays(3)->addHour()))->toBeTrue()
        ->and($ended->video_path)->not->toBeNull();
});

it('returns pusher websocket connection details when broadcasting through pusher', function (): void {
    config([
        'broadcasting.default' => 'pusher',
        'broadcasting.connections.pusher.key' => 'pusher-test-key',
        'broadcasting.connections.pusher.options.cluster' => 'ap2',
    ]);

    expect(app(LiveStreamService::class)->reverbConfig())->toBe([
        'app_key' => 'pusher-test-key',
        'host' => 'ws-ap2.pusher.com',
        'port' => 443,
        'scheme' => 'https',
        'enabled' => true,
    ]);
});

it('broadcasts an empty webrtc signal payload as a json object so mobile clients can decode it', function (): void {
    $event = new LiveWebRtcSignal(1, 'viewer-join', 'viewer_1', 'owner_broadcaster', []);

    expect(json_encode($event->broadcastWith()))->toContain('"payload":{}');
});

it('keeps live controls working when the realtime server is down and reports signal relay as unavailable', function (): void {
    Sanctum::actingAs($this->owner);
    Event::swap(Event::getFacadeRoot()->dispatcher);
    Broadcast::extend('failing', fn () => new class extends Broadcaster
    {
        public function auth($request): mixed
        {
            return null;
        }

        public function validAuthenticationResponse($request, $result): mixed
        {
            return null;
        }

        public function broadcast(array $channels, $event, array $payload = []): void
        {
            throw new BroadcastException('Realtime server unreachable.');
        }
    });
    config([
        'broadcasting.default' => 'failing',
        'broadcasting.connections.failing' => ['driver' => 'failing'],
    ]);

    $live = LiveStream::query()->create([
        'workspace_id' => $this->store->id,
        'title' => 'Offline Realtime Live',
        'slug' => 'offline-realtime-live',
        'stream_key' => 'offline-key',
        'status' => 'scheduled',
        'broadcast_platforms' => ['storefront'],
    ]);

    $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/{$live->id}/start", [
        'broadcast_platforms' => ['storefront'],
    ])->assertOk()->assertJsonPath('data.status', 'live');

    $this->postJson('/api/storefront/v1/lives/offline-realtime-live/signal', [
        'type' => 'viewer-join',
        'sender_peer_id' => 'viewer_1',
        'payload' => [],
    ], $this->headers)->assertStatus(503);
});

it('lists active catalog products for the owner live studio', function (): void {
    Sanctum::actingAs($this->owner);

    $this->getJson("/api/v1/mobile/workspaces/{$this->store->id}/lives")
        ->assertOk()
        ->assertJsonPath('data.catalog_products.0.id', $this->product->id);
});

it('forbids owner live endpoints for workspace members without storefront permissions', function (): void {
    if (! Schema::hasColumn('workspace_members', 'workspace_role_id')) {
        Schema::table('workspace_members', fn ($t) => $t->unsignedBigInteger('workspace_role_id')->nullable());
    }
    $memberId = DB::table('users')->insertGetId(['name' => 'Packer']);
    DB::table('workspace_members')->insert(['workspace_id' => $this->store->id, 'user_id' => $memberId, 'role' => 'member', 'status' => 'active']);
    $member = new User;
    $member->forceFill(['id' => $memberId, 'first_name' => 'Packer']);
    $member->exists = true;
    Sanctum::actingAs($member);

    $this->getJson("/api/v1/mobile/workspaces/{$this->store->id}/lives")->assertForbidden();
    $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives", ['title' => 'Nope'])->assertForbidden();
});

it('creates a youtube video entry, exposes embed and thumbnail fields on storefront endpoints, and deletes safely without disk files', function (): void {
    Sanctum::actingAs($this->owner);

    StorefrontPage::query()->updateOrCreate(
        ['workspace_id' => $this->store->id, 'slug' => 'home'],
        [
            'title' => 'Home',
            'status' => 'published',
            'published_at' => now()->subMinute(),
            'published_content' => [
                'title' => 'Home',
                'seo' => [],
                'sections' => [
                    [
                        'id' => 1,
                        'type' => 'live_videos',
                        'active' => true,
                        'visibility' => 'all',
                        'config' => ['title' => 'Live & Videos', 'limit' => 6],
                    ],
                ],
            ],
        ],
    );

    // Rejects invalid non-YouTube URLs
    $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives", [
        'title' => 'Invalid Video Link',
        'video_url' => 'https://example.com/not-youtube.mp4',
    ])->assertStatus(422);

    // Accepts a YouTube shorts / share / watch link and normalizes it
    $createRes = $this->postJson("/api/v1/mobile/workspaces/{$this->store->id}/lives", [
        'title' => 'Autumn Collection Lookbook',
        'description' => 'Full walk-through on YouTube.',
        'broadcast_platforms' => ['storefront'],
        'video_url' => 'https://youtu.be/dQw4w9WgXcQ?si=test123',
        'product_ids' => [$this->product->id],
    ])->assertCreated();

    $liveId = $createRes->json('data.id');
    $slug = $createRes->json('data.slug');

    expect($createRes->json('data.status'))->toBe('ended')
        ->and($createRes->json('data.video_url'))->toBe('https://www.youtube.com/watch?v=dQw4w9WgXcQ')
        ->and($createRes->json('data.youtube_id'))->toBe('dQw4w9WgXcQ')
        ->and($createRes->json('data.video_embed_url'))->toBe('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ')
        ->and($createRes->json('data.thumbnail_url'))->toBe('https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg');

    // Included in /api/storefront/v1/lives recorded_streams
    $this->getJson('/api/storefront/v1/lives', $this->headers)
        ->assertOk()
        ->assertJsonCount(1, 'data.recorded_streams')
        ->assertJsonPath('data.recorded_streams.0.youtube_id', 'dQw4w9WgXcQ')
        ->assertJsonPath('data.recorded_streams.0.video_embed_url', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ');

    // Included in /api/storefront/v1/lives/{slug}
    $this->getJson("/api/storefront/v1/lives/{$slug}", $this->headers)
        ->assertOk()
        ->assertJsonPath('data.youtube_id', 'dQw4w9WgXcQ')
        ->assertJsonPath('data.video_embed_url', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ');

    // Included in cms/pages/home live_videos section
    $homeSections = $this->getJson('/api/storefront/v1/cms/pages/home', $this->headers)
        ->assertOk()
        ->json('data.sections');
    $liveSection = collect($homeSections)->firstWhere('type', 'live_videos');
    expect($liveSection)->not->toBeNull()
        ->and($liveSection['data'][0]['youtube_id'])->toBe('dQw4w9WgXcQ')
        ->and($liveSection['data'][0]['video_embed_url'])->toBe('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ');

    // Deleting an external YouTube entry cleans up cleanly without touching local disk
    $this->deleteJson("/api/v1/mobile/workspaces/{$this->store->id}/lives/{$liveId}")
        ->assertOk()
        ->assertJsonPath('data.deleted', true);
    expect(LiveStream::query()->find($liveId))->toBeNull();
});
