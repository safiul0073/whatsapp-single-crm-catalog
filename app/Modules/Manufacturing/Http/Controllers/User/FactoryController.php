<?php

namespace App\Modules\Manufacturing\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Manufacturing\Http\Requests\FactoryProfileRequest;
use App\Modules\Manufacturing\Models\GalleryItem;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\Manufacturing\Models\ProductType;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The public factory profile and gallery shown on the storefront's custom manufacturing pages.
 */
class FactoryController extends Controller
{
    public function __construct(private WorkspaceResolver $workspaces) {}

    public function edit(Request $request): View
    {
        $workspace = $this->workspace($request);
        $settings = ManufacturingSetting::forWorkspace($workspace->id);

        return view('manufacturing::user.factory', [
            'settings' => $settings,
            'profile' => $settings->resolvedProfile(),
            'gallery' => GalleryItem::query()->where('workspace_id', $workspace->id)->with(['media', 'productType'])->orderBy('position')->orderBy('id')->get(),
            'productTypes' => ProductType::query()->where('workspace_id', $workspace->id)->orderBy('position')->orderBy('id')->get(),
            'categories' => GalleryItem::CATEGORIES,
        ]);
    }

    public function updateProfile(FactoryProfileRequest $request): RedirectResponse
    {
        $workspace = $this->workspace($request);
        $data = $request->validated();
        $profile = ['cover_media_id' => $data['cover_media_id'] ?? null, 'leaders' => array_values($data['leaders'] ?? [])];
        foreach (ManufacturingSetting::PROFILE_TEXT_FIELDS as $key) {
            $profile[$key] = $data[$key] ?? null;
        }
        foreach ([...ManufacturingSetting::PROFILE_LIST_FIELDS, ...ManufacturingSetting::PROFILE_PAIR_FIELDS] as $key) {
            $profile[$key] = $data[$key] ?? [];
        }
        ManufacturingSetting::forWorkspace($workspace->id)->update(['profile' => $profile]);
        RevalidateStorefront::dispatch($workspace->id, ['all']);

        return back()->with('success', __('Factory profile saved.'));
    }

    public function storeGalleryItem(FactoryProfileRequest $request): RedirectResponse
    {
        $workspaceId = $this->workspace($request)->id;
        GalleryItem::query()->create([...$this->galleryData($request), 'workspace_id' => $workspaceId]);
        RevalidateStorefront::dispatch($workspaceId, ['all']);

        return back()->with('success', __('Gallery item added.'));
    }

    public function updateGalleryItem(FactoryProfileRequest $request, GalleryItem $galleryItem): RedirectResponse
    {
        $workspaceId = $this->owned($request, $galleryItem);
        $galleryItem->update($this->galleryData($request));
        RevalidateStorefront::dispatch($workspaceId, ['all']);

        return back()->with('success', __('Gallery item saved.'));
    }

    public function destroyGalleryItem(Request $request, GalleryItem $galleryItem): RedirectResponse
    {
        $workspaceId = $this->owned($request, $galleryItem);
        $galleryItem->delete();
        RevalidateStorefront::dispatch($workspaceId, ['all']);

        return back()->with('success', __('Gallery item removed.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function galleryData(FactoryProfileRequest $request): array
    {
        $data = $request->validated();

        return array_filter([
            'media_id' => $data['media_id'] ?? null,
            'caption' => $data['caption'] ?? null,
            'category' => $data['category'],
            'product_type_id' => $data['product_type_id'] ?? null,
            'active' => $request->boolean('active'),
            'position' => $data['position'] ?? 0,
        ], fn (mixed $value, string $key): bool => $key !== 'media_id' || $value !== null, ARRAY_FILTER_USE_BOTH);
    }

    private function owned(Request $request, GalleryItem $item): int
    {
        $workspaceId = $this->workspace($request)->id;
        abort_unless($item->workspace_id === $workspaceId, 404);

        return $workspaceId;
    }

    private function workspace(Request $request): Workspace
    {
        $workspace = $this->workspaces->current($request->user());
        abort_unless($workspace, 404);

        return $workspace;
    }
}
