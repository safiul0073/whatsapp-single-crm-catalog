<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Storefront\Http\Requests\SmartFitAdminRequest;
use App\Modules\Commerce\Storefront\Services\SmartFitFeedbackService;
use App\Modules\Commerce\Storefront\Services\SmartFitService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class SmartFitAdminController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(private WorkspaceResolver $workspaces, private SmartFitService $smartFit, private SmartFitFeedbackService $feedback) {}

    public function index(SmartFitAdminRequest $r): View
    {
        $w = $this->workspace($r);
        $tab = $r->validated('tab') ?: 'products';

        return view('commerce::user.smart-fit.index', [
            'enabled' => StoreFeatures::smartFitEnabled($w),
            'tab' => $tab,
            ...match ($tab) {
                'rules' => ['settings' => $this->smartFit->settings($w), 'products' => $this->lists($w)['ready']->sortBy('name')->values()],
                'feedback' => ['rows' => $this->feedback->page($w)->withQueryString()],
                default => $this->products($r, $w),
            },
        ]);
    }

    public function settings(SmartFitAdminRequest $r): RedirectResponse
    {
        $this->smartFit->saveSettings($this->workspace($r), ['enabled' => $r->boolean('enabled')]);

        return back()->with('success', $r->boolean('enabled') ? __('Find My Size is on. Your store shows it within a minute.') : __('Find My Size is off.'));
    }

    public function rules(SmartFitAdminRequest $r): RedirectResponse
    {
        $this->smartFit->saveSettings($this->workspace($r), $r->numbers());

        return back()->with('success', __('Rules saved. New suggestions use them right away.'));
    }

    public function reset(SmartFitAdminRequest $r): RedirectResponse
    {
        $this->smartFit->resetSettings($this->workspace($r));

        return back()->with('success', __('The original rules are back.'));
    }

    /** Tries the saved rules on a made-up body. Nothing is kept. */
    public function test(SmartFitAdminRequest $r): RedirectResponse
    {
        $product = $this->product($r, $r->integer('product_id'));
        if (! $this->smartFit->ready($product)) {
            return back()->withInput()->withErrors(['product_id' => __('This product is not ready for Smart Fit.')]);
        }

        return back()->withInput()->with('smart_fit_test', $this->smartFit->recommend($product, $r->validated()));
    }

    /** Applies what the product's buyers say, when enough of them agree. */
    public function adjust(SmartFitAdminRequest $r, int $product): RedirectResponse
    {
        return $this->feedback->apply($this->product($r, $product))
            ? back()->with('success', __('Applied. Counting starts again from the next answers.'))
            : back()->with('error', __('There is nothing to apply for this product now.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function products(SmartFitAdminRequest $r, int $workspaceId): array
    {
        $lists = $this->lists($workspaceId);
        $list = $r->validated('list') ?: ($lists->search(fn (Collection $products): bool => $products->isNotEmpty()) ?: 'attention');
        $page = LengthAwarePaginator::resolveCurrentPage();
        $products = new LengthAwarePaginator($lists[$list]->forPage($page, self::PER_PAGE)->values(), $lists[$list]->count(), self::PER_PAGE, $page, ['path' => $r->url(), 'query' => $r->query()]);
        $products->load('primaryMedia');

        return [
            'list' => $list,
            'counts' => $lists->map->count(),
            'products' => $products,
            'issues' => $products->mapWithKeys(fn (Product $product): array => [$product->id => array_map($this->smartFit->issueText(...), $this->smartFit->issues($product))]),
        ];
    }

    /**
     * Every active product that comes in sizes, sorted by what it needs.
     *
     * @return Collection<string, Collection<int, Product>>
     */
    private function lists(int $workspaceId): Collection
    {
        $grouped = Product::query()->where('workspace_id', $workspaceId)->where('status', 'active')
            ->whereHas('options', fn (Builder $q) => $q->where('code', 'size')->has('values', '>=', 2))
            ->with('options.values')
            ->latest('id')
            ->get(['id', 'workspace_id', 'name', 'sku', 'size_chart', 'smart_fit', 'primary_media_id'])
            ->groupBy(fn (Product $product): string => match (true) {
                ! $this->smartFit->productSettings($product)['enabled'] => 'off',
                $product->size_chart === null => 'missing',
                $this->smartFit->issues($product) !== [] => 'attention',
                default => 'ready',
            });

        return collect(SmartFitAdminRequest::LISTS)->mapWithKeys(fn (string $list): array => [$list => $grouped->get($list, new EloquentCollection)]);
    }

    private function product(Request $r, int $id): Product
    {
        return Product::query()->where('workspace_id', $this->workspace($r))->findOrFail($id);
    }

    private function workspace(Request $r): int
    {
        return $this->workspaces->current($r->user())->id;
    }
}
