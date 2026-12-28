<?php

use App\Models\User;
use App\Modules\Commerce\Mail\LiveChatMail;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductColor;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\CartItem;
use App\Modules\Commerce\Storefront\Models\Coupon;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesOfferTemplate;
use App\Modules\Commerce\Storefront\Models\LiveSalesProposal;
use App\Modules\Commerce\Storefront\Models\LiveSalesQuickReply;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'storefront.platform_secret' => str_repeat('p', 40), 'cache.default' => 'array']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Queue::fake();
    Event::fake([LiveSalesChatEvent::class]);
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active']);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active']);
    foreach ([$this->store, $this->other] as $w) {
        StoreDomain::query()->create(['workspace_id' => $w->id, 'host' => $w->slug.'.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    }
    $this->headers = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost'];
    $product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Shirt', 'slug' => 'shirt', 'sku' => 'shirt', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 20]);
    $this->m = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $product->id, 'sku' => 'shirt-m', 'meta_retailer_id' => 'shirt-m', 'size' => 'M', 'price' => 20, 'stock_quantity' => 5, 'status' => 'active']);
    $this->l = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $product->id, 'sku' => 'shirt-l', 'meta_retailer_id' => 'shirt-l', 'size' => 'L', 'price' => 20, 'stock_quantity' => 5, 'status' => 'active']);
    Coupon::query()->create(['workspace_id' => $this->store->id, 'code' => 'SAVE10', 'type' => 'percentage', 'value' => 10, 'min_order' => 0, 'active' => true]);
    $this->visitor = StorefrontVisitor::query()->create(['workspace_id' => $this->store->id, 'visitor_key' => (string) Str::uuid(), 'first_seen_at' => now(), 'last_seen_at' => now()]);

    Schema::dropIfExists('users');
    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    (require database_path('migrations/2026_02_09_055051_create_permission_tables.php'))->up();
    (require app_path('Modules/Settings/Database/Migrations/2026_02_09_120000_create_settings_table.php'))->up();
    (require app_path('Modules/SystemNotifications/Database/Migrations/2026_03_29_000001_create_system_notifications_table.php'))->up();
    Storage::fake('local');
    Gate::before(fn ($user, $ability) => true);
    $this->agent = User::factory()->create();
    $this->store->update(['owner_id' => $this->agent->id]);
    WorkspaceMember::query()->create(['workspace_id' => $this->store->id, 'user_id' => $this->agent->id, 'role' => 'owner', 'is_active' => true]);
    $this->actingAs($this->agent);
    $this->owner = "/dashboard/commerce/visitors/{$this->visitor->id}";
    $this->shop = '/api/storefront/v1/live-sales';
    $this->product = $product;
});

afterEach(function (): void {
    DB::disconnect('sqlite');
});

/** A wholesale product sold in packs of one color: S × 2 and M × 3, at least 2 packs. */
function wholesaleTee(object $test): array
{
    $tee = Product::query()->create(['workspace_id' => $test->store->id, 'name' => 'Bulk Tee', 'slug' => 'bulk-tee', 'sku' => 'bulk-tee', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'wholesale', 'ws_enabled' => true, 'wholesale_price' => 10, 'ws_main_moq' => 10, 'ws_color_moq' => 1]);
    $color = ProductColor::query()->create(['workspace_id' => $test->store->id, 'product_id' => $tee->id, 'name' => 'Black', 'slug' => 'black']);
    foreach (['S', 'M'] as $size) {
        ProductVariant::query()->create(['workspace_id' => $test->store->id, 'product_id' => $tee->id, 'color_id' => $color->id, 'sku' => 'tee-'.$size, 'meta_retailer_id' => 'tee-'.$size, 'size' => $size, 'price' => 20, 'stock_quantity' => 12, 'status' => 'active']);
    }
    $tee->update(['ws_size_ratios' => [$color->id => ['S' => 2, 'M' => 3]]]);

    return [$tee, $color];
}

it('sends files both ways and streams them only inside that chat', function (): void {
    $sent = $this->post("{$this->owner}/chat", ['file' => UploadedFile::fake()->image('shirt.jpg'), 'body' => 'New color'], ['Accept' => 'application/json'])->assertCreated();
    expect($sent->json('message.kind'))->toBe('image')->and($sent->json('message.meta'))->not->toHaveKey('path');
    $photo = LiveSalesMessage::query()->sole();
    Storage::disk('local')->assertExists($photo->meta['path']);

    // The owner's thread links to the file; the shopper's names no private path.
    $this->get($this->getJson("{$this->owner}/chat")->json('thread.messages.0.file_url'))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $thread = $this->getJson("{$this->shop}/chat?visitor_key={$this->visitor->visitor_key}", $this->headers)->assertJsonPath('data.messages.0.meta.name', 'shirt.jpg')->assertJsonPath('data.messages.0.file_url', null);
    expect($thread->json('data.messages.0.meta'))->not->toHaveKey('path');
    $this->get("{$this->shop}/files/{$photo->id}?visitor_key={$this->visitor->visitor_key}", $this->headers)->assertOk();

    // A phone asks for part of a recording.
    $this->post("{$this->shop}/messages", ['visitor_key' => $this->visitor->visitor_key, 'file' => UploadedFile::fake()->create('voice.webm', 20, 'video/webm'), 'voice' => '1', 'seconds' => '7'], [...$this->headers, 'Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.kind', 'audio')->assertJsonPath('data.meta.seconds', 7)->assertJsonPath('data.meta.mime', 'audio/webm');

    // Another visitor, another store and an unknown type are refused.
    $stranger = StorefrontVisitor::query()->create(['workspace_id' => $this->store->id, 'visitor_key' => (string) Str::uuid(), 'first_seen_at' => now(), 'last_seen_at' => now()]);
    $this->get("{$this->shop}/files/{$photo->id}?visitor_key={$stranger->visitor_key}", $this->headers)->assertNotFound();
    $this->post("{$this->shop}/messages", ['visitor_key' => $stranger->visitor_key, 'file' => UploadedFile::fake()->image('a.jpg')], [...$this->headers, 'Accept' => 'application/json'])->assertUnprocessable();
    $this->post("{$this->owner}/chat", ['file' => UploadedFile::fake()->create('page.html', 1, 'text/html')], ['Accept' => 'application/json'])->assertJsonValidationErrors('file');
    $photo->chat->update(['workspace_id' => $this->other->id]);
    $this->get("/dashboard/commerce/live-chat/files/{$photo->id}")->assertNotFound();
});

it('limits how many files one shopper can send', function (): void {
    $this->postJson("{$this->owner}/chat", ['body' => 'Hello'])->assertCreated();
    foreach (range(1, 30) as $_) {
        app(RateLimiter::class)->hit('live-chat-files:'.$this->visitor->id, 3600);
    }
    $this->post("{$this->shop}/messages", ['visitor_key' => $this->visitor->visitor_key, 'file' => UploadedFile::fake()->image('a.jpg')], [...$this->headers, 'Accept' => 'application/json'])->assertStatus(429);
    $this->postJson("{$this->shop}/messages", ['visitor_key' => $this->visitor->visitor_key, 'body' => 'Still here'], $this->headers)->assertCreated();
});

it('sends product cards and lists retail and wholesale products to pick from', function (): void {
    [$tee, $color] = wholesaleTee($this);
    $found = collect($this->getJson('/dashboard/commerce/live-chat/products')->assertOk()->json('data'))->keyBy('id');
    expect($found[$this->product->id]['variants'])->toHaveCount(2)
        ->and($found[$this->product->id]['wholesale'])->toBeNull()
        ->and($found[$tee->id]['variants'])->toBe([])
        ->and($found[$tee->id]['wholesale']['colors'][0])->toMatchArray(['id' => $color->id, 'pieces' => 5, 'sizes' => 'S × 2, M × 3', 'available' => 4]);

    $this->postJson("/dashboard/commerce/live-chat/{$this->visitor->id}/products", ['product_ids' => [$tee->id, $this->product->id]])->assertCreated()->assertJsonPath('data.sent', 2);
    $this->getJson("{$this->shop}/chat?visitor_key={$this->visitor->visitor_key}", $this->headers)
        ->assertJsonPath('data.messages.0.kind', 'product')
        ->assertJsonPath('data.messages.0.meta.title', 'Bulk Tee')
        ->assertJsonPath('data.messages.0.meta.price', 'USD 10.00 per piece')
        ->assertJsonPath('data.messages.1.meta.price', 'USD 20.00');
    expect(LiveSalesMessage::query()->first()->meta['url'])->toEndWith('/products/bulk-tee');

    $tee->update(['status' => 'draft']);
    $this->postJson("/dashboard/commerce/live-chat/{$this->visitor->id}/products", ['product_ids' => [$tee->id]])->assertUnprocessable();
});

it('offers wholesale packs that replace only that product in the cart', function (): void {
    [$tee, $color] = wholesaleTee($this);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $cart = [...$this->headers, 'X-Cart-Token' => $token];
    $this->postJson('/api/storefront/v1/cart/items', ['variant_id' => $this->m->id, 'quantity' => 1], $cart)->assertOk();
    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => ['type' => 'standard_wholesale', 'product_id' => $tee->id, 'colors' => [['color_id' => $color->id, 'box_count' => 2]]]], [...$cart, 'Idempotency-Key' => (string) Str::uuid()])->assertOk();

    $line = fn (int $packs): array => ['product_id' => $tee->id, 'colors' => [['color_id' => $color->id, 'box_count' => $packs]]];
    $this->postJson("{$this->owner}/proposals/preview", ['kind' => 'cart', 'items' => [$line(1)]])->assertUnprocessable();
    $this->postJson("{$this->owner}/proposals", ['kind' => 'cart', 'items' => [$line(9)]])->assertUnprocessable();
    $offer = $this->postJson("{$this->owner}/proposals", ['kind' => 'cart', 'items' => [$line(3)]])->assertCreated()
        ->assertJsonPath('data.total', '150.00')
        ->assertJsonCount(1, 'data.items')
        ->assertJsonPath('data.items.0.packs', 3)
        ->assertJsonPath('data.items.0.quantity', 15)
        ->assertJsonPath('data.items.0.line_total', '150.00');

    // The retail shirt stays; the two packs become three.
    $this->postJson("{$this->shop}/proposals/{$offer->json('data.token')}/accept", [], $cart)->assertOk()->assertJsonPath('data.cart.total', '170.00');
    expect(CartItem::query()->sum('quantity'))->toEqual(16);
});

it('gives a timed discount that ends on its own and is logged with who gave it', function (): void {
    $items = [['variant_id' => $this->l->id, 'quantity' => 2]];
    $this->postJson("{$this->owner}/proposals/preview", ['kind' => 'cart', 'items' => $items, 'discount_type' => 'percentage', 'discount_value' => 15])->assertOk()->assertJsonPath('data.discount', '6.00');
    expect(Coupon::query()->count())->toBe(1);
    $this->postJson("{$this->owner}/proposals/preview", ['kind' => 'cart', 'items' => $items, 'discount_type' => 'percentage', 'discount_value' => 95])->assertJsonValidationErrors('discount_value');
    $this->postJson("{$this->owner}/proposals/preview", ['kind' => 'cart', 'items' => $items, 'discount_type' => 'fixed', 'discount_value' => 40])->assertJsonValidationErrors('discount_value');
    $this->postJson("{$this->owner}/proposals/preview", ['kind' => 'cart', 'items' => $items, 'discount_type' => 'fixed', 'discount_value' => 5, 'coupon_code' => 'SAVE10'])->assertJsonValidationErrors('coupon_code');

    $offer = $this->postJson("{$this->owner}/proposals", ['kind' => 'cart', 'items' => $items, 'discount_type' => 'percentage', 'discount_value' => 15, 'discount_minutes' => 30])->assertCreated()
        ->assertJsonPath('data.total', '34.00')->assertJsonPath('data.coupon_code', null)->assertJsonPath('data.discount_value', '15');
    expect(LiveSalesProposal::query()->sole())->agent_user_id->toBe($this->agent->id)->expires_at->diffInMinutes(now(), true)->toBeLessThan(31);

    $accepted = $this->postJson("{$this->shop}/proposals/{$offer->json('data.token')}/accept", [], $this->headers)->assertOk()->assertJsonPath('data.cart.discount', '6.00');
    $cart = [...$this->headers, 'X-Cart-Token' => $accepted->json('data.cart_token')];
    expect($accepted->json('data.cart.discount_ends_at'))->not->toBeNull();

    // More of the same product does not make the discount bigger.
    $this->postJson('/api/storefront/v1/cart/items', ['variant_id' => $this->l->id, 'quantity' => 3], $cart)->assertOk();
    $this->getJson('/api/storefront/v1/cart', $cart)->assertJsonPath('data.discount', '6.00')->assertJsonPath('data.total', '94.00');

    // After the timer the cart still opens, at the full price.
    $this->travel(31)->minutes();
    $this->getJson('/api/storefront/v1/cart', $cart)->assertOk()->assertJsonPath('data.discount', '0.00')->assertJsonPath('data.total', '100.00')->assertJsonPath('data.coupon_code', null);

    $this->get('/dashboard/commerce/live-chat/discounts')->assertOk()->assertSee($this->agent->name)->assertSee('15%')->assertSee('6.00');
    $this->get('/dashboard/commerce/live-chat/discounts?agent=999')->assertOk()->assertSee('No discounts given yet');
});

it('drops a fixed discount when most of the offer is taken out', function (): void {
    $offer = $this->postJson("{$this->owner}/proposals", ['kind' => 'cart', 'items' => [['variant_id' => $this->l->id, 'quantity' => 4]], 'discount_type' => 'fixed', 'discount_value' => 30, 'discount_minutes' => 60])->assertCreated()->assertJsonPath('data.total', '50.00');
    $accepted = $this->postJson("{$this->shop}/proposals/{$offer->json('data.token')}/accept", [], $this->headers)->assertOk();
    $cart = [...$this->headers, 'X-Cart-Token' => $accepted->json('data.cart_token')];
    $item = $accepted->json('data.cart.items.0.id');

    $this->patchJson("/api/storefront/v1/cart/items/{$item}", ['quantity' => 3], $cart)->assertOk()->assertJsonPath('data.total', '30.00');
    $this->patchJson("/api/storefront/v1/cart/items/{$item}", ['quantity' => 2], $cart)->assertOk()->assertJsonPath('data.total', '40.00')->assertJsonPath('data.coupon_code', null);
});

it('emails the customer and keeps it out of their chat', function (): void {
    Mail::fake();
    $email = ['subject' => 'Your shirts', 'message' => 'They are back.', 'product_ids' => [$this->product->id]];
    $this->postJson("/dashboard/commerce/live-chat/{$this->visitor->id}/email", $email)->assertUnprocessable();

    $contact = Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Rahim', 'phone' => '+8801700000001', 'email' => 'rahim@example.com']);
    $this->visitor->update(['customer_id' => Customer::query()->create(['workspace_id' => $this->store->id, 'contact_id' => $contact->id, 'source' => 'admin'])->id]);
    $this->postJson("/dashboard/commerce/live-chat/{$this->visitor->id}/email", $email)->assertCreated();

    Mail::assertQueued(LiveChatMail::class, function (LiveChatMail $mail): bool {
        $mail->assertHasSubject('Your shirts');
        $mail->assertHasReplyTo($this->agent->email);
        $mail->assertSeeInHtml('They are back.');
        $mail->assertSeeInHtml('/products/shirt');

        return $mail->hasTo('rahim@example.com');
    });
    $this->getJson("{$this->owner}/chat")->assertJsonPath('thread.messages.0.kind', 'email')->assertJsonPath('thread.messages.0.meta.title', 'Your shirts');
    $this->getJson("{$this->shop}/chat?visitor_key={$this->visitor->visitor_key}", $this->headers)->assertJsonCount(0, 'data.messages')->assertJsonPath('data.unread', 0);
    Event::assertNotDispatched(LiveSalesChatEvent::class);
});

it('saves quick replies for the whole team, inside one store', function (): void {
    $id = $this->postJson('/dashboard/commerce/live-chat/quick-replies', ['title' => 'Delivery', 'body' => 'Delivery takes 3 days.'])->assertCreated()->json('data.id');
    $this->postJson('/dashboard/commerce/live-chat/quick-replies', ['title' => '', 'body' => ''])->assertJsonValidationErrors(['title', 'body']);
    $foreign = LiveSalesQuickReply::query()->create(['workspace_id' => $this->other->id, 'title' => 'Other', 'body' => 'Other']);
    $this->deleteJson("/dashboard/commerce/live-chat/quick-replies/{$foreign->id}")->assertNotFound();
    $this->deleteJson("/dashboard/commerce/live-chat/quick-replies/{$id}")->assertOk();
    expect(LiveSalesQuickReply::query()->pluck('id')->all())->toBe([$foreign->id]);
});

it('fills an offer template with the prices and time of the offer it is sent with', function (): void {
    $contact = Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Shay {total}', 'phone' => '+8801700000001']);
    $this->visitor->update(['customer_id' => Customer::query()->create(['workspace_id' => $this->store->id, 'contact_id' => $contact->id, 'source' => 'admin'])->id]);
    $offer = ['kind' => 'cart', 'items' => [['variant_id' => $this->l->id, 'quantity' => 4]], 'discount_type' => 'fixed', 'discount_value' => 7.5, 'discount_minutes' => 1440, 'note' => 'Hi {name}, {items}: {total} - {discount} = {new_total} for {time}. {store} {other}'];
    $text = 'Hi Shay {total}, 4 pieces of Shirt: $80 - $7.50 = $72.50 for 24 hours. One {other}';

    $this->postJson("{$this->owner}/proposals/preview", $offer)->assertOk()->assertJsonPath('data.note', $text)->assertJsonPath('data.total', '72.50');
    $this->postJson("{$this->owner}/proposals", $offer)->assertCreated()->assertJsonPath('data.note', $text)->assertJsonPath('data.total', '72.50');
    expect(LiveSalesProposal::query()->sole()->expires_at->diffInMinutes(now(), true))->toBeGreaterThan(1438)->toBeLessThan(1441);
});

it('says there and counts pieces for a guest with several products', function (): void {
    [$tee, $color] = wholesaleTee($this);
    $offer = ['kind' => 'cart', 'items' => [['variant_id' => $this->l->id, 'quantity' => 1], ['product_id' => $tee->id, 'colors' => [['color_id' => $color->id, 'box_count' => 2]]]], 'discount_type' => 'percentage', 'discount_value' => 10, 'discount_minutes' => 4320, 'note' => 'Hi {name}, {items}, {discount}, {time}'];
    $this->postJson("{$this->owner}/proposals/preview", $offer)->assertOk()->assertJsonPath('data.note', 'Hi there, 11 pieces, $12, 3 days');
});

it('does not send discount words without a discount, and leaves a plain note alone', function (): void {
    $offer = ['kind' => 'cart', 'items' => [['variant_id' => $this->l->id, 'quantity' => 1]], 'note' => 'Save {discount} on {total}'];
    $this->postJson("{$this->owner}/proposals/preview", $offer)->assertOk()->assertJsonPath('data.note', 'Save {discount} on $20');
    $this->postJson("{$this->owner}/proposals", $offer)->assertJsonValidationErrors('discount_value');
    $this->postJson("{$this->owner}/proposals", [...$offer, 'note' => ' Just for you {x} '])->assertCreated()->assertJsonPath('data.note', 'Just for you {x}');
    $this->postJson("{$this->owner}/proposals", [...$offer, 'note' => null])->assertCreated()->assertJsonPath('data.note', null);
});

it('keeps offer templates for the whole team, inside one store', function (): void {
    $url = '/dashboard/commerce/live-chat/offer-templates';
    $id = $this->postJson($url, ['title' => 'Eid', 'body' => 'Save {discount}'])->assertCreated()->json('data.id');
    $this->postJson($url, ['title' => '', 'body' => str_repeat('a', 1001)])->assertJsonValidationErrors(['title', 'body']);
    $this->putJson("{$url}/{$id}", ['title' => 'Eid sale', 'body' => 'Save {discount} now'])->assertOk()->assertJsonPath('data.title', 'Eid sale');
    $foreign = LiveSalesOfferTemplate::query()->create(['workspace_id' => $this->other->id, 'title' => 'Other', 'body' => 'Other']);
    $this->putJson("{$url}/{$foreign->id}", ['title' => 'Mine', 'body' => 'Mine'])->assertNotFound();
    $this->deleteJson("{$url}/{$foreign->id}")->assertNotFound();
    $this->deleteJson("{$url}/{$id}")->assertOk();
    expect(LiveSalesOfferTemplate::query()->sole()->title)->toBe('Other');
});

it('shows the offer templates button beside how to order in live chat', function (): void {
    $this->get('/dashboard/commerce/live-chat')->assertOk()->assertSeeInOrder(['How to order', 'Offer templates', 'How to pay with…']);
});
