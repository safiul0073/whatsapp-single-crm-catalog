<?php

use App\Models\User;
use App\Modules\Commerce\Database\Seeders\CommerceDemoSeeder;
use App\Modules\Commerce\Jobs\ReconcileMetaCatalogsJob;
use App\Modules\Commerce\Jobs\SyncMetaCatalogJob;
use App\Modules\Commerce\Models\Audience;
use App\Modules\Commerce\Models\Brand;
use App\Modules\Commerce\Models\Catalog;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Models\CommerceMessageAttempt;
use App\Modules\Commerce\Models\InventoryMovement;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\VariantPreset;
use App\Modules\Commerce\Services\CatalogDiagnosticsService;
use App\Modules\Commerce\Services\CatalogFeedService;
use App\Modules\Commerce\Services\CatalogMessageService;
use App\Modules\Commerce\Services\CatalogSyncService;
use App\Modules\Commerce\Services\GarmentPricingService;
use App\Modules\Commerce\Services\OrderIntakeService;
use App\Modules\Commerce\Services\OrderWorkflowService;
use App\Modules\Commerce\Services\ProductService;
use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\Inbox\Models\Message;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MarketingChannels\Services\ChannelManager;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Media\Models\Media;
use App\Modules\WhatsAppCloud\Services\WhatsAppMessagePayloadBuilder;
use App\Modules\Workspaces\Services\WorkspacePermissionResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

function commerceContext(): array
{
    $user = User::factory()->create();
    $workspace = app(WorkspaceResolver::class)->current($user);
    $channel = ChannelAccount::query()->create([
        'workspace_id' => $workspace->id,
        'provider' => 'whatsapp',
        'name' => 'US Sales',
        'status' => 'connected',
        'provider_account_id' => 'waba-1',
        'provider_phone_id' => 'phone-1',
        'provider_display_id' => '+14155550100',
    ]);
    $contact = Contact::query()->create(['workspace_id' => $workspace->id, 'name' => 'US Buyer', 'phone' => '+14155552671', 'country' => 'US']);
    $conversation = Conversation::query()->create(['workspace_id' => $workspace->id, 'channel_account_id' => $channel->id, 'provider' => 'whatsapp', 'contact_id' => $contact->id, 'session_expires_at' => now()->addHours(24)]);

    return compact('user', 'workspace', 'channel', 'contact', 'conversation');
}

function commerceProduct(int $workspaceId): Product
{
    $suffix = Product::query()->where('workspace_id', $workspaceId)->count();
    $sku = 'JKT-BLK-M'.($suffix > 0 ? '-'.$suffix : '');

    return app(ProductService::class)->create($workspaceId, [
        'name' => 'Performance Jacket',
        'brand' => 'Dhaka Apparel',
        'description' => 'Water-resistant garment',
        'condition' => 'new',
        'audience' => 'adult',
        'country_of_origin' => 'BD',
        'status' => 'active',
        'selling_mode' => 'both',
        'options' => [
            ['name' => 'Size', 'code' => 'size', 'values' => ['M', 'L']],
            ['name' => 'Material', 'code' => 'material', 'values' => ['Polyester']],
        ],
        'variants' => [[
            'sku' => $sku,
            'meta_retailer_id' => 'meta-'.strtolower($sku),
            'attributes' => ['size' => 'M', 'color' => 'Black', 'material' => 'Polyester'],
            'price' => 49.95,
            'stock_quantity' => 5,
            'status' => 'active',
        ]],
    ]);
}

function commerceMedia(User $user, string $name, string $type = 'image'): Media
{
    $extension = $type === 'video' ? 'mp4' : 'jpg';

    return Media::query()->create([
        'name' => $name,
        'file_name' => $name.'.'.$extension,
        'original_name' => $name.'.'.$extension,
        'mime_type' => $type === 'video' ? 'video/mp4' : 'image/jpeg',
        'extension' => $extension,
        'type' => $type,
        'size' => 1024,
        'disk' => 'public',
        'path' => 'commerce/'.$name.'.'.$extension,
        'uploaded_by' => $user->id,
    ]);
}

it('no longer serves the old public shop pages', function (string $path): void {
    $this->get($path)->assertNotFound();
})->with(['/products', '/shop', '/shop/products']);

it('shows commerce sidebar links to a permitted web user', function (): void {
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');

    $user = User::factory()->create();
    $user->givePermissionTo(['commerce.view', 'commerce.manage']);
    $this->actingAs($user);

    $sidebar = view('components.layouts.partials.user-sidebar')->render();

    expect($user->can('commerce.view'))->toBeTrue()
        ->and($user->can('commerce.manage'))->toBeTrue()
        ->and($sidebar)
        ->toContain('>Commerce<')
        ->toContain('>Products<')
        ->toContain('>Categories<')
        ->toContain('>Brands<')
        ->toContain('>Audiences<')
        ->toContain('>Orders<')
        ->toContain('>Meta Catalog<');
});

it('provides a dedicated workspace-scoped category management page', function (): void {
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    $context = commerceContext();
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);

    $this->actingAs($context['user'])
        ->post(route('user.commerce.categories.store'), [
            'name' => 'Outerwear',
            'is_active' => true,
        ])
        ->assertRedirect();

    $category = Category::query()
        ->where('workspace_id', $context['workspace']->id)
        ->where('name', 'Outerwear')
        ->firstOrFail();

    $this->get(route('user.commerce.categories.index'))
        ->assertOk()
        ->assertSee('Product categories')
        ->assertSee('Outerwear');

    $this->put(route('user.commerce.categories.update', $category), [
        'name' => 'Jackets & Outerwear',
        'is_active' => true,
    ])->assertRedirect();

    expect($category->fresh()->name)->toBe('Jackets & Outerwear')
        ->and($category->fresh()->workspace_id)->toBe($context['workspace']->id);

    $this->put(route('user.commerce.categories.update', $category), [
        'name' => 'Jackets & Outerwear',
        'is_active' => true,
        'image' => 'https://example.com/storage/media/jackets.jpg',
    ])->assertRedirect();

    expect($category->fresh()->image_url)->toBe('https://example.com/storage/media/jackets.jpg');

    $this->get(route('user.commerce.categories.index'))
        ->assertOk()
        ->assertSee('Category image')
        ->assertSee('https://example.com/storage/media/jackets.jpg', false);

    $this->put(route('user.commerce.categories.update', $category), [
        'name' => 'Jackets & Outerwear',
        'is_active' => true,
        'image' => '',
    ])->assertRedirect();

    expect($category->fresh()->image)->toBeNull();
});

it('manages table-backed brands and audiences on separate pages', function (): void {
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    $context = commerceContext();
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);
    $this->actingAs($context['user']);

    $this->post(route('user.commerce.brands.store'), ['name' => 'Dhaka Apparel', 'is_active' => true])->assertRedirect();
    $this->post(route('user.commerce.audiences.store'), ['name' => 'Women', 'is_active' => true])->assertRedirect();

    $brand = Brand::query()->where('workspace_id', $context['workspace']->id)->where('name', 'Dhaka Apparel')->firstOrFail();
    $audience = Audience::query()->where('workspace_id', $context['workspace']->id)->where('name', 'Women')->firstOrFail();

    $this->get(route('user.commerce.brands.index'))->assertOk()->assertSee('Dhaka Apparel');
    $this->get(route('user.commerce.audiences.index'))->assertOk()->assertSee('Women');

    expect($brand->workspace_id)->toBe($context['workspace']->id)
        ->and($audience->workspace_id)->toBe($context['workspace']->id);
});

it('deletes products individually and in bulk inside the active workspace', function (): void {
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    $context = commerceContext();
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);
    $this->actingAs($context['user']);

    $single = Product::query()->create([
        'workspace_id' => $context['workspace']->id,
        'name' => 'Single Delete Shirt',
        'slug' => 'single-delete-shirt',
        'status' => 'draft',
    ]);
    $bulkOne = Product::query()->create([
        'workspace_id' => $context['workspace']->id,
        'name' => 'Bulk Delete Shirt',
        'slug' => 'bulk-delete-shirt',
        'status' => 'draft',
    ]);
    $bulkTwo = Product::query()->create([
        'workspace_id' => $context['workspace']->id,
        'name' => 'Bulk Delete Jacket',
        'slug' => 'bulk-delete-jacket',
        'status' => 'draft',
    ]);

    $this->delete(route('user.commerce.products.destroy', $single))->assertRedirect();
    $this->delete(route('user.commerce.products.bulk-destroy'), ['ids' => [$bulkOne->id, $bulkTwo->id]])->assertRedirect();

    $this->assertDatabaseMissing('commerce_products', ['id' => $single->id]);
    $this->assertDatabaseMissing('commerce_products', ['id' => $bulkOne->id]);
    $this->assertDatabaseMissing('commerce_products', ['id' => $bulkTwo->id]);
});

it('deletes empty categories brands and audiences individually and in bulk', function (): void {
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    $context = commerceContext();
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);
    $this->actingAs($context['user']);

    $singleCategory = Category::query()->create(['workspace_id' => $context['workspace']->id, 'name' => 'Single Category', 'slug' => 'single-category']);
    $bulkCategories = Category::query()->insert([
        ['workspace_id' => $context['workspace']->id, 'name' => 'Bulk Category One', 'slug' => 'bulk-category-one', 'created_at' => now(), 'updated_at' => now()],
        ['workspace_id' => $context['workspace']->id, 'name' => 'Bulk Category Two', 'slug' => 'bulk-category-two', 'created_at' => now(), 'updated_at' => now()],
    ]);
    $categoryIds = Category::query()->where('workspace_id', $context['workspace']->id)->where('slug', 'like', 'bulk-category-%')->pluck('id')->all();

    $singleBrand = Brand::query()->create(['workspace_id' => $context['workspace']->id, 'name' => 'Single Brand', 'slug' => 'single-brand']);
    $bulkBrand = Brand::query()->create(['workspace_id' => $context['workspace']->id, 'name' => 'Bulk Brand', 'slug' => 'bulk-brand']);
    $singleAudience = Audience::query()->create(['workspace_id' => $context['workspace']->id, 'name' => 'Single Audience', 'slug' => 'single-audience']);
    $bulkAudience = Audience::query()->create(['workspace_id' => $context['workspace']->id, 'name' => 'Bulk Audience', 'slug' => 'bulk-audience']);

    expect($bulkCategories)->toBeTrue();

    $this->delete(route('user.commerce.categories.destroy', $singleCategory))->assertRedirect();
    $this->delete(route('user.commerce.categories.bulk-destroy'), ['ids' => $categoryIds])->assertRedirect();
    $this->delete(route('user.commerce.brands.destroy', $singleBrand))->assertRedirect();
    $this->delete(route('user.commerce.brands.bulk-destroy'), ['ids' => [$bulkBrand->id]])->assertRedirect();
    $this->delete(route('user.commerce.audiences.destroy', $singleAudience))->assertRedirect();
    $this->delete(route('user.commerce.audiences.bulk-destroy'), ['ids' => [$bulkAudience->id]])->assertRedirect();

    $this->assertDatabaseMissing('commerce_categories', ['id' => $singleCategory->id]);
    foreach ($categoryIds as $categoryId) {
        $this->assertDatabaseMissing('commerce_categories', ['id' => $categoryId]);
    }
    $this->assertDatabaseMissing('commerce_brands', ['id' => $singleBrand->id]);
    $this->assertDatabaseMissing('commerce_brands', ['id' => $bulkBrand->id]);
    $this->assertDatabaseMissing('commerce_audiences', ['id' => $singleAudience->id]);
    $this->assertDatabaseMissing('commerce_audiences', ['id' => $bulkAudience->id]);
});

it('blocks bulk deletion of in-use taxonomy records and records from other workspaces', function (): void {
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    $context = commerceContext();
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);
    $this->actingAs($context['user']);

    $category = Category::query()->create(['workspace_id' => $context['workspace']->id, 'name' => 'Assigned Category', 'slug' => 'assigned-category']);
    $brand = Brand::query()->create(['workspace_id' => $context['workspace']->id, 'name' => 'Assigned Brand', 'slug' => 'assigned-brand']);
    $audience = Audience::query()->create(['workspace_id' => $context['workspace']->id, 'name' => 'Assigned Audience', 'slug' => 'assigned-audience']);

    Product::query()->create([
        'workspace_id' => $context['workspace']->id,
        'category_id' => $category->id,
        'brand_id' => $brand->id,
        'audience_id' => $audience->id,
        'name' => 'Assigned Product',
        'slug' => 'assigned-product',
        'status' => 'draft',
    ]);

    $this->from(route('user.commerce.categories.index'))
        ->delete(route('user.commerce.categories.bulk-destroy'), ['ids' => [$category->id]])
        ->assertRedirect(route('user.commerce.categories.index'))
        ->assertSessionHasErrors('ids');
    $this->from(route('user.commerce.brands.index'))
        ->delete(route('user.commerce.brands.bulk-destroy'), ['ids' => [$brand->id]])
        ->assertRedirect(route('user.commerce.brands.index'))
        ->assertSessionHasErrors('ids');
    $this->from(route('user.commerce.audiences.index'))
        ->delete(route('user.commerce.audiences.bulk-destroy'), ['ids' => [$audience->id]])
        ->assertRedirect(route('user.commerce.audiences.index'))
        ->assertSessionHasErrors('ids');

    $otherContext = commerceContext();
    $otherProduct = Product::query()->create([
        'workspace_id' => $otherContext['workspace']->id,
        'name' => 'Other Workspace Product',
        'slug' => 'other-workspace-product',
        'status' => 'draft',
    ]);

    $this->delete(route('user.commerce.products.bulk-destroy'), ['ids' => [$otherProduct->id]])->assertNotFound();
});

it('shows seeded demo products in product management', function (): void {
    $context = commerceContext();
    config(['commerce-demo.workspace_id' => $context['workspace']->id]);
    Storage::fake('public');
    $this->seed(CommerceDemoSeeder::class);
    expect(Product::query()->where('workspace_id', $context['workspace']->id)->where('slug', 'like', 'demo-%')->count())->toBe(5);
    Permission::findOrCreate('commerce.view', 'web');
    $context['user']->givePermissionTo('commerce.view');
    $this->actingAs($context['user'])
        ->get(route('user.commerce.products.index'))
        ->assertOk()
        ->assertSee('data-product-table', false)
        ->assertSee('data-product-grid', false)
        ->assertSeeText('Essential 180 GSM Heavyweight Combed Cotton Crewneck T-Shirt');
});

it('stores arbitrary apparel options and variants inside a workspace', function (): void {
    $context = commerceContext();
    $product = commerceProduct($context['workspace']->id);

    expect($product->options)->toHaveCount(2)
        ->and($product->options->firstWhere('code', 'material')->values->pluck('value')->all())->toBe(['Polyester'])
        ->and($product->variants)->toHaveCount(1)
        ->and($product->variants->first()->attributes['color'])->toBe('Black');
});

it('persists an ordered gallery with one primary image and one video', function (): void {
    $context = commerceContext();
    $product = commerceProduct($context['workspace']->id);
    $front = commerceMedia($context['user'], 'front');
    $detail = commerceMedia($context['user'], 'detail');
    $video = commerceMedia($context['user'], 'fit-video', 'video');

    app(ProductService::class)->updateGallery($product, [
        ['id' => $front->id, 'alt_text' => 'Front view', 'is_primary' => true],
        ['id' => $detail->id, 'alt_text' => 'Fabric detail', 'is_primary' => false],
        ['id' => $video->id, 'alt_text' => 'Fit video', 'is_primary' => false],
    ]);

    expect($product->fresh()->primary_media_id)->toBe($front->id)
        ->and($product->fresh()->gallery)->toHaveCount(3)
        ->and($product->fresh()->gallery->pluck('media_id')->all())->toBe([$front->id, $detail->id, $video->id])
        ->and($product->fresh()->gallery->where('is_primary', true))->toHaveCount(1);
});

it('creates a resumable draft and persists its gallery through wizard routes', function (): void {
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    $context = commerceContext();
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);
    $brand = Brand::query()->create(['workspace_id' => $context['workspace']->id, 'name' => 'Dhaka Apparel', 'slug' => 'dhaka-apparel', 'is_active' => true]);
    $audience = Audience::query()->create(['workspace_id' => $context['workspace']->id, 'name' => 'Women', 'slug' => 'women', 'is_active' => true]);

    $response = $this->actingAs($context['user'])->post(route('user.commerce.products.store'), [
        'name' => 'Everyday Oxford Shirt',
        'selling_mode' => 'retail',
        'brand_id' => $brand->id,
        'description' => 'A versatile cotton shirt.',
        'condition' => 'new',
        'audience_id' => $audience->id,
        'country_of_origin' => 'BD',
    ]);

    $product = Product::query()->where('workspace_id', $context['workspace']->id)->where('name', 'Everyday Oxford Shirt')->firstOrFail();
    $response->assertRedirect(route('user.commerce.products.edit', ['product' => $product, 'step' => 2]));
    expect($product->status)->toBe('draft')
        ->and($product->wizard_step)->toBe(2)
        ->and($product->brand_id)->toBe($brand->id)
        ->and($product->audience_id)->toBe($audience->id)
        ->and($product->brand)->toBe('Dhaka Apparel')
        ->and($product->audience)->toBe('Women');

    $front = commerceMedia($context['user'], 'wizard-front');
    $galleryResponse = $this->put(route('user.commerce.products.gallery.update', $product), [
        'media' => [[
            'id' => $front->id,
            'alt_text' => 'Front view of the Oxford shirt',
            'is_primary' => true,
        ]],
    ]);

    $galleryResponse->assertRedirect(route('user.commerce.products.edit', ['product' => $product, 'step' => 3]));
    expect($product->fresh()->primary_media_id)->toBe($front->id)
        ->and($product->fresh()->wizard_step)->toBe(4)
        ->and($product->fresh()->gallery)->toHaveCount(1);
});

it('generates stable variant combinations from saved options', function (): void {
    $context = commerceContext();
    $product = commerceProduct($context['workspace']->id);

    $preview = app(ProductService::class)->variantPreview($product);

    expect($preview)->toHaveCount(2)
        ->and(collect($preview)->pluck('attributes.size')->all())->toBe(['M', 'L'])
        ->and($preview[0]['sku'])->not->toBeEmpty();
});

it('generates a Meta CSV feed with merchant URLs and configured currency prices', function (): void {
    $context = commerceContext();
    $product = commerceProduct($context['workspace']->id);
    $catalog = Catalog::query()->create(['workspace_id' => $context['workspace']->id, 'channel_account_id' => $context['channel']->id, 'meta_catalog_id' => 'catalog-1', 'feed_token' => str_repeat('a', 64), 'currency' => 'BDT']);

    $response = app(CatalogFeedService::class)->response($catalog);
    ob_start();
    $response->sendContent();
    $csv = ob_get_clean();

    expect($csv)->toContain('meta-jkt-blk-m')
        ->toContain('49.95 BDT')
        ->toContain(app(StorefrontUrl::class)->product($context['workspace']->id, $product->slug))
        ->toContain('Polyester')
        ->and($catalog->fresh()->last_item_count)->toBe(1);
});

it('builds WhatsApp Cloud catalog and multi-product template payloads', function (): void {
    $builder = app(WhatsAppMessagePayloadBuilder::class);

    $catalogPayload = $builder->build('+1 (415) 555-2671', [
        'type' => 'catalog_message',
        'body' => 'Browse our catalog.',
        'thumbnail_product_retailer_id' => 'meta-jkt-blk-m',
    ]);
    $templatePayload = $builder->build('+1 (415) 555-2671', [
        'type' => 'template',
        'template_name' => 'multi_product_offer',
        'language' => 'en_US',
        'components' => [[
            'type' => 'button',
            'sub_type' => 'MPM',
            'index' => '0',
            'parameters' => [[
                'type' => 'action',
                'action' => [
                    'thumbnail_product_retailer_id' => 'meta-jkt-blk-m',
                    'sections' => [[
                        'title' => 'Jackets',
                        'product_items' => [['product_retailer_id' => 'meta-jkt-blk-m']],
                    ]],
                ],
            ]],
        ]],
    ]);

    expect($catalogPayload['messaging_product'])->toBe('whatsapp')
        ->and($catalogPayload['type'])->toBe('interactive')
        ->and($catalogPayload['interactive']['type'])->toBe('catalog_message')
        ->and($catalogPayload['interactive']['action']['parameters']['thumbnail_product_retailer_id'])->toBe('meta-jkt-blk-m')
        ->and(data_get($templatePayload, 'template.components.0.sub_type'))->toBe('MPM')
        ->and(data_get($templatePayload, 'template.components.0.parameters.0.action.sections.0.product_items.0.product_retailer_id'))->toBe('meta-jkt-blk-m');
});

it('includes additional gallery images in the Meta feed', function (): void {
    config(['app.url' => 'https://store.example.com', 'app.asset_url' => 'https://store.example.com', 'filesystems.disks.public.url' => 'https://store.example.com/storage']);
    config(['filesystems.disks.public.url' => 'https://store.example.com/storage']);
    URL::forceRootUrl('https://store.example.com');
    URL::forceScheme('https');
    $context = commerceContext();
    $product = commerceProduct($context['workspace']->id);
    $front = commerceMedia($context['user'], 'feed-front');
    $back = commerceMedia($context['user'], 'feed-back');
    app(ProductService::class)->updateGallery($product, [
        ['id' => $front->id, 'alt_text' => 'Front', 'is_primary' => true],
        ['id' => $back->id, 'alt_text' => 'Back', 'is_primary' => false],
    ]);
    $catalog = Catalog::query()->create(['workspace_id' => $context['workspace']->id, 'channel_account_id' => $context['channel']->id, 'meta_catalog_id' => 'catalog-1', 'feed_token' => str_repeat('c', 64), 'currency' => 'USD']);

    $response = app(CatalogFeedService::class)->response($catalog);
    ob_start();
    $response->sendContent();
    $csv = ob_get_clean();

    expect($csv)->toContain('https://store.example.com/storage/commerce/feed-back.jpg');
});

it('queues idempotent direct catalog synchronization after capability checks pass', function (): void {
    Queue::fake();
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => 'catalog-api', 'name' => 'US Store'], 200)]);
    config(['app.url' => 'https://store.example.com', 'app.asset_url' => 'https://store.example.com', 'filesystems.disks.public.url' => 'https://store.example.com/storage']);
    URL::forceRootUrl('https://store.example.com');
    URL::forceScheme('https');
    $context = commerceContext();
    $context['workspace']->update(['settings' => array_merge((array) $context['workspace']->settings, ['commerce' => ['currency' => 'USD']])]);
    $context['channel']->update(['credentials' => ['access_token' => 'secret-token']]);
    $product = commerceProduct($context['workspace']->id);
    $front = commerceMedia($context['user'], 'api-front');
    app(ProductService::class)->updateGallery($product, [['id' => $front->id, 'alt_text' => 'Front', 'is_primary' => true]]);
    $catalog = Catalog::query()->create(['workspace_id' => $context['workspace']->id, 'channel_account_id' => $context['channel']->id, 'meta_catalog_id' => 'catalog-api', 'feed_token' => str_repeat('d', 64), 'sync_mode' => 'api', 'currency' => 'USD']);

    $run = app(CatalogSyncService::class)->queue($catalog);

    expect($run->status)->toBe('queued');
    Queue::assertPushed(SyncMetaCatalogJob::class, fn (SyncMetaCatalogJob $job): bool => $job->runId === $run->id);
});

it('persists an outbound product attempt once when the same send is retried', function (): void {
    $context = commerceContext();
    $product = commerceProduct($context['workspace']->id);
    Catalog::query()->create([
        'workspace_id' => $context['workspace']->id,
        'channel_account_id' => $context['channel']->id,
        'meta_catalog_id' => 'catalog-message',
        'feed_token' => str_repeat('m', 64),
    ]);
    $channels = Mockery::mock(ChannelManager::class);
    $channels->shouldReceive('sendMessage')->once()->andReturn([
        'ok' => true,
        'status' => 'sent',
        'provider_message_id' => 'wamid.product.1',
        'response' => ['messages' => [['id' => 'wamid.product.1']]],
    ]);
    $service = new CatalogMessageService($channels);

    $first = $service->sendProduct($context['conversation'], $product->variants->first()->id);
    $second = $service->sendProduct($context['conversation'], $product->variants->first()->id);

    expect($first->is($second))->toBeTrue()
        ->and($first->provider_message_id)->toBe('wamid.product.1')
        ->and(Message::query()->where('direction', 'outbound')->count())->toBe(1)
        ->and(CommerceMessageAttempt::query()->count())->toBe(1);
});

it('reports the customer service window and catalog readiness to the inbox drawer', function (): void {
    Permission::findOrCreate('commerce.view', 'web');
    $context = commerceContext();
    $context['user']->givePermissionTo('commerce.view');
    $context['conversation']->update(['session_expires_at' => null]);
    commerceProduct($context['workspace']->id);
    $catalog = Catalog::query()->create([
        'workspace_id' => $context['workspace']->id,
        'channel_account_id' => $context['channel']->id,
        'meta_catalog_id' => 'catalog-readiness',
        'feed_token' => str_repeat('r', 64),
        'sync_mode' => 'feed',
    ]);

    $this->actingAs($context['user'])
        ->getJson(route('user.commerce.conversations.products', $context['conversation']))
        ->assertSuccessful()
        ->assertJsonPath('session_active', false)
        ->assertJsonPath('catalog.connected', true)
        ->assertJsonPath('catalog.ready', false)
        ->assertJsonPath('catalog.item_count', 0);

    $catalog->update([
        'last_sync_status' => 'completed',
        'last_successful_at' => now(),
        'last_item_count' => 2,
    ]);

    $this->getJson(route('user.commerce.conversations.products', $context['conversation']))
        ->assertSuccessful()
        ->assertJsonPath('catalog.ready', true)
        ->assertJsonPath('catalog.item_count', 2);
});

it('requires a buyer reply before sending interactive catalog products', function (): void {
    $context = commerceContext();
    $context['conversation']->update(['session_expires_at' => null]);
    $product = commerceProduct($context['workspace']->id);
    Catalog::query()->create([
        'workspace_id' => $context['workspace']->id,
        'channel_account_id' => $context['channel']->id,
        'meta_catalog_id' => 'catalog-expired-session',
        'feed_token' => str_repeat('e', 64),
    ]);
    $channels = Mockery::mock(ChannelManager::class);
    $channels->shouldNotReceive('sendMessage');

    (new CatalogMessageService($channels))->sendProduct(
        $context['conversation']->fresh(['channelAccount', 'contact']),
        $product->variants->first()->id,
    );
})->throws(ValidationException::class, 'wait for the buyer to reply');

it('creates one immutable order for duplicate WhatsApp cart webhooks', function (): void {
    $context = commerceContext();
    $product = commerceProduct($context['workspace']->id);
    Catalog::query()->create(['workspace_id' => $context['workspace']->id, 'channel_account_id' => $context['channel']->id, 'meta_catalog_id' => 'catalog-1', 'feed_token' => str_repeat('b', 64)]);
    $message = ['id' => 'wamid-order-1', 'type' => 'order', 'order' => ['catalog_id' => 'catalog-1', 'product_items' => [['product_retailer_id' => 'meta-jkt-blk-m', 'quantity' => 2, 'item_price' => '49.95', 'currency' => 'USD']]]];

    $first = app(OrderIntakeService::class)->intake($context['channel'], $context['contact'], $context['conversation'], $message);
    $second = app(OrderIntakeService::class)->intake($context['channel'], $context['contact'], $context['conversation'], $message);

    expect($first->is($second))->toBeTrue()
        ->and(Order::query()->count())->toBe(1)
        ->and($first->items->first()->product_name)->toBe($product->name)
        ->and((float) $first->subtotal)->toBe(99.90);
});

it('ignores WhatsApp order messages that contain no known catalog items', function (): void {
    $context = commerceContext();
    $message = ['id' => 'wamid-order-junk', 'type' => 'order', 'order' => ['product_items' => [['product_retailer_id' => 'unknown-sku', 'quantity' => 1, 'item_price' => '3000000', 'currency' => 'USD']]]];

    $order = app(OrderIntakeService::class)->intake($context['channel'], $context['contact'], $context['conversation'], $message);

    expect($order)->toBeNull()->and(Order::query()->count())->toBe(0);
});

it('deducts inventory once when paid and restores it once on cancellation', function (): void {
    $context = commerceContext();
    $variant = commerceProduct($context['workspace']->id)->variants->first();
    $message = ['id' => 'wamid-order-2', 'type' => 'order', 'order' => ['catalog_id' => 'catalog-1', 'product_items' => [['product_retailer_id' => $variant->meta_retailer_id, 'quantity' => 2, 'item_price' => '49.95', 'currency' => 'USD']]]];
    $order = app(OrderIntakeService::class)->intake($context['channel'], $context['contact'], $context['conversation'], $message);
    $workflow = app(OrderWorkflowService::class);

    $workflow->quote($order, ['shipping_address' => ['name' => 'Buyer', 'phone' => '+14155552671', 'line1' => '1 Main Street', 'city' => 'Boston', 'country' => 'US'], 'shipping_amount' => 0]);
    $paid = $workflow->transition($order->fresh(), 'paid');
    $cancelled = $workflow->transition($paid, 'cancelled');

    expect($variant->fresh()->stock_quantity)->toBe(5)
        ->and($cancelled->inventory_adjusted_at)->not->toBeNull()
        ->and($cancelled->inventory_restored_at)->not->toBeNull()
        ->and(InventoryMovement::query()->whereIn('reason', ['order_paid', 'order_cancelled'])->count())->toBe(2);
});

it('requests details when a native catalog order cannot reserve stock', function (): void {
    $context = commerceContext();
    $variant = commerceProduct($context['workspace']->id)->variants->first();
    $message = ['id' => 'wamid-order-3', 'type' => 'order', 'order' => ['product_items' => [['product_retailer_id' => $variant->meta_retailer_id, 'quantity' => 10, 'item_price' => '49.95', 'currency' => 'USD']]]];
    $order = app(OrderIntakeService::class)->intake($context['channel'], $context['contact'], $context['conversation'], $message);
    expect($order->status)->toBe('needs_details')->and($order->reservations()->count())->toBe(0);
    expect(collect($order->issues)->contains(fn (string $issue): bool => str_contains($issue, '(JKT-BLK-M): need 10, only 5 available.')))->toBeTrue();
});

it('lists every short variant when an order cannot reserve stock', function (): void {
    $context = commerceContext();
    $product = commerceProduct($context['workspace']->id);
    $first = $product->variants->first();
    $second = $first->replicate()->fill(['sku' => 'JKT-BLK-L', 'meta_retailer_id' => 'jkt-blk-l', 'size' => 'L', 'stock_quantity' => 1]);
    $second->save();
    $message = ['id' => 'wamid-order-short-2', 'type' => 'order', 'order' => ['product_items' => [
        ['product_retailer_id' => $first->meta_retailer_id, 'quantity' => 9, 'item_price' => '49.95', 'currency' => 'USD'],
        ['product_retailer_id' => $second->meta_retailer_id, 'quantity' => 3, 'item_price' => '49.95', 'currency' => 'USD'],
    ]]];
    $order = app(OrderIntakeService::class)->intake($context['channel'], $context['contact'], $context['conversation'], $message);

    $issues = implode("\n", $order->issues);
    expect($order->status)->toBe('needs_details')
        ->and($issues)->toContain('(JKT-BLK-M): need 9, only 5 available.')
        ->and($issues)->toContain('(JKT-BLK-L): need 3, only 1 available.')
        ->and($issues)->toContain(' – L');
    expect($order->reservations()->count())->toBe(0);
});

it('calculates garment single-piece vs wholesale bulk shipping and costs accurately', function (): void {
    $pricingService = app(GarmentPricingService::class);
    $product = new Product([
        'name' => '180 GSM Combed Cotton T-Shirt',
        'single_piece_price' => 9.00,
        'wholesale_price' => 6.50,
        'default_unit_weight_kg' => 0.030,
        'fabric_gsm' => '180 GSM',
        'material' => '100% Combed Cotton',
    ]);

    // 1 single piece calculation: $9.00 piece + 1 kg min shipping ($50) = $59 total ($59/pc)
    $singleCalculation = $pricingService->calculateCost(
        product: $product,
        quantity: 1,
        unitPrice: 9.00,
        unitWeightKg: 0.030,
        baseShippingRatePerKg: 50.00,
        minShippingKg: 1.0
    );

    expect($singleCalculation['total_quantity'])->toBe(1)
        ->and($singleCalculation['unit_price'])->toBe(9.00)
        ->and($singleCalculation['garment_subtotal'])->toBe(9.00)
        ->and($singleCalculation['total_weight_kg'])->toBe(0.03)
        ->and($singleCalculation['chargeable_weight_kg'])->toBe(1.0)
        ->and($singleCalculation['shipping_cost'])->toBe(50.00)
        ->and($singleCalculation['total_landed_cost'])->toBe(59.00)
        ->and($singleCalculation['effective_price_per_unit'])->toBe(59.00)
        ->and($singleCalculation['is_wholesale'])->toBeFalse();

    // 100 pieces wholesale calculation: 100 * $6.50 = $650 + 3 kg shipping (3 * $50 = $150) = $800 total ($8.00/pc)
    $bulkCalculation = $pricingService->calculateCost(
        product: $product,
        quantity: 100,
        unitWeightKg: 0.030,
        baseShippingRatePerKg: 50.00,
        minShippingKg: 1.0
    );

    expect($bulkCalculation['total_quantity'])->toBe(100)
        ->and($bulkCalculation['unit_price'])->toBe(6.50)
        ->and($bulkCalculation['garment_subtotal'])->toBe(650.00)
        ->and($bulkCalculation['total_weight_kg'])->toBe(3.0)
        ->and($bulkCalculation['chargeable_weight_kg'])->toBe(3.0)
        ->and($bulkCalculation['shipping_cost'])->toBe(150.00)
        ->and($bulkCalculation['total_landed_cost'])->toBe(800.00)
        ->and($bulkCalculation['effective_price_per_unit'])->toBe(8.00)
        ->and($bulkCalculation['is_wholesale'])->toBeTrue()
        ->and($bulkCalculation['savings_per_unit'])->toBe(51.00);
});

it('syncs garment color swatches and resolves two-price model correctly', function (): void {
    $context = commerceContext();
    $product = commerceProduct($context['workspace']->id);
    $product->update([
        'single_piece_price' => 9.00,
        'wholesale_price' => 6.50,
    ]);
    $service = app(ProductService::class);

    // Sync colors
    $service->syncColors($product, [
        ['name' => 'Royal Blue', 'hex_code' => '#1E3A8A', 'color_family' => 'Blue'],
        ['name' => 'Jet Black', 'hex_code' => '#111827', 'color_family' => 'Black'],
        ['name' => '', 'hex_code' => '#10B981', 'color_family' => 'Green'], // unknown name, fallback to hex/family
    ]);

    expect($product->fresh()->colors()->count())->toBe(3)
        ->and($product->colors()->where('hex_code', '#1E3A8A')->first()->display_name)->toBe('Royal Blue')
        ->and($product->colors()->where('hex_code', '#10B981')->first()->display_name)->toBe('Green (#10B981)')
        ->and($product->fresh()->resolveUnitPrice(1, 'single'))->toBe(9.00)
        ->and($product->fresh()->resolveUnitPrice(100, 'wholesale'))->toBe(6.50);
});

it('provides reusable variant size presets CRUD and allows applying same sizes across multiple products', function (): void {
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    $context = commerceContext();
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);
    $this->actingAs($context['user']);

    // 1. Create a reusable variant option (e.g. Large / L)
    $this->post(route('user.commerce.variants.store'), [
        'name' => 'Large',
        'sku_suffix' => 'L',
        'price_delta' => 0.00,
        'is_active' => true,
    ])->assertRedirect();

    $preset = VariantPreset::query()->where('workspace_id', $context['workspace']->id)->where('name', 'Large')->firstOrFail();
    expect($preset->sku_suffix)->toBe('L')
        ->and((float) $preset->price_delta)->toBe(0.00);

    // 2. View variant options index page
    $this->get(route('user.commerce.variants.index'))
        ->assertOk()
        ->assertSee('Variant options')
        ->assertSee('Reusable variant options')
        ->assertSee(route('user.commerce.variants.update', '__PRESET__'), false)
        ->assertDontSee('/user/commerce/variants/', false)
        ->assertSee('Large')
        ->assertSee('L');

    // 3. Update the option via JSON inline update
    $this->putJson(route('user.commerce.variants.update', $preset), [
        'name' => 'Large (L)',
        'sku_suffix' => 'L',
        'price_delta' => 2.50,
        'is_active' => true,
    ])->assertSuccessful()->assertJsonPath('ok', true);

    expect($preset->fresh()->name)->toBe('Large (L)')
        ->and((float) $preset->fresh()->price_delta)->toBe(2.50);

    // 4. Apply size L to Product 1 via Step 2
    $product1 = commerceProduct($context['workspace']->id);
    $this->put(route('user.commerce.products.options.update', $product1), [
        'sizes' => ['L', 'XL'],
        'colors' => [
            ['name' => '', 'hex_code' => '#1E3A8A'],
            ['name' => '', 'hex_code' => '#111827'],
        ],
    ])->assertRedirect(route('user.commerce.products.edit', ['product' => $product1, 'step' => 4]));

    $p1Options = $product1->fresh()->options()->where('code', 'size')->first();
    expect($p1Options->values->pluck('value')->all())->toBe(['L', 'XL']);

    // 5. Delete option
    $this->delete(route('user.commerce.variants.destroy', $preset))->assertRedirect();
    $this->assertDatabaseMissing('commerce_variant_presets', ['id' => $preset->id]);
});

it('supports color-dedicated multi-image galleries and connects them to swatches and public storefront', function (): void {
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    $context = commerceContext();
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);
    $this->actingAs($context['user']);

    $product = commerceProduct($context['workspace']->id);
    $media1 = commerceMedia($context['user'], 'Royal Blue Front');
    $media2 = commerceMedia($context['user'], 'Royal Blue Back');
    $media3 = commerceMedia($context['user'], 'Jet Black Front');
    $media4 = commerceMedia($context['user'], 'Jet Black Texture');

    // Create 2 colors via step 2
    $service = app(ProductService::class);
    $service->syncColors($product, [
        ['name' => 'Royal Blue', 'hex_code' => '#1E3A8A', 'color_family' => 'Blue'],
        ['name' => 'Jet Black', 'hex_code' => '#111827', 'color_family' => 'Black'],
    ]);

    $blueColor = $product->colors()->where('name', 'Royal Blue')->firstOrFail();
    $blackColor = $product->colors()->where('name', 'Jet Black')->firstOrFail();

    // Submit Step 3 Gallery with 2 photos for Blue, 2 photos for Black
    $response = $this->put(route('user.commerce.products.gallery.update', $product), [
        'next_step' => 4,
        'media' => [
            ['id' => $media1->id, 'color_id' => $blueColor->id, 'alt_text' => 'Royal Blue Front', 'is_primary' => true],
            ['id' => $media2->id, 'color_id' => $blueColor->id, 'alt_text' => 'Royal Blue Back', 'is_primary' => false],
            ['id' => $media3->id, 'color_id' => $blackColor->id, 'alt_text' => 'Jet Black Front', 'is_primary' => false],
            ['id' => $media4->id, 'color_id' => $blackColor->id, 'alt_text' => 'Jet Black Texture', 'is_primary' => false],
        ],
        'colors' => [
            ['id' => $blueColor->id, 'swatch_media_id' => $media1->id],
            ['id' => $blackColor->id, 'swatch_media_id' => $media3->id],
        ],
    ]);

    $response->assertRedirect(route('user.commerce.products.edit', ['product' => $product, 'step' => 4]));

    // Check Blue Color Gallery
    $blueGallery = $blueColor->fresh()->gallery;
    expect($blueGallery->count())->toBe(2)
        ->and($blueGallery->pluck('media_id')->all())->toBe([$media1->id, $media2->id])
        ->and($blueColor->fresh()->swatch_media_id)->toBe($media1->id);

    // Check Black Color Gallery
    $blackGallery = $blackColor->fresh()->gallery;
    expect($blackGallery->count())->toBe(2)
        ->and($blackGallery->pluck('media_id')->all())->toBe([$media3->id, $media4->id])
        ->and($blackColor->fresh()->swatch_media_id)->toBe($media3->id);
});

function readyApiCatalog(array $context, string $token = 'catalog-access'): Catalog
{
    config([
        'app.url' => 'https://store.example.com',
        'app.asset_url' => 'https://store.example.com',
        'filesystems.disks.public.url' => 'https://store.example.com/storage',
    ]);
    URL::forceRootUrl('https://store.example.com');
    URL::forceScheme('https');
    $context['workspace']->update(['settings' => array_merge((array) $context['workspace']->settings, ['commerce' => ['currency' => 'USD']])]);
    $context['channel']->update(['credentials' => ['access_token' => 'secret-token']]);
    $product = commerceProduct($context['workspace']->id);
    $front = commerceMedia($context['user'], 'access-'.$token);
    app(ProductService::class)->updateGallery($product, [['id' => $front->id, 'alt_text' => 'Front', 'is_primary' => true]]);

    return Catalog::query()->create([
        'workspace_id' => $context['workspace']->id,
        'channel_account_id' => $context['channel']->id,
        'meta_catalog_id' => $token,
        'feed_token' => str_repeat('e', 64),
        'sync_mode' => 'api',
        'currency' => 'USD',
    ]);
}

it('surfaces catalog sync validation errors on the catalog page', function (): void {
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Unsupported get request. Object with ID does not exist']], 400)]);
    $context = commerceContext();
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);
    $catalog = readyApiCatalog($context);

    $this->actingAs($context['user'])
        ->post(route('user.commerce.catalog.sync', $catalog))
        ->assertRedirect()
        ->assertSessionHasErrors('catalog');

    $this->actingAs($context['user'])
        ->withSession(['errors' => session()->get('errors')])
        ->get(route('user.commerce.catalog'))
        ->assertOk()
        ->assertSeeText('Unsupported get request. Object with ID does not exist');
});

it('does not mark a catalog queued when the Meta access probe fails', function (): void {
    Queue::fake();
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Object does not exist']], 400)]);
    $context = commerceContext();
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);
    $catalog = readyApiCatalog($context);

    $this->actingAs($context['user'])->post(route('user.commerce.catalog.sync', $catalog));

    expect($catalog->fresh()->last_sync_status)->toBeNull();
    Queue::assertNothingPushed();
});

it('shows the Meta access check on the catalog page', function (): void {
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => 'catalog-access', 'name' => 'US Store'], 200)]);
    $context = commerceContext();
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);
    readyApiCatalog($context);

    $this->actingAs($context['user'])
        ->get(route('user.commerce.catalog'))
        ->assertOk()
        ->assertSeeText('Meta catalog access verified.')
        ->assertSeeText('Ready');
});

it('does not report a catalog as ready when the Meta access probe fails', function (): void {
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Object does not exist']], 400)]);
    $context = commerceContext();
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);
    readyApiCatalog($context);

    $this->actingAs($context['user'])
        ->get(route('user.commerce.catalog'))
        ->assertOk()
        ->assertSeeText('Object does not exist')
        ->assertDontSeeText('>Ready<', false);
});

it('verifies Meta access on demand and flashes the probe result', function (): void {
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => 'catalog-access', 'name' => 'US Store'], 200)]);
    $context = commerceContext();
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);
    $catalog = readyApiCatalog($context);

    $this->actingAs($context['user'])
        ->post(route('user.commerce.catalog.verify-access', $catalog))
        ->assertRedirect()
        ->assertSessionHas('success', 'Meta catalog access verified.');
});

it('busts the cached probe when access is verified on demand', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => 'catalog-access'], 200)]);
    $context = commerceContext();
    $catalog = readyApiCatalog($context);
    $diagnostics = app(CatalogDiagnosticsService::class);

    $diagnostics->probeCatalogAccess($catalog);
    $diagnostics->probeCatalogAccess($catalog);
    Http::assertSentCount(1);

    $diagnostics->probeCatalogAccess($catalog, true);
    Http::assertSentCount(2);
});

it('checks whether Facebook Page and Instagram shops use the catalog and shows the result', function (): void {
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    Http::fake([
        'graph.facebook.com/*/page-1/product_catalogs*' => Http::response(['data' => [['id' => 'catalog-access', 'name' => 'US Store']]]),
        'graph.facebook.com/*/ig-1/available_catalogs*' => Http::response(['data' => [['catalog_id' => 'other-catalog', 'catalog_name' => 'Old']]]),
    ]);
    $context = commerceContext();
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);
    $catalog = readyApiCatalog($context);

    foreach ([['messenger', 'page-1'], ['instagram', 'ig-1']] as [$provider, $accountId]) {
        ChannelAccount::query()->create(['workspace_id' => $context['workspace']->id, 'provider' => $provider, 'name' => ucfirst($provider), 'status' => 'connected', 'credentials' => ['access_token' => $provider.'-token'], 'provider_account_id' => $accountId]);
    }

    $this->actingAs($context['user'])
        ->post(route('user.commerce.catalog.verify-sales-channels', $catalog))
        ->assertRedirect()
        ->assertSessionHas('warning');

    $status = collect(app(CatalogDiagnosticsService::class)->salesChannelStatus($catalog))->keyBy('provider');

    expect($status['messenger']['passed'])->toBeTrue()
        ->and($status['instagram']['passed'])->toBeFalse()
        ->and($status['instagram']['message'])->toContain('other-catalog');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'page-1/product_catalogs') && $request->hasHeader('Authorization', 'Bearer messenger-token'));
});

it('warns when there is no Messenger or Instagram channel to check', function (): void {
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    Http::fake();
    $context = commerceContext();
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);
    $catalog = readyApiCatalog($context);

    $this->actingAs($context['user'])
        ->post(route('user.commerce.catalog.verify-sales-channels', $catalog))
        ->assertSessionHas('warning');

    Http::assertNothingSent();
});

it('continues reconciling remaining catalogs when one catalog is not ready', function (): void {
    Queue::fake();
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => 'catalog-access'], 200)]);
    $context = commerceContext();
    $ready = readyApiCatalog($context);
    $secondChannel = ChannelAccount::query()->create([
        'workspace_id' => $context['workspace']->id,
        'provider' => 'whatsapp',
        'name' => 'EU Sales',
        'status' => 'connected',
        'provider_account_id' => 'waba-2',
        'provider_phone_id' => 'phone-2',
        'provider_display_id' => '+14155550200',
    ]);
    $blocked = Catalog::query()->create([
        'workspace_id' => $context['workspace']->id,
        'channel_account_id' => $secondChannel->id,
        'meta_catalog_id' => null,
        'feed_token' => str_repeat('f', 64),
        'sync_mode' => 'api',
        'currency' => 'USD',
    ]);

    app()->call([new ReconcileMetaCatalogsJob, 'handle']);

    Queue::assertPushed(SyncMetaCatalogJob::class, 1);
    expect($blocked->fresh()->last_sync_status)->toBe('blocked')
        ->and($blocked->fresh()->last_error)->not->toBeNull()
        ->and($ready->fresh()->last_sync_status)->toBe('queued');
});

it('verifies catalog access through the WhatsApp Business Account when the direct read is unauthorized', function (): void {
    Http::fake([
        'graph.facebook.com/*/product_catalogs*' => Http::response(['data' => [['id' => 'catalog-access', 'name' => 'US Store']]], 200),
        'graph.facebook.com/*' => Http::response(['error' => ['message' => 'Unsupported get request.', 'code' => 100]], 400),
    ]);
    $context = commerceContext();
    $catalog = readyApiCatalog($context);

    $access = app(CatalogDiagnosticsService::class)->probeCatalogAccess($catalog);

    expect($access['passed'])->toBeTrue()
        ->and($access['message'])->toContain('WhatsApp Business Account');
});

it('reports the linked catalog id when it differs from the configured catalog', function (): void {
    Http::fake([
        'graph.facebook.com/*/product_catalogs*' => Http::response(['data' => [['id' => 'other-catalog', 'name' => 'EU Store']]], 200),
        'graph.facebook.com/*' => Http::response(['error' => ['message' => 'Unsupported get request.', 'code' => 100]], 400),
    ]);
    $context = commerceContext();
    $catalog = readyApiCatalog($context);

    $access = app(CatalogDiagnosticsService::class)->probeCatalogAccess($catalog);

    expect($access['passed'])->toBeFalse()
        ->and($access['message'])->toContain('other-catalog');
});

it('reports when no catalog is linked to the WhatsApp Business Account', function (): void {
    Http::fake([
        'graph.facebook.com/*/product_catalogs*' => Http::response(['data' => []], 200),
        'graph.facebook.com/*' => Http::response(['error' => ['message' => 'Unsupported get request.', 'code' => 100]], 400),
    ]);
    $context = commerceContext();
    $catalog = readyApiCatalog($context);

    $access = app(CatalogDiagnosticsService::class)->probeCatalogAccess($catalog);

    expect($access['passed'])->toBeFalse()
        ->and($access['message'])->toContain('No catalog is linked');
});

it('explains coexistence accounts when meta rejects the WABA catalog edge for SMB business type', function (): void {
    Http::fake([
        'graph.facebook.com/*/product_catalogs*' => Http::response(['error' => ['message' => '(#10) This operation can not be performed on SMB business type', 'code' => 10]], 400),
        'graph.facebook.com/*' => Http::response(['error' => ['message' => 'Unsupported get request.', 'code' => 100]], 400),
    ]);
    $context = commerceContext();
    $catalog = readyApiCatalog($context);

    $access = app(CatalogDiagnosticsService::class)->probeCatalogAccess($catalog);

    expect($access['passed'])->toBeFalse()
        ->and($access['message'])->toContain('WhatsApp Business App')
        ->and($access['message'])->toContain('catalog_management');
});

it('offers catalog upload for published products and queues only the selected product', function (): void {
    Queue::fake();
    Http::fake([
        'graph.facebook.com/*/batch' => Http::response(['handles' => ['selected-handle']]),
        'graph.facebook.com/*' => Http::response(['id' => 'catalog-access']),
    ]);
    $context = commerceContext();
    $catalog = readyApiCatalog($context);
    $product = Product::query()->where('workspace_id', $context['workspace']->id)->firstOrFail();
    commerceProduct($context['workspace']->id);
    foreach (['commerce.view', 'commerce.manage'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);
    $this->actingAs($context['user'])
        ->get(route('user.commerce.products.index'))
        ->assertSuccessful()
        ->assertSeeText('Send to Meta catalog');
    $this->get(route('user.commerce.products.edit', $product))->assertSuccessful()->assertSeeText('Send to Meta catalog');
    $this->post(route('user.commerce.products.catalog.sync', $product), ['catalog_id' => $catalog->id])
        ->assertSessionHasNoErrors()
        ->assertRedirect();
    $run = $catalog->syncRuns()->latest('id')->firstOrFail();
    expect($run->total_items)->toBe(1)->and($run->summary['product_id'])->toBe($product->id);
    Queue::assertPushed(SyncMetaCatalogJob::class, fn ($job): bool => $job->runId === $run->id);
    app(CatalogSyncService::class)->run($run);
    Http::assertSent(fn ($request): bool => data_get($request->data(), 'requests.0.retailer_id') === $product->variants()->first()->meta_retailer_id);
    expect(collect(Http::recorded())->filter(fn ($pair): bool => str_ends_with($pair[0]->url(), '/batch')))->toHaveCount(1);
});

it('upserts existing local products with complete supported variant details and confirms batch results', function (): void {
    Queue::fake();
    config(['storefront.url' => 'https://shop.test']);
    Http::fake([
        'graph.facebook.com/*/batch' => Http::response(['handles' => ['handle-1']], 200),
        'graph.facebook.com/*/check_batch_request_status*' => Http::response(['data' => [['handle' => 'handle-1', 'status' => 'finished', 'errors_total_count' => 0]]], 200),
        'graph.facebook.com/*' => Http::response(['id' => 'catalog-access'], 200),
    ]);
    $context = commerceContext();
    $catalog = readyApiCatalog($context);
    $product = commerceProduct($context['workspace']->id);
    $product->update(['primary_media_id' => commerceMedia($context['user'], 'bulk-image')->id, 'gender' => 'Unisex (Boys & Girls)']);
    commerceProduct($context['workspace']->id)->update(['status' => 'draft']);
    $sync = app(CatalogSyncService::class);
    $run = $sync->queue($catalog);
    $sync->run($run);
    expect($run->fresh()->status)->toBe('running')->and($catalog->itemSyncs()->where('status', 'processing')->count())->toBe(2);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/batch')
        && $request['allow_upsert'] === true
        && data_get($request->data(), 'requests.0.method') === 'UPDATE'
        && data_get($request->data(), 'requests.0.data.name') === 'Performance Jacket - M / Black / Polyester'
        && data_get($request->data(), 'requests.0.data.description') === 'Water-resistant garment'
        && data_get($request->data(), 'requests.0.data.price') === 4995
        && data_get($request->data(), 'requests.0.data.currency') === 'USD'
        && data_get($request->data(), 'requests.0.data.brand') === 'Dhaka Apparel'
        && data_get($request->data(), 'requests.0.data.color') === 'Black'
        && data_get($request->data(), 'requests.0.data.size') === 'M'
        && data_get($request->data(), 'requests.0.data.material') === 'Polyester'
        && data_get($request->data(), 'requests.0.data.gender') === 'unisex'
        && data_get($request->data(), 'requests.0.data.age_group') === 'adult'
        && filled(data_get($request->data(), 'requests.0.data.retailer_product_group_id'))
        && str_starts_with(data_get($request->data(), 'requests.0.data.image_url'), 'https://')
        && str_starts_with(data_get($request->data(), 'requests.0.data.url'), 'https://'));
    $sync->run($run->fresh());
    expect($run->fresh()->status)->toBe('completed')->and($catalog->fresh()->last_item_count)->toBe(2);
    $sync->run($run->fresh());
    expect(collect(Http::recorded())->filter(fn ($pair): bool => str_ends_with($pair[0]->url(), '/batch')))->toHaveCount(1);
});

it('checks a pending batch without resubmitting and surfaces provider item errors', function (): void {
    Queue::fake();
    Http::fake([
        'graph.facebook.com/*/batch' => Http::response(['handles' => ['handle-1']], 200),
        'graph.facebook.com/*/check_batch_request_status*' => Http::sequence()
            ->push(['data' => [['status' => 'in progress']]])
            ->push(['data' => [['status' => 'finished', 'errors_total_count' => 1, 'errors' => [['message' => 'Invalid product image']]]]]),
        'graph.facebook.com/*' => Http::response(['id' => 'catalog-access']),
    ]);
    $context = commerceContext();
    $catalog = readyApiCatalog($context);
    $sync = app(CatalogSyncService::class);
    $run = $sync->queue($catalog);
    $sync->run($run);
    $sync->run($run->fresh());
    expect(fn () => $sync->run($run->fresh()))->toThrow(RuntimeException::class, 'failed items');
    expect($run->fresh()->failed_items)->toBe(1)->and($catalog->fresh()->last_successful_at)->toBeNull();
    expect($catalog->itemSyncs()->first()->last_error)->toContain('Invalid product image');
    expect(collect(Http::recorded())->filter(fn ($pair): bool => str_ends_with($pair[0]->url(), '/batch')))->toHaveCount(1);
});

it('rejects product uploads to another workspace', function (): void {
    Queue::fake();
    $context = commerceContext();
    $catalog = readyApiCatalog(commerceContext());
    $product = commerceProduct($context['workspace']->id);
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    $context['user']->givePermissionTo(['commerce.view', 'commerce.manage']);
    $this->actingAs($context['user'])->post(route('user.commerce.products.catalog.sync', $product), ['catalog_id' => $catalog->id])->assertNotFound();
    Queue::assertNothingPushed();
});

it('requires publishing before a product catalog upload', function (): void {
    Queue::fake();
    $context = commerceContext();
    $catalog = readyApiCatalog($context);
    $product = Product::query()->where('workspace_id', $context['workspace']->id)->firstOrFail();
    $product->update(['status' => 'draft']);
    expect(fn () => app(CatalogSyncService::class)->queue($catalog, $product))->toThrow(ValidationException::class);
    Queue::assertNothingPushed();
});

it('uploads changed prices and recreates items when the configured Meta catalog changes', function (): void {
    Queue::fake();
    Http::fake([
        'graph.facebook.com/*/batch' => Http::response(['handles' => ['handle-1']]),
        'graph.facebook.com/*/check_batch_request_status*' => Http::response(['data' => [['status' => 'finished', 'errors_total_count' => 0]]]),
        'graph.facebook.com/*' => Http::response(['id' => 'catalog-access']),
    ]);
    $context = commerceContext();
    $catalog = readyApiCatalog($context);
    $sync = app(CatalogSyncService::class);
    $run = $sync->queue($catalog);
    $sync->run($run);
    $sync->run($run->fresh());
    $catalog->itemSyncs()->first()->variant->update(['price' => 60]);
    $run = $sync->queue($catalog);
    $sync->run($run);
    $sync->run($run->fresh());
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/batch') && data_get($request->data(), 'requests.0.data.price') === 6000);
    $catalog->update(['meta_catalog_id' => 'catalog-new']);
    $run = $sync->queue($catalog);
    $sync->run($run);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/catalog-new/batch') && $request['allow_upsert'] === true);
    expect($catalog->fresh()->last_item_count)->toBe(0);
    $sync->run($run->fresh());
    expect($catalog->fresh()->last_item_count)->toBe(1);
});

it('releases the catalog job while Meta is processing without reporting success', function (): void {
    Queue::fake();
    Http::fake([
        'graph.facebook.com/*/batch' => Http::response(['handles' => ['handle-1']]),
        'graph.facebook.com/*' => Http::response(['id' => 'catalog-access']),
    ]);
    $context = commerceContext();
    $catalog = readyApiCatalog($context);
    $run = app(CatalogSyncService::class)->queue($catalog);
    $job = (new SyncMetaCatalogJob($run->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);
    $job->assertReleased(delay: 30)->assertNotFailed();
    expect($run->fresh()->status)->toBe('running')->and($catalog->fresh()->last_successful_at)->toBeNull();
});

it('sends many catalog items in one batch and checks their shared handle once', function (): void {
    Queue::fake();
    Http::fake([
        'graph.facebook.com/*/batch' => Http::response(['handles' => ['shared-handle']]),
        'graph.facebook.com/*/check_batch_request_status*' => Http::response(['data' => [['status' => 'finished', 'errors_total_count' => 0]]]),
        'graph.facebook.com/*' => Http::response(['id' => 'catalog-access']),
    ]);
    $context = commerceContext();
    $catalog = readyApiCatalog($context);
    $run = app(CatalogSyncService::class)->queue($catalog);
    foreach (range(1, 4) as $ignored) {
        commerceProduct($context['workspace']->id);
    }
    app(CatalogSyncService::class)->run($run);
    app(CatalogSyncService::class)->run($run->fresh());

    $urls = collect(Http::recorded())->map(fn ($pair): string => $pair[0]->url());
    expect($run->fresh()->status)->toBe('completed')
        ->and($run->fresh()->successful_items)->toBe(5)
        ->and($urls->filter(fn (string $url): bool => str_ends_with($url, '/batch')))->toHaveCount(1)
        ->and($urls->filter(fn (string $url): bool => str_contains($url, 'check_batch_request_status')))->toHaveCount(1);
});

it('fails the catalog run when Meta ends the batch without finishing it', function (string $status): void {
    Queue::fake();
    Http::fake([
        'graph.facebook.com/*/batch' => Http::response(['handles' => ['handle-1']]),
        'graph.facebook.com/*/check_batch_request_status*' => Http::response(['data' => [['status' => $status, 'errors' => [['message' => 'Batch stopped by Meta']]]]]),
        'graph.facebook.com/*' => Http::response(['id' => 'catalog-access']),
    ]);
    $catalog = readyApiCatalog(commerceContext());
    $sync = app(CatalogSyncService::class);
    $run = $sync->queue($catalog);
    $sync->run($run);

    expect(fn () => $sync->run($run->fresh()))->toThrow(RuntimeException::class, 'Batch stopped by Meta');
    expect($run->fresh()->status)->toBe('failed');
})->with(['error', 'canceled']);

it('fails only the catalog item Meta names in a finished batch', function (): void {
    Queue::fake();
    $badId = null;
    Http::fake([
        'graph.facebook.com/*/batch' => Http::response(['handles' => ['handle-1']]),
        'graph.facebook.com/*/check_batch_request_status*' => function () use (&$badId) {
            return Http::response(['data' => [['status' => 'finished', 'errors_total_count' => 1, 'errors' => [['id' => $badId, 'message' => 'Invalid product image']]]]]);
        },
        'graph.facebook.com/*' => Http::response(['id' => 'catalog-access']),
    ]);
    $context = commerceContext();
    $catalog = readyApiCatalog($context);
    $sync = app(CatalogSyncService::class);
    $run = $sync->queue($catalog);
    $badId = commerceProduct($context['workspace']->id)->variants()->first()->meta_retailer_id;
    $sync->run($run);

    expect(fn () => $sync->run($run->fresh()))->toThrow(RuntimeException::class, 'Invalid product image');
    expect($catalog->itemSyncs()->where('status', 'synced')->count())->toBe(1)
        ->and($catalog->itemSyncs()->where('status', 'failed')->pluck('retailer_id')->all())->toBe([$badId]);
});

it('splits a refused catalog batch so one invalid item does not block the rest', function (): void {
    Queue::fake();
    $badId = null;
    Http::fake([
        'graph.facebook.com/*/batch' => function ($request) use (&$badId) {
            return collect($request['requests'])->contains('retailer_id', $badId)
                ? Http::response(['error' => ['code' => 100, 'message' => 'Invalid parameter']], 400)
                : Http::response(['handles' => ['handle-1']]);
        },
        'graph.facebook.com/*' => Http::response(['id' => 'catalog-access']),
    ]);
    $context = commerceContext();
    $catalog = readyApiCatalog($context);
    $sync = app(CatalogSyncService::class);
    $run = $sync->queue($catalog);
    $badId = commerceProduct($context['workspace']->id)->variants()->first()->meta_retailer_id;
    commerceProduct($context['workspace']->id);
    $sync->run($run);

    expect($run->fresh()->status)->toBe('running')
        ->and($catalog->itemSyncs()->where('status', 'processing')->count())->toBe(2)
        ->and($catalog->itemSyncs()->where('status', 'failed')->pluck('retailer_id')->all())->toBe([$badId]);
});

it('fails a catalog item Meta never finishes processing', function (): void {
    Queue::fake();
    Http::fake([
        'graph.facebook.com/*/batch' => Http::response(['handles' => ['handle-1']]),
        'graph.facebook.com/*/check_batch_request_status*' => Http::response(['data' => [['status' => 'started']]]),
        'graph.facebook.com/*' => Http::response(['id' => 'catalog-access']),
    ]);
    $catalog = readyApiCatalog(commerceContext());
    $sync = app(CatalogSyncService::class);
    $run = $sync->queue($catalog);
    $sync->run($run);
    $this->travel(29)->minutes();
    $sync->run($run->fresh());
    expect($run->fresh()->status)->toBe('running');
    $this->travel(2)->minutes();

    expect(fn () => $sync->run($run->fresh()))->toThrow(RuntimeException::class, 'did not finish processing');
});

it('waits longer instead of failing items when Meta throttles the catalog', function (): void {
    Queue::fake();
    Http::fake([
        'graph.facebook.com/*/batch' => Http::response(['error' => ['code' => 80014, 'message' => 'Too many calls']], 400),
        'graph.facebook.com/*' => Http::response(['id' => 'catalog-access']),
    ]);
    $catalog = readyApiCatalog(commerceContext());
    $run = app(CatalogSyncService::class)->queue($catalog);
    $job = (new SyncMetaCatalogJob($run->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertReleased(delay: 90)->assertNotFailed();
    expect($run->fresh()->status)->toBe('running')
        ->and($run->fresh()->failed_items)->toBe(0)
        ->and($catalog->itemSyncs()->where('status', 'failed')->count())->toBe(0);
});

it('does not reconcile a catalog that already has an active full sync', function (): void {
    Queue::fake();
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => 'catalog-access'])]);
    $catalog = readyApiCatalog(commerceContext());
    $run = app(CatalogSyncService::class)->queue($catalog);
    $run->update(['status' => 'running']);

    app()->call([new ReconcileMetaCatalogsJob, 'handle']);
    Queue::assertPushed(SyncMetaCatalogJob::class, 1);

    $this->travel(5)->hours();
    app()->call([new ReconcileMetaCatalogsJob, 'handle']);
    Queue::assertPushed(SyncMetaCatalogJob::class, 2);
});

it('reuses a waiting catalog run but not a running one', function (): void {
    Queue::fake();
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => 'catalog-access'])]);
    $catalog = readyApiCatalog(commerceContext());
    $sync = app(CatalogSyncService::class);
    $run = $sync->queue($catalog);

    expect($sync->queue($catalog)->id)->toBe($run->id);
    $run->update(['status' => 'running']);
    expect($sync->queue($catalog)->id)->not->toBe($run->id);
    Queue::assertPushed(SyncMetaCatalogJob::class, 2);
});

it('limits catalog sync retries by time instead of attempts', function (): void {
    $this->freezeTime();
    $job = new SyncMetaCatalogJob(1);

    expect($job->retryUntil()->getTimestamp())->toBe(now()->addHours(4)->getTimestamp())
        ->and(property_exists($job, 'tries'))->toBeFalse()
        ->and($job->maxExceptions)->toBe(4);
});

it('keeps Meta item IDs within the Meta limit and unique for long product SKUs', function (): void {
    $context = commerceContext();
    $product = commerceProduct($context['workspace']->id);
    $prefix = str_repeat('TRACKSUIT-COPY-', 7);
    $first = $product->variants()->firstOrFail();
    $first->update(['sku' => $prefix.'S-BLACK', 'meta_retailer_id' => ProductVariant::metaRetailerId($prefix.'S-BLACK')]);
    $first->replicate()->fill(['sku' => $prefix.'M-BLACK', 'meta_retailer_id' => ProductVariant::metaRetailerId($prefix.'M-BLACK')])->save();

    $copy = app(ProductService::class)->duplicate($product->fresh());
    $ids = ProductVariant::query()->whereIn('product_id', [$product->id, $copy->id])->pluck('meta_retailer_id');

    expect($ids)->toHaveCount(4)
        ->and($ids->unique())->toHaveCount(4)
        ->and($ids->every(fn (string $id): bool => strlen($id) <= 100))->toBeTrue()
        ->and($first->fresh()->sku)->toBe($prefix.'S-BLACK')
        ->and(ProductVariant::metaRetailerId('SHORT-SKU'))->toBe('SHORT-SKU')
        ->and(strlen(ProductVariant::metaRetailerId(str_repeat('A', 101))))->toBe(100);
});

it('can recover a stale catalog containing only out of stock published variants', function (): void {
    Queue::fake();
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => 'catalog-access'])]);
    $context = commerceContext();
    $catalog = readyApiCatalog($context);
    $catalog->update(['last_successful_at' => now()->subDays(10)]);
    $product = Product::query()->where('workspace_id', $context['workspace']->id)->firstOrFail();
    $product->variants()->update(['status' => 'out_of_stock', 'stock_quantity' => 0]);
    $run = app(CatalogSyncService::class)->queue($catalog, $product);
    expect($run->status)->toBe('queued')->and($run->total_items)->toBe(1);
});

it('rejects a product catalog upload without management permission', function (): void {
    Queue::fake();
    $context = commerceContext();
    $catalog = readyApiCatalog($context);
    $product = Product::query()->where('workspace_id', $context['workspace']->id)->firstOrFail();
    $this->mock(WorkspacePermissionResolver::class)
        ->shouldReceive('can')->andReturnUsing(fn ($user, $ability) => $ability !== 'commerce.catalog.manage');
    $this->actingAs($context['user'])
        ->withSession(['active_workspace_id' => $context['workspace']->id])
        ->post(route('user.commerce.products.catalog.sync', $product), ['catalog_id' => $catalog->id])
        ->assertForbidden();
    Queue::assertNothingPushed();
});
