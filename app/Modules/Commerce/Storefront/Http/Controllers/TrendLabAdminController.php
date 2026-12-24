<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Commerce\Storefront\Http\Requests\TrendLabAdminRequest;
use App\Modules\Commerce\Storefront\Models\TrendIdea;
use App\Modules\Commerce\Storefront\Services\TrendLabService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TrendLabAdminController extends Controller
{
    public function __construct(private WorkspaceResolver $workspaces, private TrendLabService $lab, private StorefrontUrl $urls) {}

    public function index(TrendLabAdminRequest $r): View
    {
        $w = $this->workspace($r);
        $counts = TrendIdea::query()->where('workspace_id', $w)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $list = $r->validated('list') ?: (($counts[TrendIdea::PENDING] ?? 0) > 0 ? TrendIdea::PENDING : TrendIdea::PUBLISHED);
        $stage = $list === TrendIdea::PUBLISHED ? $r->validated('stage') : null;

        return view('commerce::user.trend-lab.index', [
            'enabled' => $this->lab->enabled($w),
            'publicUrl' => $this->urls->path($w, 'trend-lab'),
            'counts' => $counts,
            'list' => $list,
            'stage' => $stage,
            'ideas' => $this->lab->withDemand(TrendIdea::query())->where('workspace_id', $w)->where('status', $list)
                ->when($stage, fn ($q) => $q->where('stage', $stage))
                ->when($list === TrendIdea::PUBLISHED, fn ($q) => $q->orderByDesc('sets')->orderByDesc('votes'))
                ->latest('id')->with('customer.contact')->paginate(20)->withQueryString(),
        ]);
    }

    public function settings(TrendLabAdminRequest $r): RedirectResponse
    {
        $this->lab->setEnabled($this->workspace($r), $r->boolean('enabled'));

        return back()->with('success', $r->boolean('enabled') ? __('Trend Lab is open. Your store shows it within a minute.') : __('Trend Lab is closed. Your ideas are kept.'));
    }

    public function create(Request $r): View
    {
        return view('commerce::user.trend-lab.create');
    }

    public function store(TrendLabAdminRequest $r): RedirectResponse
    {
        $idea = $this->lab->publishDesign($this->workspace($r), $r->validated(), $r->file('photos', []));

        return redirect()->route('user.commerce.trend-lab.show', $idea->id)->with('success', __('Your design is open for votes.'));
    }

    public function show(TrendLabAdminRequest $r, int $id): View
    {
        $idea = $this->idea($r, $id)->load(['customer.contact', 'product', 'updates' => fn ($q) => $q->latest('id')]);

        return view('commerce::user.trend-lab.show', [
            'idea' => $idea,
            'demand' => $this->lab->demand($idea),
            'publicUrl' => $this->urls->path($idea->workspace_id, 'trend-lab/'.$idea->id),
        ]);
    }

    public function update(TrendLabAdminRequest $r, int $id): RedirectResponse
    {
        $this->lab->update($this->idea($r, $id), $r->validated(), $r->file('photos', []));

        return back()->with('success', __('Idea saved.'));
    }

    public function status(TrendLabAdminRequest $r, int $id): RedirectResponse
    {
        $this->lab->setStatus($this->idea($r, $id), $r->validated('status'));

        return back()->with('success', $r->validated('status') === TrendIdea::PUBLISHED ? __('The idea is now open for votes.') : __('The idea is no longer on your store.'));
    }

    public function advance(TrendLabAdminRequest $r, int $id): RedirectResponse
    {
        $idea = $this->idea($r, $id);
        abort_unless($idea->status === TrendIdea::PUBLISHED, 422, __('Approve the idea first.'));
        $this->lab->advance($idea, $r->validated('stage'), $r->validated('message'), $r->boolean('notify'), $r->user()->id);

        return back()->with('success', $r->boolean('notify') ? __('Saved. Interested customers are being told.') : __('Saved.'));
    }

    /** Only an idea that was taken down can be deleted, so its votes are not lost by accident. */
    public function destroy(TrendLabAdminRequest $r, int $id): RedirectResponse
    {
        $idea = $this->idea($r, $id);
        abort_unless($idea->status === TrendIdea::HIDDEN, 422, __('Take the idea down first.'));
        $idea->delete();

        return redirect()->route('user.commerce.trend-lab.index')->with('success', __('Idea deleted.'));
    }

    private function idea(Request $r, int $id): TrendIdea
    {
        return TrendIdea::query()->where('workspace_id', $this->workspace($r))->findOrFail($id);
    }

    private function workspace(Request $r): int
    {
        return $this->workspaces->current($r->user())->id;
    }
}
