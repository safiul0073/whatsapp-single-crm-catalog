<?php

namespace App\Modules\Manufacturing\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\Manufacturing\Services\InquiryService;
use App\Modules\Manufacturing\Services\ManufacturingRoleService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Manager overview and, for merchandisers, their own queue: the same page scoped by what
 * the member may see.
 */
class DashboardController extends Controller
{
    public function __construct(private WorkspaceResolver $workspaces, private InquiryService $inquiries, private ManufacturingRoleService $roles) {}

    public function __invoke(Request $request): View
    {
        $workspace = $this->workspaces->current($request->user());
        abort_unless($workspace, 404);
        $user = $request->user();
        $visible = fn () => Inquiry::query()->visibleTo($user, $workspace->id);
        $counts = $visible()->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $decided = (int) ($counts[Inquiry::ACCEPTED] ?? 0) + (int) ($counts[Inquiry::REJECTED] ?? 0);
        $seesAll = $user->can('manufacturing.inquiries.view_all');

        $workload = $seesAll
            ? $this->roles->merchandisers($workspace)->map(fn ($member): array => [
                'name' => $member->name,
                'id' => $member->id,
                'open' => Inquiry::query()->where('workspace_id', $workspace->id)->where('assigned_to', $member->id)->whereIn('status', Inquiry::OPEN_STATUSES)->count(),
                'quoted' => Inquiry::query()->where('workspace_id', $workspace->id)->where('assigned_to', $member->id)->where('status', Inquiry::QUOTED)->count(),
                'accepted' => Inquiry::query()->where('workspace_id', $workspace->id)->where('assigned_to', $member->id)->where('status', Inquiry::ACCEPTED)->count(),
            ])
            : collect();

        return view('manufacturing::user.dashboard', [
            'enabled' => (bool) ManufacturingSetting::query()->where('workspace_id', $workspace->id)->value('enabled'),
            'seesAll' => $seesAll,
            'kpis' => [
                'new' => (int) ($counts[Inquiry::SUBMITTED] ?? 0),
                'unassigned' => $seesAll ? $visible()->whereNull('assigned_to')->whereIn('status', Inquiry::OPEN_STATUSES)->count() : null,
                'in_progress' => (int) ($counts[Inquiry::UNDER_REVIEW] ?? 0) + (int) ($counts[Inquiry::COSTING] ?? 0) + (int) ($counts[Inquiry::REVISION_REQUESTED] ?? 0),
                'quoted' => (int) ($counts[Inquiry::QUOTED] ?? 0),
                'accepted' => (int) ($counts[Inquiry::ACCEPTED] ?? 0),
                'win_rate' => $decided > 0 ? (int) round(((int) ($counts[Inquiry::ACCEPTED] ?? 0)) * 100 / $decided) : null,
            ],
            'mine' => Inquiry::query()->where('workspace_id', $workspace->id)->where('assigned_to', $user->id)->whereIn('status', Inquiry::OPEN_STATUSES)->with('contact:id,name')->orderBy('required_by')->latest('id')->limit(10)->get(),
            'recent' => $visible()->with(['assignee:id,name,first_name,last_name', 'contact:id,name'])->latest('id')->limit(8)->get(),
            'workload' => $workload,
            'statusLabels' => collect(Inquiry::STATUSES)->mapWithKeys(fn (string $value): array => [$value => $this->inquiries->statusLabel($value)]),
        ]);
    }
}
