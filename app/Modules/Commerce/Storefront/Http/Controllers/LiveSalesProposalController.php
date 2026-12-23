<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Storefront\Services\LiveSalesProposalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer's side of a live sales offer, reached from chat or from its payment link.
 */
class LiveSalesProposalController extends Controller
{
    public function __construct(protected LiveSalesProposalService $proposals) {}

    public function show(Request $request, string $token): JsonResponse
    {
        return response()->json(['data' => $this->proposals->present($this->proposals->findByToken($this->workspace($request), $token))]);
    }

    public function accept(Request $request, string $token): JsonResponse
    {
        $result = $this->proposals->accept($this->proposals->findByToken($this->workspace($request), $token), $request);

        return response()->json(['data' => array_filter($result, fn ($v): bool => $v !== null)]);
    }

    public function decline(Request $request, string $token): JsonResponse
    {
        $proposal = $this->proposals->decline($this->proposals->findByToken($this->workspace($request), $token));

        return response()->json(['data' => $this->proposals->present($proposal)]);
    }

    private function workspace(Request $request): int
    {
        return $request->attributes->get('store_workspace')->id;
    }
}
