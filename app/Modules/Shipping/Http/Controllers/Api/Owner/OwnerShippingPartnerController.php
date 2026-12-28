<?php

namespace App\Modules\Shipping\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use App\Modules\Shipping\Http\Controllers\User\AgentController;
use App\Modules\Shipping\Http\Controllers\User\CarrierAccountController;
use App\Modules\Shipping\Models\CarrierAccount;
use App\Modules\Shipping\Models\ShippingAgent;
use App\Modules\Shipping\Services\Carriers\FedexRateClient;
use App\Modules\Shipping\Services\OwnerShippingPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The companies that carry the parcels: shipping agents and the store's own courier accounts. */
class OwnerShippingPartnerController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(private OwnerShippingPresenter $present) {}

    public function agents(Request $request): JsonResponse
    {
        $page = $this->panelData([AgentController::class, 'index']);

        return response()->json([
            'data' => $page['agents']->map(fn (ShippingAgent $agent): array => [...$this->present->agent($agent), 'active_charts' => (int) $agent->active_charts_count])->values(),
            'meta' => ['can_manage' => $page['canManage'], 'sees_carriers' => $request->user()->can('shipping.carriers.manage')],
        ]);
    }

    public function agent(Request $request, ShippingAgent $agent): JsonResponse
    {
        $page = $this->panelData([AgentController::class, 'show'], ['agent' => $agent]);

        return response()->json(['data' => [
            ...$this->present->agent($agent),
            'charts' => $page['charts']->map($this->present->chart(...))->values(),
            'can_manage' => $page['canManage'],
            'sees_billing' => $request->user()->can('shipping.billing.view'),
        ]]);
    }

    public function carriers(): JsonResponse
    {
        $page = $this->panelData([CarrierAccountController::class, 'index']);

        return response()->json([
            'data' => $page['accounts']->map($this->present->carrierAccount(...))->values(),
            'meta' => ['carriers' => CarrierAccount::CARRIERS, 'pickup_types' => FedexRateClient::PICKUP_TYPES],
        ]);
    }
}
