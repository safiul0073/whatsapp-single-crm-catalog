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
use App\Modules\Manufacturing\Services\FabricConsumptionService;
use App\Modules\Manufacturing\Services\InquiryOverviewService;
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
    $this->post(route('user.manufacturing.inquiries.messages.store', $inquiry), ['body' => 'Your hoodies are on the line', 'internal' => '0'])->assertRedirect();
    $this->post(route('user.manufacturing.inquiries.samples.store', $inquiry), ['notes' => 'Pre-production sample'])->assertRedirect();
    $this->get(route('user.manufacturing.inquiries.show', $inquiry))->assertOk()->assertDontSee('Your hoodies are on the line')->assertSee('SMP-00001');
    $this->get(route('user.manufacturing.inquiries.messages.index', $inquiry))->assertOk()->assertSee('Your hoodies are on the line');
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

it('splits the customer notes and shows every quantity on the inquiry page', function (): void {
    $inquiry = ($this->inquiry)([
        'notes' => "Production details\r\nFinishing: Pre-shrunk\r\nSample: Physical sample first\r\n\r\n• Match a Pantone colour\r\nPlease call before 5pm",
        'customization' => [['type' => 'dtf_print', 'placement' => 'Back', 'notes' => 'A3 size']],
        'delivery_destination' => '12 Mill Road, Dhaka', 'required_by' => today()->subDay(),
    ]);
    $overview = app(InquiryOverviewService::class);

    expect($overview->parseNotes($inquiry->notes))->toBe([
        'specs' => [['label' => 'Finishing', 'value' => 'Pre-shrunk'], ['label' => 'Sample', 'value' => 'Physical sample first']],
        'requests' => ['Match a Pantone colour'],
        'text' => 'Please call before 5pm',
    ])->and($overview->parseNotes('Just call me')['text'])->toBe('Just call me')
        ->and($overview->parseNotes(null))->toBe(['specs' => [], 'requests' => [], 'text' => '']);

    $this->get(route('user.manufacturing.inquiries.show', $inquiry))->assertOk()
        ->assertSee('Pre-shrunk')->assertSee('Match a Pantone colour')->assertSee('Please call before 5pm')
        ->assertDontSee('Production details')
        ->assertSee('DTF print')->assertSee('A3 size')->assertSee('12 Mill Road, Dhaka')
        ->assertSee('1 day late')->assertSee(__('Work out the cost'));
});

it('points staff to the next step and lets them confirm a sample payment from the inquiry', function (): void {
    $inquiry = ($this->inquiry)(['status' => 'under_review']);
    $sample = $inquiry->samples()->create(['number' => 'SMP-00009', 'status' => 'requested', 'currency' => 'USD', 'requested_by_type' => 'customer']);
    $page = route('user.manufacturing.inquiries.show', $inquiry);
    $this->get($page)->assertOk()->assertSee(__('Set the sample fee'));

    $sample->update(['status' => 'fee_pending', 'fee_minor' => 2000]);
    $payment = $inquiry->payments()->create(['workspace_id' => $inquiry->workspace_id, 'sample_id' => $sample->id, 'purpose' => 'sample', 'amount_minor' => 2000, 'currency' => 'USD', 'reference' => 'TRX-77', 'submission_reference' => (string) Str::uuid(), 'submitted_by_type' => 'customer']);
    $this->get($page)->assertOk()->assertSee(__('Check a payment'))->assertSee('TRX-77')
        ->assertSee(route('user.manufacturing.payments.confirm', [$inquiry, $payment]), false);

    $inquiry->update(['status' => 'cancelled']);
    $this->get($page)->assertOk()->assertSee(__('This inquiry was cancelled'));
});

it('estimates fabric from the inquiry and carries the saved plan into the costing', function (): void {
    $inquiry = ($this->inquiry)();
    $service = app(FabricConsumptionService::class);

    // Hoodie M: 2 × (70 + 62 + 10) × (58 + 4) cm² + 25% at 320 GSM = 704.3 g. L grows by 3 cm in length and 2.5 cm in width.
    $estimate = $service->calculate($service->planFor($inquiry), $inquiry);
    expect(array_column($estimate['sizes'], 'per_piece'))->toBe([704.3, 748.2])
        ->and($estimate['colors'])->toBe([['color' => 'Navy', 'qty' => 200, 'buy' => 158.9]])
        ->and($estimate['per_piece'])->toBe(0.795)->and($estimate['cost_minor'])->toBeNull();
    $this->get(route('user.manufacturing.inquiries.show', $inquiry))->assertOk()->assertSee(__('Automatic estimate'))->assertSee('0.795');

    $plan = ['garment' => 'hoodie', 'method' => 'measure', 'unit' => 'kg', 'gsm' => 320, 'length_cm' => 70, 'width_cm' => 58, 'sleeve_cm' => 62, 'extra_percent' => 25, 'wastage_percent' => 10, 'fabric_width_cm' => 150, 'price' => '6.50'];
    $this->put(route('user.manufacturing.inquiries.fabric.update', $inquiry), [...$plan, 'gsm' => ''])->assertSessionHasErrors('method');
    $this->put(route('user.manufacturing.inquiries.fabric.update', $inquiry), [...$plan, 'overrides' => [['size' => 'M', 'value' => '700'], ['size' => 'L', 'value' => ''], ['size' => 'Nope', 'value' => '5']], 'use_in_costing' => '1'])
        ->assertSessionHasNoErrors()->assertRedirect(route('user.manufacturing.inquiries.show', $inquiry).'#costing');
    $saved = $inquiry->fabricPlan()->sole();
    expect($saved->overrides)->toBe(['M' => 700])->and($service->calculate($saved, $inquiry)['cost_minor'])->toBe(102895);

    // The next inquiry with the same garment and fabric starts from what was just saved.
    $next = $service->planFor(($this->inquiry)(['size_breakdown' => [['color' => 'Red', 'size' => 'Kids 8', 'qty' => 10]]]));
    expect($next->exists)->toBeFalse()->and($next->price_minor)->toBe(650)->and($next->overrides)->toBeNull();
});

it('plans woven fabric in metres and asks when the garment is unknown', function (): void {
    $service = app(FabricConsumptionService::class);
    $jeans = ($this->inquiry)(['product_name' => 'Slim jeans', 'fabric' => 'Denim', 'gsm' => null, 'size_breakdown' => [['color' => 'Blue', 'size' => '32', 'qty' => 100]], 'total_qty' => 100]);
    $result = $service->calculate($service->planFor($jeans), $jeans);
    expect($service->planFor($jeans)->unit)->toBe('m')->and($result['ready'])->toBeTrue()
        ->and($result['sizes'][0])->toMatchArray(['step' => null, 'per_piece' => 118.3])->and($result['buy'])->toBe(136.1);

    $odd = ($this->inquiry)(['product_name' => 'Mystery', 'gsm' => null]);
    expect($service->planFor($odd)->garment)->toBe('other')->and($service->calculate($service->planFor($odd), $odd)['ready'])->toBeFalse()
        ->and($service->costingLine($service->planFor($odd), $odd))->toBeNull();
    $this->get(route('user.manufacturing.inquiries.show', $odd))->assertOk();
});

it('tracks received and used fabric on the order and keeps prices from staff without costing access', function (): void {
    $inquiry = ($this->inquiry)(['status' => 'accepted']);
    $order = ManufacturingOrder::query()->create(['workspace_id' => $this->workspace->id, 'inquiry_id' => $inquiry->id, 'number' => 'MO-9', 'proforma_number' => 'PI-9', 'po_number' => 'PO-9', 'status' => 'in_production', 'items' => [], 'currency' => 'USD', 'total_minor' => 1000, 'advance_minor' => 500]);
    $rows = ['rows' => [['color' => 'Navy', 'received' => '150', 'used' => '160.5'], ['color' => 'Pink', 'received' => '9', 'used' => '']]];
    $this->put(route('user.manufacturing.orders.fabric.update', $order), $rows)->assertNotFound();
    $plan = ['garment' => 'hoodie', 'method' => 'measure', 'unit' => 'kg', 'gsm' => 320, 'length_cm' => 70, 'width_cm' => 58, 'sleeve_cm' => 62, 'extra_percent' => 25, 'wastage_percent' => 10, 'fabric_width_cm' => 150, 'price' => '6.57'];
    $this->put(route('user.manufacturing.inquiries.fabric.update', $inquiry), $plan)->assertSessionHasNoErrors();
    $this->put(route('user.manufacturing.orders.fabric.update', $order), $rows)->assertSessionHasNoErrors()->assertRedirect(route('user.manufacturing.orders.show', $order).'#fabric');
    expect($inquiry->fabricPlan()->sole()->actuals)->toHaveKey('Navy')->not->toHaveKey('Pink');
    $this->get(route('user.manufacturing.orders.show', $order))->assertOk()->assertSee('Used 1.6 kg more than planned')->assertSee(__('Used is more than received'));
    $this->put(route('user.manufacturing.inquiries.fabric.update', $inquiry), [...$plan, 'unit' => 'm'])->assertSessionHasErrors('unit');

    $role = WorkspaceRole::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Viewer']);
    WorkspaceRolePermission::query()->create(['workspace_id' => $this->workspace->id, 'workspace_role_id' => $role->id, 'permission_name' => 'manufacturing.inquiries.view_all']);
    WorkspaceRolePermission::query()->create(['workspace_id' => $this->workspace->id, 'workspace_role_id' => $role->id, 'permission_name' => 'manufacturing.inquiries.view']);
    $viewer = User::factory()->create();
    $this->workspace->members()->attach($viewer->id, ['workspace_role_id' => $role->id, 'status' => 'active']);
    $this->actingAs($viewer)->get(route('user.manufacturing.inquiries.show', $inquiry))->assertOk()->assertSee(__('Fabric needed'))->assertDontSee('6.57');
    $this->put(route('user.manufacturing.inquiries.fabric.update', $inquiry), $plan)->assertForbidden();
    $this->put(route('user.manufacturing.orders.fabric.update', $order), $rows)->assertForbidden();
});

it('works out fabric with the formula that fits each product', function (string $product, string $garment, string $method, float $grams): void {
    $service = app(FabricConsumptionService::class);
    $inquiry = ($this->inquiry)(['product_name' => $product, 'fabric' => 'Cotton', 'gsm' => 200, 'size_breakdown' => [['color' => 'Navy', 'size' => 'M', 'qty' => 10]], 'total_qty' => 10]);
    $plan = $service->planFor($inquiry);
    expect([$plan->garment, $plan->method])->toBe([$garment, $method])->and($service->calculate($plan, $inquiry)['sizes'][0]['per_piece'])->toBe($grams);
})->with([
    'knit top' => ['Basic T-shirt', 'tshirt', 'measure', 237.6],
    'long sleeve knit' => ['Long sleeve T-shirt', 'long_sleeve', 'measure', 332.2],
    'woven shirt' => ['Formal dress shirt', 'shirt', 'measure', 388.1],
    'bottom' => ['Cotton joggers', 'pants', 'measure', 354.8],
    'straight skirt' => ['Pencil skirt', 'skirt', 'measure', 158.6],
    'circle skirt' => ['Flared mini skirt', 'flared_skirt', 'measure', 405.3],
    'cap from pieces' => ['Baseball cap', 'cap', 'panels', 37.9],
    'tote from pieces' => ['Tote bag', 'bag', 'panels', 94.7],
    'flat piece' => ['Beach towel', 'towel', 'measure', 201.9],
]);

it('uses pattern pieces, a cutting marker or a weighed sample when chosen', function (): void {
    $service = app(FabricConsumptionService::class);
    $inquiry = ($this->inquiry)();
    $save = fn (array $data) => $this->put(route('user.manufacturing.inquiries.fabric.update', $inquiry), ['garment' => 'hoodie', 'unit' => 'kg', 'gsm' => 320, 'wastage_percent' => 5, 'fabric_width_cm' => 180, ...$data]);
    $perPiece = fn (): array => array_column($service->calculate($inquiry->fabricPlan()->sole(), $inquiry)['sizes'], 'per_piece');

    $save(['method' => 'marker'])->assertSessionHasErrors(['marker_length_cm', 'marker_pieces']);
    $save(['method' => 'panels', 'panels' => [['name' => 'Front', 'length' => '', 'width' => '10', 'count' => '1']]])->assertSessionHasErrors('method');
    expect($inquiry->fabricPlan()->exists())->toBeFalse();

    $save(['method' => 'panels', 'grade_percent' => 5, 'panels' => [['name' => 'Body', 'length' => 80, 'width' => 60, 'count' => 2], ['name' => 'Sleeve', 'length' => 65, 'width' => 45, 'count' => 2]]])->assertSessionHasNoErrors();
    expect($perPiece())->toBe([494.4, 519.1]);
    $save(['method' => 'marker', 'marker_length_cm' => 600, 'marker_pieces' => 8])->assertSessionHasNoErrors();
    expect($perPiece())->toBe([432.0, 432.0]);
    $save(['method' => 'sample', 'sample_weight_g' => 440, 'cut_loss_percent' => 12, 'grade_percent' => 4, 'gsm' => ''])->assertSessionHasNoErrors();
    expect($perPiece())->toBe([500.0, 520.0]);
    $this->get(route('user.manufacturing.inquiries.show', $inquiry))->assertOk();
});

it('opens the inquiry on the section staff were working in', function (): void {
    $inquiry = ($this->inquiry)(['status' => 'under_review']);
    $page = route('user.manufacturing.inquiries.show', $inquiry);
    $this->get($page)->assertOk()->assertSee('data-tab="request"', false)->assertSee(__('Check the fabric'));

    $this->from($page)->followingRedirects()->post(route('user.manufacturing.inquiries.costings.store', $inquiry), ['quantity' => 200, 'margin_percent' => 25, 'lines' => [['category' => 'making', 'basis' => 'per_piece', 'qty' => '1', 'unit_cost' => '']]])
        ->assertOk()->assertSee('data-tab="costing"', false);

    $sample = $inquiry->samples()->create(['number' => 'SMP-00010', 'status' => 'requested', 'currency' => 'USD', 'requested_by_type' => 'customer']);
    $this->from($page)->put(route('user.manufacturing.inquiries.samples.price', [$inquiry, $sample]), ['fee' => '10'])->assertSessionHasNoErrors()->assertRedirect($page.'#samples');
});

it('keeps the conversation on its own page and marks it read only when opened', function (): void {
    $inquiry = ($this->inquiry)(['status' => 'under_review']);
    $message = $inquiry->messages()->create(['sender_type' => 'customer', 'body' => 'Can you match my colour?', 'internal' => false]);
    $page = route('user.manufacturing.inquiries.messages.index', $inquiry);

    $this->get(route('user.manufacturing.inquiries.show', $inquiry))->assertOk()
        ->assertSee($page, false)->assertSee(__(':count new', ['count' => 1]))->assertDontSee('Can you match my colour?');
    expect($message->refresh()->read_at)->toBeNull();

    $this->get($page)->assertOk()->assertSee('Can you match my colour?')->assertSee(__('Waiting for your reply'));
    expect($message->refresh()->read_at)->not->toBeNull();
    $this->get(route('user.manufacturing.inquiries.show', $inquiry))->assertOk()->assertSee(__('Reply needed'));

    $this->from($page)->post(route('user.manufacturing.inquiries.messages.store', $inquiry), ['body' => '', 'internal' => '1'])->assertRedirect($page)->assertSessionHasErrors('body');
    $this->post(route('user.manufacturing.inquiries.messages.store', $inquiry), ['body' => 'Yes, we can', 'internal' => '0'])->assertSessionHasNoErrors()->assertRedirect($page);
    $this->get($page)->assertOk()->assertSee('Yes, we can')->assertDontSee(__('Waiting for your reply'));

    $this->actingAs(($this->member)('Merchandiser'))->get($page)->assertNotFound();
});

it('requests, records and cancels payments from the inquiry page within the own workspace', function (): void {
    $this->workspace->update(['settings' => array_replace_recursive((array) $this->workspace->settings, ['commerce' => ['payment_methods' => [['id' => 'bkash', 'name' => 'bKash Merchant', 'active' => '1', 'sort_order' => 0]]]])]);
    $inquiry = ($this->inquiry)(['status' => 'under_review']);
    $page = route('user.manufacturing.inquiries.show', $inquiry);
    $store = route('user.manufacturing.payment-requests.store', $inquiry);
    $ask = ['payment_form' => 'request', 'purpose' => 'extra', 'amount' => '40', 'note' => 'Artwork fee', 'method_ids' => ['bkash']];

    $this->get($page)->assertOk()->assertSee(__('Request payment'))->assertSee('bKash Merchant');
    $this->from($page)->post($store, [...$ask, 'note' => ''])->assertSessionHasErrors('note');
    $this->post($store, [...$ask, 'purpose' => 'advance'])->assertSessionHasErrors('purpose');
    $this->post($store, $ask)->assertSessionHasNoErrors();
    $request = $inquiry->paymentRequests()->sole();
    $this->get($page)->assertOk()->assertSee('Artwork fee')->assertSee(__('Waiting for customer'));

    $this->post(route('user.manufacturing.payments.store', $inquiry), ['payment_form' => 'record', 'purpose' => 'request:'.$request->id, 'amount' => '1', 'method' => 'Cash'])->assertSessionHasNoErrors();
    expect($inquiry->payments()->sole()->only(['purpose', 'amount_minor', 'status']))->toBe(['purpose' => 'extra', 'amount_minor' => 4000, 'status' => 'confirmed']);

    $this->post($store, $ask)->assertSessionHasNoErrors();
    $second = $inquiry->paymentRequests()->first();
    $other = ($this->inquiry)();
    $this->delete(route('user.manufacturing.payment-requests.destroy', [$other, $second]))->assertNotFound();
    $this->delete(route('user.manufacturing.payment-requests.destroy', [$inquiry, $second]))->assertSessionHasNoErrors();
    expect($second->refresh()->cancelled_at)->not->toBeNull();

    $stranger = User::factory()->create();
    app(WorkspaceResolver::class)->current($stranger);
    expect($this->actingAs($stranger)->post($store, $ask)->status())->toBeIn([403, 404]);
});
