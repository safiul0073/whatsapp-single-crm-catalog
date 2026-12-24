<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Storefront\Http\Requests\LiveSalesAssistRequest;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\LiveSalesAssistService;
use App\Modules\Commerce\Storefront\Services\LiveSalesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * The shopper's side of ordering together: agree, say no, stop, and share what they pick.
 */
class LiveSalesAssistController extends Controller
{
    public function __construct(protected LiveSalesAssistService $assists) {}

    public function accept(LiveSalesAssistRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->assists->present($this->assists->respond($this->visitor($request), true))]);
    }

    public function decline(LiveSalesAssistRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->assists->present($this->assists->respond($this->visitor($request), false))]);
    }

    public function stop(LiveSalesAssistRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->assists->present($this->assists->stop($this->visitor($request), 'customer'))]);
    }

    /** The cart comes from the cart token, never from the request. */
    public function activity(LiveSalesAssistRequest $request, LiveSalesService $sales): Response
    {
        $visitor = $this->visitor($request);
        $sales->touch($visitor, $request, $request->validated('path'));
        if ($request->exists('selection')) {
            $this->assists->select($visitor, $request->validated('selection'));
        }

        return response()->noContent();
    }

    private function visitor(LiveSalesAssistRequest $request): StorefrontVisitor
    {
        return StorefrontVisitor::query()
            ->where('workspace_id', $request->attributes->get('store_workspace')->id)
            ->where('visitor_key', (string) $request->validated('visitor_key'))
            ->firstOrFail();
    }
}
