<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderItem;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Storefront\Http\Requests\EngagementRequest;
use App\Modules\Commerce\Storefront\Http\Resources\ProductResource;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\ProductReview;
use App\Modules\Commerce\Storefront\Models\StorefrontContent;
use App\Modules\Commerce\Storefront\Models\Wishlist;
use App\Modules\Commerce\Storefront\Services\CatalogService;
use App\Modules\SystemNotifications\Models\SystemNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class EngagementController extends Controller
{
    public function wishlist(Request $r, CatalogService $catalog): JsonResponse
    {
        $c = $r->attributes->get('store_customer');
        $ids = Wishlist::query()->where('workspace_id', $c->workspace_id)->where('customer_id', $c->id)->pluck('product_id');

        return response()->json(['data' => ProductResource::collection($catalog->query($c->workspace_id, ['selling_mode' => 'all'])->whereIn('id', $ids)->get())]);
    }

    public function saveWishlist(Request $r, int $id, CatalogService $catalog): JsonResponse
    {
        $c = $r->attributes->get('store_customer');
        $catalog->query($c->workspace_id, ['selling_mode' => 'all'])->findOrFail($id);
        Wishlist::query()->firstOrCreate(['workspace_id' => $c->workspace_id, 'customer_id' => $c->id, 'product_id' => $id]);

        return $this->wishlist($r, $catalog);
    }

    public function deleteWishlist(Request $r, int $id, CatalogService $catalog): JsonResponse
    {
        $c = $r->attributes->get('store_customer');
        Wishlist::query()->where('workspace_id', $c->workspace_id)->where('customer_id', $c->id)->where('product_id', $id)->delete();

        return $this->wishlist($r, $catalog);
    }

    public function reviews(Request $r, string $slug, CatalogService $catalog): JsonResponse
    {
        $w = $r->attributes->get('store_workspace')->id;
        $p = $catalog->query($w, ['selling_mode' => 'all'])->where('slug', $slug)->firstOrFail();

        return response()->json(['data' => ProductReview::query()->where('workspace_id', $w)->where('product_id', $p->id)->where('status', 'approved')->latest()->paginate(20, ['id', 'rating', 'body', 'media', 'fit_feedback', 'fit_size', 'created_at'])
            ->through(fn (ProductReview $review): array => [...$review->only(['id', 'rating', 'body', 'fit_feedback', 'fit_size']), 'created_at' => $review->created_at?->toIso8601String(), 'media' => $review->mediaUrls()])]);
    }

    /**
     * Every approved product review of the store, newest first, with a rating summary.
     */
    public function storeReviews(Request $r): JsonResponse
    {
        $w = $r->attributes->get('store_workspace')->id;
        $base = ProductReview::query()->where('workspace_id', $w)->where('status', 'approved');
        $counts = (clone $base)->selectRaw('rating, COUNT(*) as total')->groupBy('rating')->pluck('total', 'rating');
        $total = (int) $counts->sum();
        $distribution = collect(range(5, 1))->mapWithKeys(fn (int $star): array => [$star => (int) ($counts[$star] ?? 0)]);
        $average = $total > 0 ? round($counts->reduce(fn (int $carry, $n, $star): int => $carry + ((int) $star * (int) $n), 0) / $total, 1) : 0;

        $page = (clone $base)
            ->with([
                'product:id,name,slug,primary_media_id', 'product.primaryMedia', 'customer:id,contact_id', 'customer.contact:id,name',
                'customer.addresses' => fn ($q) => $q->orderByDesc('is_default')->orderByDesc('id'),
                'customer.orders' => fn ($q) => $q->select(['id', 'contact_id', 'shipping_address'])->whereNotNull('shipping_address')->latest('id')->limit(1),
            ])
            ->latest()
            ->paginate(20, ['id', 'product_id', 'customer_id', 'rating', 'body', 'media', 'created_at']);

        $page->through(fn (ProductReview $review): array => [
            'id' => $review->id,
            'rating' => $review->rating,
            'body' => $review->body,
            'media' => $review->mediaUrls(),
            'created_at' => $review->created_at?->toIso8601String(),
            'customer_name' => Str::of((string) $review->customer?->contact?->name)->trim()->before(' ')->value() ?: null,
            ...$this->reviewerLocation($review->customer),
            'product' => $review->product ? [
                'name' => $review->product->name,
                'slug' => $review->product->slug,
                'image' => $review->product->primaryMedia?->variantUrl('thumb') ?? $review->product->primaryMedia?->url,
            ] : null,
        ]);

        return response()->json(['data' => $page, 'summary' => ['average' => $average, 'total' => $total, 'distribution' => $distribution]]);
    }

    /**
     * City and country only, from the default saved address or else the latest order.
     * The rest of the address is private and must never reach this public list.
     *
     * @return array{customer_city: ?string, customer_country: ?string}
     */
    private function reviewerLocation(?Customer $customer): array
    {
        $address = $customer?->addresses->first()?->address ?? $customer?->orders->first()?->shipping_address ?? [];

        return [
            'customer_city' => trim((string) ($address['city'] ?? '')) ?: null,
            'customer_country' => strtoupper(trim((string) ($address['country'] ?? ''))) ?: null,
        ];
    }

    public function review(EngagementRequest $r, string $slug, CatalogService $catalog): JsonResponse
    {
        $c = $r->attributes->get('store_customer');
        $p = $catalog->query($c->workspace_id, ['selling_mode' => 'all'])->where('slug', $slug)->firstOrFail();
        abort_unless($this->hasConfirmedPurchase($c, $p->id), 403, 'Only customers with a confirmed or delivered order of this product can review it.');
        $keys = ['workspace_id' => $c->workspace_id, 'customer_id' => $c->id, 'product_id' => $p->id];
        $existing = ProductReview::query()->where($keys)->first(['id', 'media', 'fit_feedback', 'fit_size']);
        $current = collect($existing?->media ?? []);
        $keep = $current->whereIn('path', (array) $r->validated('keep_media', []))->values();
        $added = collect($r->file('media', []))->map(fn ($file): array => [
            'path' => $file->store('reviews/'.$c->workspace_id, 'public'),
            'type' => str_starts_with((string) $file->getMimeType(), 'video/') ? 'video' : 'image',
        ]);
        $removed = $current->pluck('path')->diff($keep->pluck('path'))->filter()->all();
        if ($removed !== []) {
            Storage::disk('public')->delete($removed);
        }
        $media = $keep->concat($added)->values()->all();

        $review = ProductReview::query()->updateOrCreate($keys, [
            'rating' => $r->validated('rating'),
            'body' => $r->validated('body'),
            'media' => $media === [] ? null : $media,
            'status' => 'pending',
            ...$this->fitAnswer($r, $existing, $this->boughtSizes($c, $p->id)),
        ]);

        return response()->json(['data' => [...$review->only(['id', 'rating', 'body', 'status', 'fit_feedback', 'fit_size']), 'media' => $this->mediaPayload($review)]], 201);
    }

    public function reviewEligibility(Request $r, string $slug, CatalogService $catalog): JsonResponse
    {
        $c = $r->attributes->get('store_customer');
        $p = $catalog->query($c->workspace_id, ['selling_mode' => 'all'])->where('slug', $slug)->firstOrFail();
        $existing = ProductReview::query()->where('workspace_id', $c->workspace_id)->where('customer_id', $c->id)->where('product_id', $p->id)->first(['rating', 'body', 'status', 'media', 'fit_feedback', 'fit_size']);

        return response()->json(['data' => ['can_review' => $this->hasConfirmedPurchase($c, $p->id), 'sizes' => $this->boughtSizes($c, $p->id), 'review' => $existing ? [...$existing->only(['rating', 'body', 'status', 'fit_feedback', 'fit_size']), 'media' => $this->mediaPayload($existing)] : null]]);
    }

    /**
     * Attached files with their stored path, so an edit can say which ones to keep.
     *
     * @return list<array{type: string, url: string, path: string}>
     */
    private function mediaPayload(ProductReview $review): array
    {
        return collect($review->media ?? [])->filter(fn ($m): bool => is_array($m) && filled($m['path'] ?? null))
            ->map(fn (array $m): array => ['type' => ($m['type'] ?? 'image') === 'video' ? 'video' : 'image', 'url' => Storage::disk('public')->url($m['path']), 'path' => $m['path']])
            ->values()->all();
    }

    /**
     * The fit answer to save. App versions that do not know the question leave a saved answer alone.
     *
     * @param  list<string>  $bought
     * @return array{fit_feedback?: ?string, fit_size?: ?string, fit_feedback_at?: mixed}
     */
    private function fitAnswer(EngagementRequest $r, ?ProductReview $existing, array $bought): array
    {
        if (! $r->has('fit_feedback')) {
            return [];
        }
        $answer = $r->validated('fit_feedback');
        $size = $r->validated('fit_size');
        $size = $answer === null ? null : (in_array($size, $bought, true) ? $size : (count($bought) === 1 ? $bought[0] : null));
        // Editing only the text must not make an old answer count as a new one.
        if ($existing && $existing->fit_feedback === $answer && $existing->fit_size === $size) {
            return [];
        }

        return ['fit_feedback' => $answer, 'fit_size' => $size, 'fit_feedback_at' => $answer === null ? null : now()];
    }

    /**
     * Sizes of this product the customer has bought, in the product's own order.
     *
     * @return list<string>
     */
    private function boughtSizes(Customer $customer, int $productId): array
    {
        return ProductVariant::query()
            ->where('product_id', $productId)
            ->whereNotNull('size')->where('size', '!=', '')
            ->whereIn('id', OrderItem::query()->select('variant_id')->whereIn('order_id', Order::query()->select('id')
                ->where('workspace_id', $customer->workspace_id)
                ->where('contact_id', $customer->contact_id)
                ->whereIn('status', Order::REVIEWABLE_STATUSES)))
            ->orderBy('id')->pluck('size')->unique()->values()->all();
    }

    /**
     * Only buyers whose order containing this product is confirmed or delivered may rate it.
     */
    private function hasConfirmedPurchase($customer, int $productId): bool
    {
        return Order::query()
            ->where('workspace_id', $customer->workspace_id)
            ->where('contact_id', $customer->contact_id)
            ->whereIn('status', Order::REVIEWABLE_STATUSES)
            ->whereHas('items.variant', fn ($q) => $q->where('product_id', $productId))
            ->exists();
    }

    public function blogs(Request $r): JsonResponse
    {
        return response()->json(['data' => $this->content($r, 'blog')->paginate(12)]);
    }

    public function blog(Request $r, string $slug): JsonResponse
    {
        return response()->json(['data' => $this->content($r, 'blog')->where('slug', $slug)->firstOrFail()]);
    }

    public function faqs(Request $r): JsonResponse
    {
        return response()->json(['data' => $this->content($r, 'faq')->get()]);
    }

    private function content(Request $r, string $type): Builder
    {
        return StorefrontContent::query()->where('workspace_id', $r->attributes->get('store_workspace')->id)->where('type', $type)->where('published_at', '<=', now())->latest();
    }

    public function contact(EngagementRequest $r): JsonResponse
    {
        $workspace = $r->attributes->get('store_workspace');
        $payload = $r->validated();

        StorefrontContent::query()->create([
            'workspace_id' => $workspace->id,
            'type' => 'contact',
            'slug' => (string) Str::uuid(),
            'data' => $payload,
        ]);

        rescue(function () use ($workspace, $payload): void {
            $owner = $workspace->owner;
            if ($owner) {
                SystemNotification::query()->create([
                    'type' => 'storefront.contact_inquiry',
                    'notifiable_type' => get_class($owner),
                    'notifiable_id' => $owner->id,
                    'data' => [
                        'title' => 'New Storefront Inquiry: '.($payload['subject'] ?? 'General Inquiry'),
                        'message' => ($payload['name'] ?? 'Customer').' sent a message: '.Str::limit($payload['message'] ?? '', 100),
                        'customer_name' => $payload['name'] ?? '',
                        'customer_email' => $payload['email'] ?? '',
                        'subject' => $payload['subject'] ?? 'General Inquiry',
                        'action_url' => route('user.commerce.storefront.index').'?tab=inquiries#inquiries',
                        'icon' => 'ph ph-chats-circle',
                    ],
                ]);
            }
        }, report: false);

        return response()->json(['data' => ['success' => true]], 201);
    }

    public function newsletter(EngagementRequest $r): JsonResponse
    {
        StorefrontContent::query()->updateOrCreate(['workspace_id' => $r->attributes->get('store_workspace')->id, 'type' => 'subscriber', 'slug' => hash('sha256', strtolower($r->validated('email')))], ['data' => ['email' => strtolower($r->validated('email')), 'consented_at' => now()->toIso8601String()]]);

        return response()->json(['data' => ['success' => true]]);
    }
}
