<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Storefront\Http\Requests\LiveSalesCallRequest;
use App\Modules\Commerce\Storefront\Models\LiveSalesCall;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\LiveSalesCallService;
use Illuminate\Http\JsonResponse;

/**
 * The visitor's side of a live sales call. Every request proves the visitor by their cookie key.
 */
class LiveSalesCallController extends Controller
{
    public function __construct(protected LiveSalesCallService $calls) {}

    public function store(LiveSalesCallRequest $request): JsonResponse
    {
        $visitor = $this->visitor($request);
        $call = $this->calls->request($visitor, (string) ($request->validated('media') ?? 'audio'));

        return response()->json(['data' => $this->calls->present($call) + ['ice_servers' => $this->calls->iceServers($visitor->workspace_id, $visitor->id)]], 201);
    }

    public function accept(LiveSalesCallRequest $request, int $id): JsonResponse
    {
        $call = $this->calls->accept($this->call($request, $id));

        return response()->json(['data' => $this->calls->present($call) + ['ice_servers' => $this->calls->iceServers($call->workspace_id, $call->visitor_id)]]);
    }

    public function decline(LiveSalesCallRequest $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->calls->present($this->calls->decline($this->call($request, $id)))]);
    }

    public function end(LiveSalesCallRequest $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->calls->present($this->calls->end($this->call($request, $id)))]);
    }

    public function ping(LiveSalesCallRequest $request, int $id): JsonResponse
    {
        $call = $this->calls->ping($this->call($request, $id));

        return response()->json(['data' => $this->calls->present($call) + ['signals' => $this->calls->signals($call, 'agent', $request->integer('after'))]]);
    }

    public function rejoin(LiveSalesCallRequest $request, int $id): JsonResponse
    {
        $call = $this->calls->rejoin($this->call($request, $id), 'customer');

        return response()->json(['data' => $this->calls->present($call) + ['ice_servers' => $this->calls->iceServers($call->workspace_id, $call->visitor_id), 'after' => $this->calls->lastSignal($call, 'agent')]]);
    }

    public function signal(LiveSalesCallRequest $request, int $id): JsonResponse
    {
        abort_unless(in_array($request->validated('type'), ['answer', 'candidate'], true), 422, 'Visitors send answers and candidates only.');
        $this->calls->signal($this->call($request, $id), 'customer', (string) $request->validated('type'), (array) $request->validated('payload', []));

        return response()->json(['data' => ['ok' => true]]);
    }

    private function visitor(LiveSalesCallRequest $request): StorefrontVisitor
    {
        return StorefrontVisitor::query()
            ->where('workspace_id', $request->attributes->get('store_workspace')->id)
            ->where('visitor_key', (string) $request->validated('visitor_key'))
            ->firstOrFail();
    }

    private function call(LiveSalesCallRequest $request, int $id): LiveSalesCall
    {
        return LiveSalesCall::query()->where('visitor_id', $this->visitor($request)->id)->findOrFail($id);
    }
}
