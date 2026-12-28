<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Services\StoreDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OwnerDashboardController extends Controller
{
    public function __invoke(Request $request, StoreDashboardService $dashboard): JsonResponse
    {
        $range = $request->query('range');
        $range = is_string($range) && array_key_exists($range, StoreDashboardService::RANGES) ? $range : '30d';

        return response()->json(['data' => [
            ...$dashboard->report($request->user(), (int) $request->attributes->get('mobile_workspace_id'), $range),
            'range' => $range,
        ]]);
    }
}
