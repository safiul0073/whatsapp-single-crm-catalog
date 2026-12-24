<?php

namespace App\Panels\User\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Services\StoreDashboardService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(
        protected WorkspaceResolver $workspaces,
        protected StoreDashboardService $dashboard
    ) {}

    public function index(Request $request): View
    {
        $range = $request->query('range');
        if (! is_string($range) || ! array_key_exists($range, StoreDashboardService::RANGES)) {
            $range = '30d';
        }

        return view('panels.user.dashboard', [
            ...$this->dashboard->report($request->user(), $this->workspaces->current($request->user())?->id, $range),
            'range' => $range,
        ]);
    }
}
