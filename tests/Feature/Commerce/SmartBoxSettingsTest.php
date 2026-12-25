<?php

use App\Models\User;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Models\PackTemplate;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->owner);
    $this->actingAs($this->owner);
});

it('saves the how-it-works video and shows it in the SmartBox form', function (): void {
    $this->put(route('user.commerce.pack-templates.smartbox'), ['enabled' => 1, 'headline' => 'Hi', 'video_url' => 'https://www.youtube.com/watch?v=abcdefghijk'])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(data_get($this->workspace->fresh()->settings, 'commerce.smartbox.video_url'))->toBe('https://www.youtube.com/watch?v=abcdefghijk');
    Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->workspace === $this->workspace->id && $job->tags === ['pack-templates']);
    $this->get(route('user.commerce.pack-templates.index'))->assertOk()->assertSee('https://www.youtube.com/watch?v=abcdefghijk');
});

it('rejects a link that is not one video', function (string $url): void {
    $this->put(route('user.commerce.pack-templates.smartbox'), ['enabled' => 1, 'video_url' => $url])->assertSessionHasErrors('video_url');
})->with(['https://example.com/video', 'https://www.youtube.com/@channel', 'javascript:alert(1)']);

it('clears the video when the field is left empty', function (): void {
    $this->put(route('user.commerce.pack-templates.smartbox'), ['enabled' => 1, 'video_url' => ''])->assertSessionHasNoErrors();

    expect(data_get($this->workspace->fresh()->settings, 'commerce.smartbox.video_url'))->toBe('');
});

it('warns on the boxes page while a published box has no real shipping rate', function (): void {
    $page = fn () => $this->get(route('user.commerce.pack-templates.index'))->assertOk();
    $page()->assertDontSee('data-shipping-gaps', false);

    PackTemplate::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Growth box', 'published' => true, 'max_weight_kg' => 5]);
    $page()->assertSee('No active shipping zone has a country yet');

    $zone = ShippingZone::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Europe', 'code' => 'EU', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $this->workspace->id, 'country_code' => 'DE']);
    $page()->assertSeeInOrder(['Some boxes have no real shipping rate', 'Europe', '(DE): Growth box'], false);

    $method = ShippingMethod::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'DHL', 'code' => 'dhl', 'type' => 'air', 'is_active' => true]);
    ShippingRate::query()->create(['workspace_id' => $this->workspace->id, 'shipping_zone_id' => $zone->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'max_weight_kg' => 20, 'price' => 20, 'price_per_kg' => 1, 'currency' => StoreOrderSetting::forWorkspace($this->workspace->id)->currency, 'is_active' => true, 'is_sample' => false]);
    $page()->assertDontSee('data-shipping-gaps', false);
});
