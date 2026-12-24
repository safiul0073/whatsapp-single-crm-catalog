<?php

use App\Models\User;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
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
