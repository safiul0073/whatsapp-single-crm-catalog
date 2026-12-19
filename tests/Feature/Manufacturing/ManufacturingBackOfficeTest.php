<?php

use App\Http\Middleware\EnsureOnboardingComplete;
use App\Http\Middleware\EnsureTwoFactorAuthenticated;
use App\Models\User;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\StorefrontMenu;
use App\Modules\Commerce\Storefront\Models\StorefrontPage;
use App\Modules\Commerce\Storefront\Models\StorefrontSection;
use App\Modules\Commerce\Storefront\Services\CmsService;
use App\Modules\Manufacturing\Models\GalleryItem;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\Manufacturing\Models\Quotation;
use App\Modules\Manufacturing\Services\QuotationService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Media\Models\Media;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->owner);
    $this->withoutMiddleware([EnsureTwoFactorAuthenticated::class, EnsureOnboardingComplete::class]);
    $this->actingAs($this->owner)->put(route('user.manufacturing.settings.update'), [
        'enabled' => '1', 'inquiry_prefix' => 'MFG-', 'quotation_prefix' => 'QT-', 'default_margin_percent' => '25',
        'default_min_qty' => '100', 'quotation_valid_days' => '15', 'advance_percent' => '50', 'fabrics' => 'Cotton, Fleece', 'gsm_options' => '180, 220', 'sizes' => 'S, M, L',
        'customizations' => ['screen_print'],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $this->member = function (string $roleName): User {
        $user = User::factory()->create();
        $role = WorkspaceRole::query()->where('workspace_id', $this->workspace->id)->where('name', $roleName)->firstOrFail();
        $this->workspace->members()->syncWithoutDetaching([$user->id => ['workspace_role_id' => $role->id, 'status' => 'active']]);

        return $user;
    };
    $this->inquiry = fn (array $overrides = []): Inquiry => Inquiry::query()->create(array_merge([
        'workspace_id' => $this->workspace->id, 'number' => 'MFG-'.Str::random(5), 'submission_reference' => (string) Str::uuid(),
        'product_name' => 'Hoodie', 'fabric' => 'Fleece', 'gsm' => 320,
        'size_breakdown' => [['color' => 'Navy', 'size' => 'M', 'qty' => 120], ['color' => 'Navy', 'size' => 'L', 'qty' => 80]],
        'total_qty' => 200, 'currency' => 'USD', 'status' => 'submitted',
    ], $overrides));
});

it('turns on with preset roles and saves the builder options', function (): void {
    expect(WorkspaceRole::query()->where('workspace_id', $this->workspace->id)->whereIn('name', ['Merchandiser', 'Manufacturing Manager'])->count())->toBe(2);
    $settings = ManufacturingSetting::query()->where('workspace_id', $this->workspace->id)->sole();
    expect($settings->enabled)->toBeTrue()->and($settings->resolvedOptions()['gsm'])->toBe([180, 220])->and($settings->resolvedOptions()['sizes'])->toBe(['S', 'M', 'L']);
    $this->get(route('user.manufacturing.dashboard'))->assertOk()->assertSee(__('Manufacturing dashboard'));
    $this->get(route('user.manufacturing.settings.edit'))->assertOk();
});

it('shows merchandisers only their assigned inquiries', function (): void {
    $merch = ($this->member)('Merchandiser');
    $mine = ($this->inquiry)();
    $theirs = ($this->inquiry)();
    $this->put(route('user.manufacturing.inquiries.assign', $mine), ['assigned_to' => $merch->id])->assertRedirect();
    expect($mine->refresh()->assigned_to)->toBe($merch->id)->and($mine->status)->toBe('under_review');

    $this->actingAs($merch);
    $this->get(route('user.manufacturing.inquiries.index'))->assertOk()->assertSee($mine->number)->assertDontSee($theirs->number);
    $this->get(route('user.manufacturing.inquiries.show', $mine))->assertOk()->assertSee(__('Internal costing'));
    $this->get(route('user.manufacturing.inquiries.show', $theirs))->assertNotFound();
    $this->put(route('user.manufacturing.inquiries.assign', $mine), ['assigned_to' => null])->assertForbidden();
    $this->get(route('user.manufacturing.settings.edit'))->assertForbidden();
});

it('refuses to assign team members who cannot work on manufacturing', function (): void {
    $outsider = User::factory()->create();
    $inquiry = ($this->inquiry)();
    $this->from(route('user.manufacturing.inquiries.show', $inquiry))->put(route('user.manufacturing.inquiries.assign', $inquiry), ['assigned_to' => $outsider->id])->assertSessionHasErrors('assigned_to');
    expect($inquiry->refresh()->assigned_to)->toBeNull();
});

it('hides costing from members without costing access but still lets them quote', function (): void {
    $role = WorkspaceRole::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Sales desk']);
    foreach (['manufacturing.inquiries.view', 'manufacturing.quotations.manage'] as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $this->workspace->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $sales = User::factory()->create();
    $this->workspace->members()->attach($sales->id, ['workspace_role_id' => $role->id, 'status' => 'active']);
    $inquiry = ($this->inquiry)(['assigned_to' => $sales->id]);
    $this->post(route('user.manufacturing.inquiries.costings.store', $inquiry), ['quantity' => 200, 'margin_percent' => 20, 'lines' => [['category' => 'fabric', 'basis' => 'per_piece', 'qty' => 1, 'unit_cost' => '5']]])->assertRedirect();
    $costing = $inquiry->costings()->sole();

    $this->actingAs($sales);
    $this->get(route('user.manufacturing.inquiries.show', $inquiry))->assertOk()->assertDontSee(__('Internal costing'))->assertDontSee('5.00 USD');
    $this->post(route('user.manufacturing.inquiries.costings.store', $inquiry), ['quantity' => 200, 'margin_percent' => 20, 'lines' => [['category' => 'fabric', 'basis' => 'per_piece', 'qty' => 1, 'unit_cost' => '1']]])->assertForbidden();
    $this->post(route('user.manufacturing.inquiries.quotations.store', $inquiry), [
        'costing_id' => $costing->id, 'items' => [['description' => 'Hoodie navy', 'quantity' => 200, 'unit_price' => '7.50']], 'valid_until' => now()->addWeek()->toDateString(),
    ])->assertRedirect()->assertSessionHasNoErrors();
    $quotation = Quotation::query()->sole();
    expect($quotation->costing_id)->toBeNull()->and($quotation->total_minor)->toBe(150000);
});

it('costs, drafts and sends a quotation from the back office', function (): void {
    $inquiry = ($this->inquiry)(['assigned_to' => $this->owner->id, 'status' => 'under_review']);
    $this->post(route('user.manufacturing.inquiries.costings.store', $inquiry), ['quantity' => 200, 'margin_percent' => '25', 'lines' => [
        ['category' => 'fabric', 'basis' => 'per_piece', 'qty' => '0.6', 'unit_cost' => '7.00'],
        ['category' => 'making', 'basis' => 'per_piece', 'qty' => '1', 'unit_cost' => '1.10'],
        ['category' => 'freight', 'basis' => 'per_order', 'qty' => '1', 'unit_cost' => '60'],
    ]])->assertRedirect();
    $costing = $inquiry->costings()->sole();
    expect($costing->total_cost_minor)->toBe(112000)->and($costing->unit_cost_minor)->toBe(560)->and($costing->unit_price_minor)->toBe(700)
        ->and($inquiry->refresh()->status)->toBe('costing');

    $this->post(route('user.manufacturing.inquiries.quotations.store', $inquiry), [
        'costing_id' => $costing->id, 'items' => [['description' => 'Hoodie navy', 'quantity' => 200, 'unit_price' => '7.00']], 'discount' => '20', 'valid_until' => now()->addWeek()->toDateString(), 'terms' => '50% advance',
    ])->assertRedirect()->assertSessionHasNoErrors();
    $quotation = Quotation::query()->sole();
    expect($quotation->status)->toBe('draft')->and($quotation->total_minor)->toBe(138000)->and($quotation->costing_id)->toBe($costing->id);

    $this->get(route('user.manufacturing.inquiries.quotations.pdf', [$inquiry, $quotation]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->post(route('user.manufacturing.inquiries.quotations.send', [$inquiry, $quotation]))->assertRedirect();
    expect($quotation->refresh()->status)->toBe('sent')->and($inquiry->refresh()->status)->toBe('quoted');
    $this->put(route('user.manufacturing.inquiries.quotations.update', [$inquiry, $quotation]), ['items' => [['description' => 'x', 'quantity' => 1, 'unit_price' => '1']], 'valid_until' => now()->addWeek()->toDateString()])->assertSessionHasErrors('quotation');
});

it('adds the home page banner and menu link once', function (): void {
    $home = StorefrontPage::query()->where('workspace_id', $this->workspace->id)->where('slug', 'home')->first()
        ?? StorefrontPage::query()->create(['workspace_id' => $this->workspace->id, 'slug' => 'home', 'title' => 'Home', 'status' => 'published', 'published_content' => ['title' => 'Home', 'sections' => []]]);
    $this->post(route('user.manufacturing.settings.storefront.banner'))->assertRedirect();
    $this->post(route('user.manufacturing.settings.storefront.banner'))->assertRedirect();
    $this->post(route('user.manufacturing.settings.storefront.menu'))->assertRedirect();
    $this->post(route('user.manufacturing.settings.storefront.menu'))->assertRedirect();

    $banners = StorefrontSection::query()->where('page_id', $home->id)->where('type', 'cta')->get()->filter(fn ($s) => ($s->config['button_link'] ?? null) === '/custom-manufacturing');
    expect($banners)->toHaveCount(1)
        ->and(collect($home->refresh()->published_content['sections'])->where('type', 'cta')->count())->toBeGreaterThanOrEqual(1)
        ->and(collect(StorefrontMenu::query()->where('workspace_id', $this->workspace->id)->where('slot', 'header')->sole()->items)->where('href', '/custom-manufacturing'))->toHaveCount(1);
});

it('runs payments, production and messages from the back office with role limits', function (): void {
    $merch = ($this->member)('Merchandiser');
    $inquiry = ($this->inquiry)(['assigned_to' => $merch->id, 'status' => 'quoted']);
    $quotation = $inquiry->quotations()->create(['number' => 'QT-77', 'version' => 1, 'items' => [['description' => 'Hoodie', 'quantity' => 200, 'unit_price_minor' => 1000, 'line_total_minor' => 200000]], 'subtotal_minor' => 200000, 'total_minor' => 200000, 'currency' => 'USD', 'status' => 'sent', 'valid_until' => now()->addWeek()]);
    $customer = (new Customer)->forceFill(['id' => 0]);
    app(QuotationService::class)->respond($quotation, $customer, 'accept', null);
    $order = ManufacturingOrder::query()->sole();

    $this->get(route('user.manufacturing.orders.index'))->assertOk()->assertSee($order->number);
    $this->get(route('user.manufacturing.orders.show', $order))->assertOk()->assertSee($order->proforma_number);
    $this->get(route('user.manufacturing.orders.proforma', $order))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->post(route('user.manufacturing.payments.store', $inquiry), ['purpose' => 'advance', 'amount' => '1000', 'method' => 'Bank'])->assertSessionHasNoErrors();
    expect($order->refresh()->status)->toBe('in_production')->and($order->paid_minor)->toBe(100000);

    $this->actingAs($merch);
    $sewing = $order->stages()->where('key', 'sewing')->sole();
    $this->put(route('user.manufacturing.orders.stages.update', [$order, $sewing]), ['status' => 'in_progress', 'progress' => 30, 'customer_visible' => '1'])->assertRedirect()->assertSessionHasNoErrors();
    expect($sewing->refresh()->progress)->toBe(30);
    $this->post(route('user.manufacturing.payments.store', $inquiry), ['purpose' => 'balance', 'amount' => '10'])->assertForbidden();
    $this->post(route('user.manufacturing.inquiries.messages.store', $inquiry), ['body' => 'Sewing started', 'internal' => '0'])->assertRedirect();
    $this->post(route('user.manufacturing.inquiries.samples.store', $inquiry), ['notes' => 'Pre-production sample'])->assertRedirect();
    $this->get(route('user.manufacturing.inquiries.show', $inquiry))->assertOk()->assertSee('Sewing started')->assertSee('SMP-00001');
});

it('shows reports to managers and keeps revenue versus cost behind costing access', function (): void {
    $merch = ($this->member)('Merchandiser');
    $inquiry = ($this->inquiry)(['assigned_to' => $merch->id, 'assigned_at' => now(), 'status' => 'costing', 'number' => 'MFG-REPORT1']);
    $quotations = app(QuotationService::class);
    $quotations->send($quotations->saveDraft($inquiry, ['items' => [['description' => 'Hoodie', 'quantity' => 200, 'unit_price' => '12.50']]], $this->owner), $this->owner);
    $range = ['from' => now()->subDay()->toDateString(), 'to' => now()->toDateString()];

    $this->get(route('user.manufacturing.reports.index', $range))->assertOk()
        ->assertSee(__('Inquiry funnel'))->assertSee(__('Revenue versus cost'))->assertSee($merch->name);
    $csv = $this->get(route('user.manufacturing.reports.export', ['report' => 'inquiries'] + $range))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    expect($csv->streamedContent())->toContain('MFG-REPORT1')->toContain('2500.00');
    $this->get(route('user.manufacturing.reports.export', ['report' => 'profitability'] + $range))->assertOk();
    $this->get(route('user.manufacturing.reports.index', ['from' => '2026-05-02', 'to' => '2026-05-01']))->assertSessionHasErrors('to');

    $role = WorkspaceRole::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Analyst']);
    WorkspaceRolePermission::query()->create(['workspace_id' => $this->workspace->id, 'workspace_role_id' => $role->id, 'permission_name' => 'manufacturing.reports.view']);
    $analyst = User::factory()->create();
    $this->workspace->members()->attach($analyst->id, ['workspace_role_id' => $role->id, 'status' => 'active']);
    $this->actingAs($analyst)->get(route('user.manufacturing.reports.index', $range))->assertOk()->assertDontSee(__('Revenue versus cost'));
    $this->get(route('user.manufacturing.reports.export', ['report' => 'profitability'] + $range))->assertForbidden();
    $this->get(route('user.manufacturing.reports.export', ['report' => 'merchandisers'] + $range))->assertOk();

    $this->actingAs($merch)->get(route('user.manufacturing.reports.index'))->assertForbidden();
});

it('saves the WhatsApp update setting', function (): void {
    $this->put(route('user.manufacturing.settings.update'), [
        'enabled' => '1', 'inquiry_prefix' => 'MFG-', 'quotation_prefix' => 'QT-', 'default_margin_percent' => '25',
        'default_min_qty' => '100', 'quotation_valid_days' => '15', 'advance_percent' => '50', 'whatsapp_notifications' => '0',
    ])->assertSessionHasNoErrors();
    expect(ManufacturingSetting::query()->where('workspace_id', $this->workspace->id)->value('options')['whatsapp_notifications'] ?? null)->toBeFalse();
    $this->get(route('user.manufacturing.settings.edit'))->assertOk()->assertSee(__('Send customer updates on WhatsApp'));
});

it('fills the settings form with the defaults on a workspace that never opened it', function (): void {
    $owner = User::factory()->create();
    $workspace = app(WorkspaceResolver::class)->current($owner);
    $this->actingAs($owner)->get(route('user.manufacturing.settings.edit'))->assertOk()
        ->assertSee('name="default_min_qty" value="100"', false)
        ->assertSee('name="quotation_valid_days" value="15"', false)
        ->assertSee('name="inquiry_prefix" maxlength="12" value="MFG-"', false);
    expect(ManufacturingSetting::forWorkspace($workspace->id)->quotation_prefix)->toBe('QT-');
});

it('tells the storefront when custom orders are on so it can show the Custom Order button', function (): void {
    $cms = app(CmsService::class);
    $form = ['inquiry_prefix' => 'MFG-', 'quotation_prefix' => 'QT-', 'default_margin_percent' => '25', 'default_min_qty' => '100', 'quotation_valid_days' => '15', 'advance_percent' => '50'];
    $this->put(route('user.manufacturing.settings.update'), $form)->assertSessionHasNoErrors();
    expect($cms->settings($this->workspace->id)['manufacturing_enabled'])->toBeFalse();
    $this->put(route('user.manufacturing.settings.update'), ['enabled' => '1', ...$form])->assertSessionHasNoErrors();
    expect($cms->settings($this->workspace->id)['manufacturing_enabled'])->toBeTrue();
});

it('links the factory page in the sidebar only for members who can manage it', function (): void {
    $link = 'href="'.route('user.manufacturing.factory.edit').'"';
    $this->get(route('user.manufacturing.inquiries.index'))->assertOk()->assertSee($link, false);
    $this->actingAs(($this->member)('Merchandiser'))->get(route('user.manufacturing.inquiries.index'))->assertOk()->assertDontSee($link, false);
});

it('saves the factory profile and manages the gallery for the own workspace only', function (): void {
    $library = fn (User $user, string $type = 'image'): int => Media::query()->create(['name' => 'f', 'file_name' => 'f.jpg', 'original_name' => 'f.jpg', 'mime_type' => 'image/jpeg', 'extension' => 'jpg', 'type' => $type, 'size' => 10, 'disk' => 'public', 'path' => 'media/f.jpg', 'uploaded_by' => $user->id])->id;
    $this->get(route('user.manufacturing.factory.edit'))->assertOk()->assertSee(__('Factory profile & gallery'));
    $this->put(route('user.manufacturing.factory.profile.update'), [
        'name' => 'Knit Co', 'about' => 'Since 2005', 'established_year' => '2005', 'machines' => "Juki\n\nBrother", 'highlights' => "In-house QC | Every piece\nFast sampling",
        'cover_media_id' => $library($this->owner),
    ])->assertRedirect()->assertSessionHasNoErrors();
    $profile = ManufacturingSetting::forWorkspace($this->workspace->id)->resolvedProfile();
    expect($profile['machines'])->toBe(['Juki', 'Brother'])
        ->and($profile['highlights'])->toBe([['title' => 'In-house QC', 'text' => 'Every piece'], ['title' => 'Fast sampling', 'text' => '']])
        ->and($profile['established_year'])->toBe('2005');

    $this->put(route('user.manufacturing.factory.profile.update'), ['cover_media_id' => $library(User::factory()->create())])->assertSessionHasErrors('cover_media_id');

    $this->post(route('user.manufacturing.factory.gallery.store'), ['media_id' => $library($this->owner), 'category' => 'factory', 'caption' => 'Floor', 'active' => '1'])->assertSessionHasNoErrors();
    $item = GalleryItem::query()->sole();
    expect($item->workspace_id)->toBe($this->workspace->id)->and($item->active)->toBeTrue();
    $this->get(route('user.manufacturing.factory.edit'))->assertOk()
        ->assertSee('data-modal-open="gallery-item-'.$item->id.'"', false)->assertSee('id="gallery-item-'.$item->id.'"', false)
        ->assertSee('id="gallery-item-new"', false);
    $this->put(route('user.manufacturing.factory.gallery.update', $item), ['category' => 'team', 'active' => '0'])->assertSessionHasNoErrors();
    expect($item->refresh()->category)->toBe('team')->and($item->active)->toBeFalse()->and($item->caption)->toBeNull();

    $this->put(route('user.manufacturing.factory.profile.update'), [
        'name' => 'Knit Co', 'business_type' => 'Manufacturer', 'payment_terms' => '50% advance', 'phone' => '+880 1700-000000', 'email' => 'sales@example.com',
        'export_markets' => "Germany\nJapan", 'quality_steps' => "Fabric check | Every roll\nFinal check", 'milestones' => '2012 | Founded', 'faqs' => 'Can I visit? | Yes | by booking',
    ])->assertRedirect()->assertSessionHasNoErrors();
    $profile = ManufacturingSetting::forWorkspace($this->workspace->id)->resolvedProfile();
    expect($profile['business_type'])->toBe('Manufacturer')->and($profile['export_markets'])->toBe(['Germany', 'Japan'])
        ->and($profile['quality_steps'])->toBe([['title' => 'Fabric check', 'text' => 'Every roll'], ['title' => 'Final check', 'text' => '']])
        ->and($profile['faqs'])->toBe([['title' => 'Can I visit?', 'text' => 'Yes | by booking']])
        ->and($profile['highlights'])->toBe([])->and($profile['address'])->toBeNull();
    $this->get(route('user.manufacturing.factory.edit'))->assertOk()->assertSee('Fabric check | Every roll')->assertSee('sales@example.com');
    $this->put(route('user.manufacturing.factory.profile.update'), ['email' => 'not-an-email', 'phone' => 'javascript:1', 'faqs' => 'No answer'])
        ->assertSessionHasErrors(['email', 'phone', 'faqs.0.text']);

    $photo = $library($this->owner);
    $this->put(route('user.manufacturing.factory.profile.update'), ['name' => 'Knit Co', 'leaders' => [
        ['media_id' => '', 'name' => '', 'role' => '', 'message' => ''],
        ['media_id' => $photo, 'name' => 'Person One', 'role' => 'Managing Director', 'message' => "Welcome.\n\nVisit us."],
        ['media_id' => '', 'name' => 'Person Two', 'role' => '', 'message' => ''],
    ]])->assertRedirect()->assertSessionHasNoErrors();
    $leaders = ManufacturingSetting::forWorkspace($this->workspace->id)->resolvedProfile()['leaders'];
    expect($leaders)->toHaveCount(2)
        ->and($leaders[0])->toMatchArray(['media_id' => $photo, 'name' => 'Person One', 'role' => 'Managing Director'])
        ->and($leaders[0]['message'])->toContain('Visit us.')->and($leaders[0]['photo_url'])->not->toBeNull()
        ->and($leaders[1])->toBe(['media_id' => null, 'photo_url' => null, 'name' => 'Person Two', 'role' => null, 'message' => null]);
    $this->get(route('user.manufacturing.factory.edit'))->assertOk()->assertSee('Managing Director')->assertSee('name="leaders[0][media_id]"', false);
    $this->put(route('user.manufacturing.factory.profile.update'), ['leaders' => [1 => ['message' => 'No name'], 2 => ['name' => 'X', 'media_id' => $library(User::factory()->create())]]])
        ->assertSessionHasErrors(['leaders.1.name', 'leaders.2.media_id']);

    $stranger = User::factory()->create();
    $foreign = GalleryItem::query()->create(['workspace_id' => app(WorkspaceResolver::class)->current($stranger)->id, 'media_id' => $library($stranger), 'category' => 'team']);
    $this->delete(route('user.manufacturing.factory.gallery.destroy', $foreign))->assertNotFound();
    $this->delete(route('user.manufacturing.factory.gallery.destroy', $item))->assertRedirect();
    expect(GalleryItem::query()->count())->toBe(1);

    $this->actingAs(($this->member)('Merchandiser'))->get(route('user.manufacturing.factory.edit'))->assertForbidden();
});
