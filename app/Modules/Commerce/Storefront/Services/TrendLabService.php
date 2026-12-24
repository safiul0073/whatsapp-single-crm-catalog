<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderItem;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Commerce\Storefront\Jobs\NotifyTrendLabCustomers;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Modules\Commerce\Storefront\Models\TrendIdea;
use App\Modules\Commerce\Storefront\Models\TrendInterest;
use App\Modules\Commerce\Storefront\Models\TrendUpdate;
use GdImage;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Trend Lab: customers suggest what to make next, vote and say how much they would buy, and the
 * store takes an idea through sampling and production. Interest is always kept apart from orders.
 */
class TrendLabService
{
    public const PER_PAGE = 12;

    public const MAX_PHOTOS = 4;

    /** Ideas one customer can have waiting for approval. */
    public const MAX_PENDING = 5;

    /** Larger photos would need more memory than a normal server gives a request. */
    public const MAX_PIXELS = 16_000_000;

    private const PHOTO_SIDE = 1600;

    public function __construct(private StorefrontUrl $urls, private ReferralNotifier $notifier) {}

    public function enabled(int $workspaceId): bool
    {
        return (bool) data_get(StorefrontSetting::query()->where('workspace_id', $workspaceId)->first()?->config, 'trend_lab.enabled', false);
    }

    public function setEnabled(int $workspaceId, bool $enabled): void
    {
        $setting = StorefrontSetting::query()->firstOrNew(['workspace_id' => $workspaceId]);
        $setting->config = [...(array) ($setting->config ?? []), 'trend_lab' => ['enabled' => $enabled]];
        $setting->save();
        CmsService::forgetSettingsCache($workspaceId);
        RevalidateStorefront::dispatchAfterResponse($workspaceId, ['cms/settings']);
    }

    /**
     * Ideas on the public page, or with $mine the customer's own, whatever their state.
     *
     * @param  array{kind?: ?string, stage?: ?string, sort?: ?string, mine?: bool}  $filters
     */
    public function page(int $workspaceId, ?Customer $customer, array $filters): LengthAwarePaginator
    {
        $mine = (bool) ($filters['mine'] ?? false);

        return $this->withDemand(TrendIdea::query())
            ->where('workspace_id', $workspaceId)
            ->when($mine, fn (Builder $q) => $q->where('customer_id', $customer?->id ?? 0), fn (Builder $q) => $q->where('status', TrendIdea::PUBLISHED))
            ->when($filters['kind'] ?? null, fn (Builder $q, string $kind) => $q->where('kind', $kind))
            ->when($filters['stage'] ?? null, fn (Builder $q, string $stage) => $q->where('stage', $stage))
            ->when(! $mine && ($filters['sort'] ?? null) !== 'new', fn (Builder $q) => $q->orderByDesc('votes')->orderByDesc('sets'))
            ->latest('id')
            ->with($this->publicRelations($customer))
            ->paginate(self::PER_PAGE)
            ->through(fn (TrendIdea $idea): array => $this->payload($idea, $customer));
    }

    /** A published idea, or the customer's own one. */
    public function find(int $workspaceId, int $id, ?Customer $customer): TrendIdea
    {
        return $this->withDemand(TrendIdea::query())
            ->where('workspace_id', $workspaceId)
            ->where(fn (Builder $q) => $q->where('status', TrendIdea::PUBLISHED)->when($customer, fn (Builder $q) => $q->orWhere('customer_id', $customer->id)))
            ->with($this->publicRelations($customer))
            ->findOrFail($id);
    }

    /**
     * What the public pages may know: totals and a first name, never who wants how much.
     *
     * @return array<string, mixed>
     */
    public function payload(TrendIdea $idea, ?Customer $customer, bool $withUpdates = false): array
    {
        $own = $customer ? $idea->interests->firstWhere('customer_id', $customer->id) : null;
        $product = $idea->product;
        $onSale = $product && $product->status === 'active' && $product->visibility === 'published';

        return [
            'id' => $idea->id,
            'kind' => $idea->kind,
            'title' => $idea->title,
            'description' => $idea->description,
            'color' => $idea->color,
            'season' => $idea->season,
            'season_year' => $idea->season_year,
            'photos' => $idea->photoUrls(),
            'status' => $idea->status,
            'stage' => $idea->stage,
            'open' => $idea->isOpen(),
            'by_store' => $idea->kind === TrendIdea::DESIGN,
            'suggested_by' => $idea->suggestedBy(),
            'mine' => $customer !== null && $idea->customer_id === $customer->id,
            'votes' => (int) $idea->votes,
            'sets' => (int) $idea->sets,
            'interested' => (int) $idea->interested,
            'product' => $onSale ? ['name' => $product->name, 'slug' => $product->slug] : null,
            'my_interest' => $own ? ['voted' => $own->voted, 'sets' => $own->sets, 'target_price' => $own->target_price] : null,
            'created_at' => $idea->created_at?->toIso8601String(),
            ...($withUpdates ? ['updates' => $idea->updates()->oldest('id')->get()->map(fn (TrendUpdate $update): array => [
                'stage' => $update->stage, 'message' => $update->message, 'created_at' => $update->created_at?->toIso8601String(),
            ])->all()] : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, UploadedFile>  $photos
     */
    public function suggest(Customer $customer, array $data, array $photos): TrendIdea
    {
        $waiting = TrendIdea::query()->where('customer_id', $customer->id)->where('status', TrendIdea::PENDING)->count();
        if ($waiting >= self::MAX_PENDING) {
            throw ValidationException::withMessages(['title' => __('You already have :count ideas waiting for approval. We will look at those first.', ['count' => $waiting])]);
        }
        $idea = $this->create([
            ...$this->details($data),
            'workspace_id' => $customer->workspace_id,
            'customer_id' => $customer->id,
            'kind' => $data['kind'],
            'status' => TrendIdea::PENDING,
        ], $photos, function (TrendIdea $idea) use ($customer, $data): void {
            $this->saveInterest($idea, $customer, ['voted' => true, ...$this->amounts($customer->workspace_id, $data)]);
        });
        $this->notifier->owner($customer->workspace_id, __('New Trend Lab idea'), __(':name suggested “:title”.', ['name' => $customer->contact?->name ?: __('A customer'), 'title' => $idea->title]), route('user.commerce.trend-lab.show', $idea->id));

        return $idea;
    }

    /**
     * A design from the store itself, open for votes at once.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, UploadedFile>  $photos
     */
    public function publishDesign(int $workspaceId, array $data, array $photos): TrendIdea
    {
        return $this->create([
            ...$this->details($data),
            'workspace_id' => $workspaceId,
            'kind' => TrendIdea::DESIGN,
            'pieces_per_set' => $data['pieces_per_set'] ?? null,
            'status' => TrendIdea::PUBLISHED,
            'published_at' => now(),
        ], $photos);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, UploadedFile>  $photos
     */
    public function update(TrendIdea $idea, array $data, array $photos): void
    {
        $keep = array_values(array_intersect($idea->photos ?? [], (array) ($data['keep_photos'] ?? [])));
        if (count($keep) + count($photos) > self::MAX_PHOTOS) {
            throw ValidationException::withMessages(['photos' => __('Use up to :count photos.', ['count' => self::MAX_PHOTOS])]);
        }
        $removed = array_diff($idea->photos ?? [], $keep);
        $productId = $this->productId($idea->workspace_id, $data['product'] ?? null);
        $added = $this->storePhotos($idea->workspace_id, $photos);
        try {
            $idea->update([...$this->details($data), 'pieces_per_set' => $data['pieces_per_set'] ?? null, 'product_id' => $productId, 'photos' => [...$keep, ...$added]]);
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($added);

            throw $exception;
        }
        Storage::disk('public')->delete($removed);
    }

    public function setStatus(TrendIdea $idea, string $status): void
    {
        $firstTime = $status === TrendIdea::PUBLISHED && $idea->published_at === null;
        $idea->update(['status' => $status, 'published_at' => $firstTime ? now() : $idea->published_at]);
        if ($firstTime && $idea->customer_id) {
            $this->notifier->customer($idea->workspace_id, $idea->customer_id, __('Your idea is in the Trend Lab'), __('“:title” is now open for votes. Share it with other shop owners: :url', [
                'title' => $idea->title, 'url' => $this->urls->path($idea->workspace_id, 'trend-lab/'.$idea->id),
            ]), ['type' => 'trend_idea', 'trend_idea_id' => (string) $idea->id], optional: true);
        }
    }

    /** Moves a published idea to a stage, or posts news without moving it. */
    public function advance(TrendIdea $idea, string $stage, ?string $message, bool $notify, int $userId): TrendUpdate
    {
        $update = DB::transaction(function () use ($idea, $stage, $message, $notify, $userId): TrendUpdate {
            $idea->update(['stage' => $stage]);

            return $idea->updates()->create(['workspace_id' => $idea->workspace_id, 'user_id' => $userId, 'stage' => $stage, 'message' => $message, 'notified' => $notify]);
        });
        if ($notify) {
            NotifyTrendLabCustomers::dispatch($update->id);
        }

        return $update;
    }

    public function vote(TrendIdea $idea, Customer $customer, bool $voted): void
    {
        $this->mustBeOpen($idea);
        $this->saveInterest($idea, $customer, ['voted' => $voted]);
    }

    /**
     * @param  array<string, mixed>  $data  empty amounts take the interest back
     */
    public function interest(TrendIdea $idea, Customer $customer, array $data): void
    {
        $this->mustBeOpen($idea);
        $this->saveInterest($idea, $customer, $this->amounts($customer->workspace_id, $data));
    }

    /**
     * Interest per customer beside what was really ordered of the linked product since the idea went up.
     *
     * @return array<string, mixed>
     */
    public function demand(TrendIdea $idea): array
    {
        $interests = $idea->interests()->with('customer.contact')->orderByDesc('sets')->orderBy('id')->get();
        $prices = $interests->whereNotNull('target_price')->groupBy('currency')->map(function (Collection $group): array {
            $minor = $group->map(fn (TrendInterest $interest): int => OrderMoney::minor($interest->target_price));

            return ['low' => OrderMoney::decimal((int) $minor->min()), 'average' => OrderMoney::decimal(intdiv((int) $minor->sum(), $minor->count())), 'high' => OrderMoney::decimal((int) $minor->max())];
        })->all();
        $orders = $idea->product_id && $idea->published_at ? OrderItem::query()
            ->join('commerce_orders', 'commerce_orders.id', '=', 'commerce_order_items.order_id')
            ->join('commerce_product_variants', 'commerce_product_variants.id', '=', 'commerce_order_items.variant_id')
            ->where('commerce_order_items.workspace_id', $idea->workspace_id)
            ->where('commerce_product_variants.product_id', $idea->product_id)
            ->whereIn('commerce_orders.status', Order::REVIEWABLE_STATUSES)
            ->whereNull('commerce_orders.deleted_at')
            ->where('commerce_orders.created_at', '>=', $idea->published_at)
            ->toBase()->get(['commerce_orders.id', 'commerce_orders.contact_id', 'commerce_order_items.quantity']) : collect();
        $pieces = (int) $orders->sum('quantity');

        return [
            'interests' => $interests,
            'votes' => $interests->where('voted', true)->count(),
            'sets' => (int) $interests->sum('sets'),
            'interested' => $interests->whereNotNull('sets')->count(),
            'prices' => $prices,
            'orders' => $orders->pluck('id')->unique()->count(),
            'pieces' => $pieces,
            'ordered_sets' => $idea->pieces_per_set ? intdiv($pieces, $idea->pieces_per_set) : null,
            'pieces_by_contact' => $orders->whereNotNull('contact_id')->groupBy('contact_id')->map(fn ($items): int => (int) $items->sum('quantity'))->all(),
        ];
    }

    public function withDemand(Builder $query): Builder
    {
        return $query->select('commerce_trend_ideas.*')->withCount([
            'interests as votes' => fn (Builder $q) => $q->where('voted', true),
            'interests as interested' => fn (Builder $q) => $q->whereNotNull('sets'),
        ])->withSum('interests as sets', 'sets');
    }

    public function currency(int $workspaceId): string
    {
        return StoreOrderSetting::forWorkspace($workspaceId)->currency;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function publicRelations(?Customer $customer): array
    {
        return ['customer.contact', 'product', 'interests' => fn ($q) => $q->where('customer_id', $customer?->id ?? 0)];
    }

    private function mustBeOpen(TrendIdea $idea): void
    {
        abort_unless($idea->isOpen(), 422, __('This idea no longer takes votes.'));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{sets: ?int, target_price: ?string, currency: ?string}
     */
    private function amounts(int $workspaceId, array $data): array
    {
        $price = $data['target_price'] ?? null;

        return ['sets' => isset($data['sets']) ? (int) $data['sets'] : null, 'target_price' => $price, 'currency' => $price !== null ? $this->currency($workspaceId) : null];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function saveInterest(TrendIdea $idea, Customer $customer, array $values): void
    {
        $interest = TrendInterest::query()->updateOrCreate(['idea_id' => $idea->id, 'customer_id' => $customer->id], ['workspace_id' => $idea->workspace_id, ...$values]);
        if (! $interest->voted && $interest->sets === null && $interest->target_price === null) {
            $interest->delete();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function details(array $data): array
    {
        return [
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'color' => $data['color'] ?? null,
            'season' => $data['season'] ?? null,
            'season_year' => isset($data['season']) ? ($data['season_year'] ?? null) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<int, UploadedFile>  $photos
     */
    private function create(array $values, array $photos, ?callable $after = null): TrendIdea
    {
        $paths = $this->storePhotos($values['workspace_id'], $photos);
        try {
            return DB::transaction(function () use ($values, $paths, $after): TrendIdea {
                $idea = TrendIdea::query()->create([...$values, 'photos' => $paths])->refresh();
                if ($after) {
                    $after($idea);
                }

                return $idea;
            });
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($paths);

            throw $exception;
        }
    }

    /** Finds the product a member of staff typed as a store link, slug or SKU. */
    private function productId(int $workspaceId, ?string $input): ?int
    {
        $input = trim((string) $input);
        if ($input === '') {
            return null;
        }
        $key = StorefrontUrl::productSlugFromUrl($input) ?? $input;
        $id = Product::query()->where('workspace_id', $workspaceId)->where(fn (Builder $q) => $q->where('slug', $key)->orWhere('sku', $key))->value('id');
        if (! $id) {
            throw ValidationException::withMessages(['product' => __('No product found. Paste its store link or type its SKU.')]);
        }

        return (int) $id;
    }

    /**
     * Saves smaller copies without the camera details, which can hold the place a photo was taken.
     *
     * @param  array<int, UploadedFile>  $photos
     * @return list<string>
     */
    private function storePhotos(int $workspaceId, array $photos): array
    {
        $paths = [];
        foreach (array_values($photos) as $i => $photo) {
            $image = @imagecreatefromstring((string) $photo->get());
            if (! $image) {
                Storage::disk('public')->delete($paths);

                throw ValidationException::withMessages(['photos.'.$i => __('This photo could not be read. Try another one.')]);
            }
            $image = $this->upright($image, $photo);
            $longest = max(imagesx($image), imagesy($image));
            if ($longest > self::PHOTO_SIDE) {
                $image = imagescale($image, max(1, (int) round(imagesx($image) * self::PHOTO_SIDE / $longest)), max(1, (int) round(imagesy($image) * self::PHOTO_SIDE / $longest))) ?: $image;
            }
            imagepalettetotruecolor($image);
            imagesavealpha($image, true);
            ob_start();
            imagewebp($image, null, 82);
            $path = 'trend-lab/'.$workspaceId.'/'.Str::random(40).'.webp';
            Storage::disk('public')->put($path, (string) ob_get_clean());
            $paths[] = $path;
        }

        return $paths;
    }

    /** Phones store a turned photo with a note instead of turning it; the note is lost on saving. */
    private function upright(GdImage $image, UploadedFile $photo): GdImage
    {
        if (! function_exists('exif_read_data') || $photo->getMimeType() !== 'image/jpeg') {
            return $image;
        }
        $angle = match ((int) ((@exif_read_data($photo->getRealPath()) ?: [])['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        return $angle ? (imagerotate($image, $angle, 0) ?: $image) : $image;
    }
}
