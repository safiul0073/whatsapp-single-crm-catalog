<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Storefront\Models\ProductReview;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What buyers say about a product's fit. The answers lead to a suggested adjustment that the
 * owner applies; nothing changes by itself.
 */
class SmartFitFeedbackService
{
    public const PER_PAGE = 20;

    /** How far one applied suggestion moves a product, in sizes. */
    private const STEP = 0.5;

    public function __construct(private SmartFitService $smartFit) {}

    /**
     * Products with fit answers, most answers first.
     */
    public function page(int $workspaceId): LengthAwarePaginator
    {
        $answers = $this->answers($workspaceId);
        $page = Product::query()
            ->where('workspace_id', $workspaceId)
            ->whereIn('id', (clone $answers)->select('product_id'))
            ->orderByDesc((clone $answers)->selectRaw('COUNT(*)')->whereColumn('product_id', 'commerce_products.id'))
            ->orderBy('id')
            ->with('primaryMedia')
            ->paginate(self::PER_PAGE);
        $rows = (clone $answers)->whereIn('product_id', $page->pluck('id'))->get(['product_id', 'fit_feedback', 'fit_size', 'fit_feedback_at'])->groupBy('product_id');

        return $page->through(fn (Product $product): array => $this->report($product, $rows[$product->id]));
    }

    /**
     * Moves the product's suggestions as its buyers' answers say. Returns false when nothing is due.
     */
    public function apply(Product $product): bool
    {
        $suggestion = $this->suggestion($product, $this->answers($product->workspace_id)->where('product_id', $product->id)->get(['fit_feedback', 'fit_feedback_at']));
        if (! $suggestion) {
            return false;
        }
        // Answers given so far described the old suggestion, so counting starts again.
        $product->update(['smart_fit' => [...(array) $product->smart_fit, 'shift' => $suggestion['to'], 'adjusted_at' => now()->toIso8601String()]]);

        return true;
    }

    /**
     * What shoppers may read on the product page, or null while there are too few approved answers.
     */
    public function publicVerdict(Product $product): ?string
    {
        $counts = $this->answers($product->workspace_id)->where('product_id', $product->id)->where('status', 'approved')
            ->selectRaw('fit_feedback, COUNT(*) as total')->groupBy('fit_feedback')->pluck('total', 'fit_feedback');
        if ($counts->sum() < (int) config('smart_fit.public_replies')) {
            return null;
        }
        // "Most buyers say" needs more than half of them.
        $top = $counts->search(fn (int|string $total): bool => (int) $total * 2 > $counts->sum());

        return match ($top) {
            'too_small' => 'runs_small',
            'too_large' => 'runs_large',
            'true_to_size' => 'true_to_size',
            default => null,
        };
    }

    /**
     * @param  Collection<int, ProductReview>  $answers
     * @return array{product: Product, total: int, counts: array<string, int>, sizes: list<array{size: ?string, counts: array<string, int>}>, shift: float, suggestion: ?array<string, mixed>}
     */
    private function report(Product $product, Collection $answers): array
    {
        return [
            'product' => $product,
            'total' => $answers->count(),
            'counts' => $this->counts($answers),
            'sizes' => $answers->groupBy('fit_size')->sortKeysUsing('strnatcasecmp')
                ->map(fn (Collection $group): array => ['size' => $group->first()->fit_size, 'counts' => $this->counts($group)])->values()->all(),
            'shift' => $this->smartFit->productSettings($product)['shift'],
            'suggestion' => $this->suggestion($product, $answers),
        ];
    }

    /**
     * @param  Collection<int, ProductReview>  $answers
     * @return array{answer: string, percent: int, replies: int, from: float, to: float}|null
     */
    private function suggestion(Product $product, Collection $answers): ?array
    {
        $rules = $this->smartFit->settings($product->workspace_id)['feedback'];
        $own = $this->smartFit->productSettings($product);
        $since = $own['adjusted_at'] ? CarbonImmutable::parse($own['adjusted_at']) : null;
        $recent = $since ? $answers->filter(fn (ProductReview $r): bool => $r->fit_feedback_at?->gt($since) ?? false) : $answers;
        if ($recent->isEmpty() || $recent->count() < $rules['min_replies']) {
            return null;
        }
        foreach (['too_small' => self::STEP, 'too_large' => -self::STEP] as $answer => $move) {
            $percent = $recent->where('fit_feedback', $answer)->count() * 100 / $recent->count();
            $to = max(-SmartFitService::MAX_SHIFT, min(SmartFitService::MAX_SHIFT, $own['shift'] + $move));
            if ($percent >= $rules['agree_percent'] && $to !== $own['shift']) {
                return ['answer' => $answer, 'percent' => (int) round($percent), 'replies' => $recent->count(), 'from' => $own['shift'], 'to' => $to];
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, ProductReview>  $answers
     * @return array<string, int>
     */
    private function counts(Collection $answers): array
    {
        return collect(ProductReview::FIT_FEEDBACK)->mapWithKeys(fn (string $answer): array => [$answer => $answers->where('fit_feedback', $answer)->count()])->all();
    }

    private function answers(int $workspaceId): Builder
    {
        return ProductReview::query()->where('workspace_id', $workspaceId)->where('status', '!=', 'rejected')->whereNotNull('fit_feedback');
    }
}
