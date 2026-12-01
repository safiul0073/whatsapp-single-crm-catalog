<?php

namespace App\Modules\Manufacturing\Services;

use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Models\StorefrontMenu;
use App\Modules\Commerce\Storefront\Models\StorefrontPage;
use App\Modules\Commerce\Storefront\Models\StorefrontSection;
use App\Modules\Commerce\Storefront\Services\CmsService;
use Illuminate\Support\Facades\DB;

/**
 * Adds the "Start Your Own Clothing Brand" banner and menu link to a store, on the owner's
 * request. Both stay editable in the normal page builder and menu editor afterwards.
 */
class ManufacturingStorefrontService
{
    public const PATH = '/custom-manufacturing';

    public function __construct(private CmsService $cms) {}

    /**
     * Inserts a CTA section after the hero on the home page, in the draft and in the live
     * snapshot, without publishing any other pending draft edits.
     */
    public function addHomeBanner(int $workspaceId): bool
    {
        $page = StorefrontPage::query()->where('workspace_id', $workspaceId)->where('slug', 'home')->first();
        if (! $page || $this->hasBanner($page)) {
            return false;
        }
        $section = [
            'type' => 'cta',
            'active' => true,
            'visibility' => 'all',
            'config' => [
                'title' => __('Start Your Own Clothing Brand'),
                'subtitle' => __('Custom T-shirts, polos, hoodies and more, made to your design. Low minimums, sampling, and production tracking from fabric to shipment.'),
                'button_text' => __('Get a quotation'),
                'button_link' => self::PATH,
            ],
        ];

        DB::transaction(function () use ($page, $section, $workspaceId): void {
            StorefrontSection::query()->where('page_id', $page->id)->where('position', '>=', 1)->increment('position');
            $record = StorefrontSection::query()->create(['workspace_id' => $workspaceId, 'page_id' => $page->id, ...$section, 'position' => 1]);
            $published = $page->published_content;
            if (is_array($published) && isset($published['sections'])) {
                array_splice($published['sections'], min(1, count($published['sections'])), 0, [$record->fresh()->toArray()]);
                $page->update(['published_content' => $published]);
            }
        });
        RevalidateStorefront::dispatch($workspaceId, ['all']);

        return true;
    }

    public function addMenuLink(int $workspaceId): bool
    {
        $added = false;
        foreach (['header', 'mobile'] as $slot) {
            $menu = StorefrontMenu::query()->firstOrNew(['workspace_id' => $workspaceId, 'slot' => $slot]);
            $items = $menu->exists ? (array) $menu->items : $this->cms->defaultMenuItems($slot);
            if (collect($items)->contains(fn (array $item): bool => ($item['href'] ?? null) === self::PATH)) {
                continue;
            }
            $items[] = ['label' => __('Custom Manufacturing'), 'href' => self::PATH, 'mega' => 'none', 'badge' => __('NEW'), 'children' => []];
            $menu->fill(['items' => $items])->save();
            $added = true;
        }
        if ($added) {
            RevalidateStorefront::dispatch($workspaceId, ['all']);
        }

        return $added;
    }

    public function hasBanner(StorefrontPage $page): bool
    {
        return StorefrontSection::query()->where('page_id', $page->id)->where('type', 'cta')->get()
            ->contains(fn (StorefrontSection $section): bool => ($section->config['button_link'] ?? null) === self::PATH);
    }

    public function hasMenuLink(int $workspaceId): bool
    {
        return StorefrontMenu::query()->where('workspace_id', $workspaceId)->where('slot', 'header')->get()
            ->contains(fn (StorefrontMenu $menu): bool => collect((array) $menu->items)->contains(fn (array $item): bool => ($item['href'] ?? null) === self::PATH));
    }
}
