<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Services\CustomerService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Manufacturing\Jobs\NotifyManufacturingEvent;
use App\Modules\Manufacturing\Models\GalleryItem;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\Manufacturing\Models\ProductType;
use App\Modules\Manufacturing\Models\Quotation;
use App\Modules\Manufacturing\Services\CostingService;
use App\Modules\Manufacturing\Services\ManufacturingNumberService;
use App\Modules\Manufacturing\Services\QuotationService;
use App\Modules\Media\Models\Media;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'storefront.platform_secret' => str_repeat('p', 40), 'cache.default' => 'array']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    foreach (glob(app_path('Modules/Manufacturing/Database/Migrations/*.php')) as $migration) {
        (require $migration)->up();
    }
    Queue::fake();
    Storage::fake('local');

    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'settings' => ['commerce' => ['currency' => 'USD']]]);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active']);
    foreach ([$this->store, $this->other] as $w) {
        StoreDomain::query()->create(['workspace_id' => $w->id, 'host' => $w->slug.'.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    }
    ManufacturingSetting::forWorkspace($this->store->id)->update(['enabled' => true, 'default_min_qty' => 50]);
    $this->headers = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost'];
    $makeCustomer = function (Workspace $workspace, string $phone) {
        $contact = Contact::withoutEvents(fn () => Contact::query()->create(['workspace_id' => $workspace->id, 'name' => 'Buyer '.$phone, 'phone' => $phone, 'source' => 'website', 'opt_in_status' => 'unknown']));

        return app(CustomerService::class)->enroll($contact, true);
    };
    $this->customer = $makeCustomer($this->store, '+8801700000000');
    $this->stranger = $makeCustomer($this->store, '+8801700000009');
    $token = fn ($customer): string => 'Bearer '.$customer->createToken('test', ['storefront'], now()->addDay())->plainTextToken;
    $this->auth = [...$this->headers, 'Authorization' => $token($this->customer)];
    $this->strangerAuth = [...$this->headers, 'Authorization' => $token($this->stranger)];
    $this->type = ProductType::query()->create(['workspace_id' => $this->store->id, 'name' => 'Oversized T-shirt', 'min_qty' => 100, 'fabrics' => ['Combed Cotton'], 'gsm_options' => [180, 220]]);
    $this->staff = (new User)->forceFill(['id' => DB::table('users')->insertGetId(['name' => 'Merch'])]);

    $this->payload = fn (array $overrides = []): array => array_merge([
        'product_type_id' => $this->type->id,
        'fabric' => 'Combed Cotton',
        'gsm' => 220,
        'size_breakdown' => [['color' => 'Black', 'size' => 'M', 'qty' => 60], ['color' => 'Black', 'size' => 'L', 'qty' => 40], ['color' => 'White', 'size' => 'M', 'qty' => 50]],
        'customization' => [['type' => 'screen_print', 'placement' => 'Front chest', 'notes' => '2 colours']],
        'target_price' => '4.25',
        'required_by' => now()->addMonth()->toDateString(),
        'delivery_destination' => 'Dhaka',
    ], $overrides);
    $this->submit = fn (array $overrides = [], ?string $key = null) => $this->postJson('/api/storefront/v1/me/manufacturing/inquiries', ($this->payload)($overrides), [...$this->auth, 'Idempotency-Key' => $key ?? (string) Str::uuid()]);
});
afterEach(function (): void {
    DB::disconnect('sqlite');
});

it('serves the builder config only when the store has turned manufacturing on', function (): void {
    $this->getJson('/api/storefront/v1/manufacturing/config', $this->headers)->assertOk()
        ->assertJsonPath('data.min_qty', 50)
        ->assertJsonPath('data.product_types.0.name', 'Oversized T-shirt')
        ->assertJsonPath('data.product_types.0.gsm_options', [180, 220]);
    $this->getJson('/api/storefront/v1/manufacturing/config', [...$this->headers, 'X-Store-Host' => 'two.localhost'])->assertNotFound();
    $this->getJson('/api/v1/mobile/storefront/manufacturing/config', ['X-Store-Host' => 'one.localhost'])->assertOk();
});

it('creates a numbered inquiry with merged sizes, files and a customer timeline, without touching cart or orders', function (): void {
    $key = (string) Str::uuid();
    $response = $this->post('/api/storefront/v1/me/manufacturing/inquiries', [
        ...($this->payload)(['size_breakdown' => json_encode([['color' => 'Black', 'size' => 'M', 'qty' => 60], ['color' => 'black', 'size' => 'm', 'qty' => 40], ['color' => 'White', 'size' => 'L', 'qty' => 0]])]),
        'customization' => json_encode([['type' => 'embroidery', 'placement' => 'Left chest']]),
        'files' => ['logo' => [UploadedFile::fake()->image('logo.png')], 'tech_pack' => [UploadedFile::fake()->create('pack.pdf', 120, 'application/pdf')]],
    ], [...$this->auth, 'Idempotency-Key' => $key, 'Accept' => 'application/json'])->assertCreated();

    $response->assertJsonPath('data.number', 'MFG-00001')
        ->assertJsonPath('data.status', 'submitted')
        ->assertJsonPath('data.total_qty', 100)
        ->assertJsonPath('data.size_breakdown', [['color' => 'Black', 'size' => 'M', 'qty' => 100]])
        ->assertJsonPath('data.target_price', '4.25')
        ->assertJsonCount(2, 'data.files')
        ->assertJsonPath('data.timeline.0.label', 'Inquiry MFG-00001 received');
    $inquiry = Inquiry::query()->sole();
    expect($inquiry->target_price_minor)->toBe(425)
        ->and(Order::query()->count())->toBe(0)
        ->and(Cart::query()->count())->toBe(0);
    Storage::disk('local')->assertExists($inquiry->files()->first()->path);
    Queue::assertPushed(NotifyManufacturingEvent::class);

    ($this->submit)([], $key)->assertOk()->assertJsonPath('data.number', 'MFG-00001');
    expect(Inquiry::query()->count())->toBe(1);
    ($this->submit)()->assertCreated()->assertJsonPath('data.number', 'MFG-00002');
});

it('enforces the minimum quantity, file types and an idempotency key', function (): void {
    ($this->submit)(['size_breakdown' => [['color' => 'Black', 'size' => 'M', 'qty' => 99]]])->assertUnprocessable()->assertJsonValidationErrors('size_breakdown');
    $this->post('/api/storefront/v1/me/manufacturing/inquiries', [...($this->payload)(), 'files' => ['design' => [UploadedFile::fake()->create('virus.exe', 10)]]], [...$this->auth, 'Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('files.design.0');
    $this->postJson('/api/storefront/v1/me/manufacturing/inquiries', ($this->payload)(), $this->auth)->assertStatus(422);
    $this->postJson('/api/storefront/v1/me/manufacturing/inquiries', ($this->payload)(), [...$this->headers, 'Idempotency-Key' => (string) Str::uuid()])->assertUnauthorized();
});

it('keeps each customer to their own inquiries', function (): void {
    ($this->submit)()->assertCreated();
    $this->getJson('/api/storefront/v1/me/manufacturing/inquiries', $this->auth)->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/storefront/v1/me/manufacturing/inquiries', $this->strangerAuth)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/storefront/v1/me/manufacturing/inquiries/MFG-00001', $this->strangerAuth)->assertNotFound();
    $file = Inquiry::query()->sole()->files()->create(['kind' => 'logo', 'disk' => 'local', 'path' => 'x/logo.png', 'original_name' => 'logo.png', 'uploaded_by_type' => 'customer']);
    $this->get("/api/storefront/v1/me/manufacturing/inquiries/MFG-00001/files/{$file->id}", $this->strangerAuth)->assertNotFound();
});

it('never exposes costing, margins or internal events to the customer, and lets them accept the quotation', function (): void {
    ($this->submit)()->assertCreated();
    $inquiry = Inquiry::query()->sole();
    $costing = app(CostingService::class)->save($inquiry, ['quantity' => 150, 'margin_percent' => '30', 'lines' => [
        ['category' => 'fabric', 'basis' => 'per_piece', 'qty' => '0.25', 'unit_cost' => '6.00'],
        ['category' => 'print', 'basis' => 'per_order', 'qty' => '1', 'unit_cost' => '45.00'],
    ]], $this->staff);
    expect($costing->total_cost_minor)->toBe(27000)
        ->and($costing->unit_cost_minor)->toBe(180)
        ->and($costing->unit_price_minor)->toBe(234);

    $quotations = app(QuotationService::class);
    $draft = $quotations->saveDraft($inquiry->refresh(), ['costing_id' => $costing->id, 'items' => $quotations->suggestedItems($inquiry, $costing), 'discount' => '10'], $this->staff);
    $detail = $this->getJson('/api/storefront/v1/me/manufacturing/inquiries/MFG-00001', $this->auth)->assertOk()->assertJsonCount(0, 'data.quotations');
    $quotations->send($draft, $this->staff);

    $response = $this->getJson('/api/storefront/v1/me/manufacturing/inquiries/MFG-00001', $this->auth)->assertOk()
        ->assertJsonPath('data.status', 'quoted')
        ->assertJsonPath('data.quotations.0.number', 'QT-00001')
        ->assertJsonPath('data.quotations.0.total', '341.00')
        ->assertJsonPath('data.quotations.0.can_respond', true);
    $json = $response->getContent();
    $keys = [];
    $walk = function (array $data) use (&$walk, &$keys): void {
        foreach ($data as $key => $value) {
            $keys[] = (string) $key;
            if (is_array($value)) {
                $walk($value);
            }
        }
    };
    $walk($response->json());
    expect(collect($keys)->filter(fn (string $key): bool => (bool) preg_match('/cost|margin|created_by|assigned|actor|visibility/i', $key))->values()->all())->toBe([]);
    foreach (['270.00', '1.80', '30.00', 'Costing v1', 'Merch'] as $secret) {
        expect(str_contains($json, '"'.$secret) || str_contains($json, $secret.'"') || str_contains($json, $secret.' '))->toBeFalse("Customer payload leaked [{$secret}]");
    }

    $quotationId = $draft->id;
    $this->postJson("/api/storefront/v1/me/manufacturing/inquiries/MFG-00001/quotations/{$quotationId}/respond", ['response' => 'revision'], $this->auth)->assertUnprocessable()->assertJsonValidationErrors('note');
    $this->postJson("/api/storefront/v1/me/manufacturing/inquiries/MFG-00001/quotations/{$quotationId}/respond", ['response' => 'accept'], $this->strangerAuth)->assertNotFound();
    $this->postJson("/api/storefront/v1/me/manufacturing/inquiries/MFG-00001/quotations/{$quotationId}/respond", ['response' => 'accept'], $this->auth)->assertOk()
        ->assertJsonPath('data.status', 'accepted')
        ->assertJsonPath('data.quotations.0.status', 'accepted');
    $this->postJson("/api/storefront/v1/me/manufacturing/inquiries/MFG-00001/quotations/{$quotationId}/respond", ['response' => 'reject'], $this->auth)->assertUnprocessable();
    $this->get("/api/storefront/v1/me/manufacturing/inquiries/MFG-00001/quotations/{$quotationId}/pdf", $this->auth)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(Order::query()->count())->toBe(0);
});

it('supersedes the previous quotation and refuses answers to expired ones', function (): void {
    ($this->submit)()->assertCreated();
    $inquiry = Inquiry::query()->sole();
    $quotations = app(QuotationService::class);
    $items = [['description' => 'Tee', 'quantity' => 150, 'unit_price' => '3.00']];
    $first = $quotations->send($quotations->saveDraft($inquiry, ['items' => $items], $this->staff), $this->staff);
    $this->postJson("/api/storefront/v1/me/manufacturing/inquiries/MFG-00001/quotations/{$first->id}/respond", ['response' => 'revision', 'note' => 'Can you do 2.80?'], $this->auth)->assertOk()->assertJsonPath('data.status', 'revision_requested');
    $second = $quotations->send($quotations->saveDraft($inquiry->refresh(), ['items' => $items], $this->staff), $this->staff);
    expect($second->number)->toBe('QT-00002')->and($second->version)->toBe(2)->and($inquiry->refresh()->status)->toBe('quoted');

    $second->update(['valid_until' => now()->subDay()->toDateString()]);
    $this->getJson('/api/storefront/v1/me/manufacturing/inquiries/MFG-00001', $this->auth)->assertJsonPath('data.quotations.0.status', 'expired')->assertJsonPath('data.quotations.0.can_respond', false);
    $this->postJson("/api/storefront/v1/me/manufacturing/inquiries/MFG-00001/quotations/{$second->id}/respond", ['response' => 'accept'], $this->auth)->assertUnprocessable();
    expect(Quotation::query()->find($first->id)->status)->toBe('revision_requested');
});

it('lets the customer cancel before quoting and add files while open', function (): void {
    ($this->submit)()->assertCreated();
    $this->post('/api/storefront/v1/me/manufacturing/inquiries/MFG-00001/files', ['files' => ['reference' => [UploadedFile::fake()->image('ref.jpg')]]], [...$this->auth, 'Accept' => 'application/json'])->assertOk()->assertJsonCount(1, 'data.files');
    $this->postJson('/api/storefront/v1/me/manufacturing/inquiries/MFG-00001/cancel', [], $this->auth)->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->post('/api/storefront/v1/me/manufacturing/inquiries/MFG-00001/files', ['files' => ['reference' => [UploadedFile::fake()->image('ref.jpg')]]], [...$this->auth, 'Accept' => 'application/json'])->assertUnprocessable();
});

it('numbers inquiries per workspace and skips numbers already taken', function (): void {
    $numbers = app(ManufacturingNumberService::class);
    Inquiry::query()->create(['workspace_id' => $this->store->id, 'number' => 'MFG-00001', 'submission_reference' => (string) Str::uuid(), 'product_name' => 'x', 'size_breakdown' => [], 'total_qty' => 1, 'currency' => 'USD']);
    expect($numbers->next($this->store->id, 'inquiry'))->toBe('MFG-00002')
        ->and($numbers->next($this->store->id, 'inquiry'))->toBe('MFG-00003')
        ->and($numbers->next($this->other->id, 'inquiry'))->toBe('MFG-00001');
});

it('serves the factory profile and gallery publicly, per store, without hidden items', function (): void {
    $media = fn (string $type, string $path): int => Media::query()->create(['name' => $path, 'file_name' => $path, 'original_name' => $path, 'mime_type' => $type === 'video' ? 'video/mp4' : 'image/jpeg', 'extension' => 'jpg', 'type' => $type, 'size' => 10, 'disk' => 'local', 'path' => $path])->id;
    ManufacturingSetting::forWorkspace($this->store->id)->update(['profile' => ['name' => 'One Knit', 'about' => 'We knit.', 'machines' => ['Juki'], 'highlights' => [['title' => 'QC', 'text' => 'Every piece']], 'cover_media_id' => $media('image', 'cover.jpg'), 'leaders' => [['media_id' => $media('image', 'md.jpg'), 'name' => 'Person One', 'role' => 'MD', 'message' => 'Welcome']]]]);
    $gallery = GalleryItem::class;
    $gallery::query()->create(['workspace_id' => $this->store->id, 'media_id' => $media('image', 'a.jpg'), 'category' => 'factory', 'caption' => 'Floor', 'product_type_id' => $this->type->id]);
    $gallery::query()->create(['workspace_id' => $this->store->id, 'media_id' => $media('video', 'b.mp4'), 'category' => 'production']);
    $gallery::query()->create(['workspace_id' => $this->store->id, 'media_id' => $media('image', 'c.jpg'), 'category' => 'team', 'active' => false]);
    $gallery::query()->create(['workspace_id' => $this->other->id, 'media_id' => $media('image', 'd.jpg'), 'category' => 'team']);

    $this->getJson('/api/storefront/v1/manufacturing/config', $this->headers)->assertOk()
        ->assertJsonPath('data.has_factory_profile', true)->assertJsonPath('data.gallery_count', 2);
    $this->getJson('/api/storefront/v1/manufacturing/factory', $this->headers)->assertOk()
        ->assertJsonPath('data.profile.name', 'One Knit')
        ->assertJsonPath('data.profile.machines', ['Juki'])
        ->assertJsonPath('data.profile.highlights.0.title', 'QC')
        ->assertJsonMissingPath('data.profile.cover_media_id')
        ->assertJsonPath('data.profile.leaders.0.name', 'Person One')->assertJsonMissingPath('data.profile.leaders.0.media_id')
        ->assertJsonPath('data.product_types.0.name', 'Oversized T-shirt')
        ->assertJsonPath('data.gallery_count', 2)
        ->assertJsonPath('data.gallery.0.product_type.name', 'Oversized T-shirt');
    expect($this->getJson('/api/storefront/v1/manufacturing/factory', $this->headers)->json('data.profile.cover_url'))->toContain('cover.jpg');
    $this->getJson('/api/storefront/v1/manufacturing/gallery', $this->headers)->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('categories', ['factory', 'production'])->assertJsonPath('data.1.kind', 'video');
    $this->getJson('/api/storefront/v1/manufacturing/gallery?category=production', $this->headers)->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/storefront/v1/manufacturing/gallery?kind=video', $this->headers)->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.kind', 'video')->assertJsonPath('kinds', ['image' => 1, 'video' => 1]);
    $this->getJson('/api/storefront/v1/manufacturing/gallery?kind=video&category=factory', $this->headers)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/storefront/v1/manufacturing/gallery?kind=document', $this->headers)->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/storefront/v1/manufacturing/factory', [...$this->headers, 'X-Store-Host' => 'two.localhost'])->assertNotFound();
    $this->getJson('/api/v1/mobile/storefront/manufacturing/gallery', ['X-Store-Host' => 'one.localhost'])->assertOk();
});
