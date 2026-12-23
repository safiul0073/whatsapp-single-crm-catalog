<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Storefront\Http\Requests\LiveSalesRequest;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\LiveSalesCallService;
use App\Modules\Commerce\Storefront\Services\LiveSalesService;
use App\Modules\Commerce\Storefront\Services\LiveStreamService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * The visitor's half of live sales: heartbeat and the chat with the sales team.
 */
class LiveSalesController extends Controller
{
    public function __construct(protected LiveSalesService $sales) {}

    public function heartbeat(LiveSalesRequest $request): Response
    {
        $visitor = $this->visitor($request);
        if ($visitor) {
            $visitor->forceFill(['last_seen_at' => now()])->save();
            $this->sales->touch($visitor, $request, $request->validated('path'));
        }

        return response()->noContent();
    }

    public function show(LiveSalesRequest $request, LiveStreamService $live, LiveSalesCallService $calls): JsonResponse
    {
        $visitor = $this->visitor($request);
        $thread = $visitor ? $this->sales->thread($visitor, LiveSalesMessage::CUSTOMER, $request->boolean('seen')) : ['messages' => [], 'typing' => false, 'unread' => 0];
        $call = $visitor ? $calls->current($visitor) : null;

        return response()->json(['data' => $thread + [
            'reverb' => $live->reverbConfig(),
            'agents_online' => $calls->agentsOnline((int) $request->attributes->get('store_workspace')->id),
            'call' => $call ? $calls->present($call) : null,
        ]]);
    }

    public function send(LiveSalesRequest $request): JsonResponse
    {
        $visitor = $this->visitor($request);
        abort_unless($visitor, 404);
        $message = $this->sales->customerSend($visitor, (string) $request->validated('body'));

        return response()->json(['data' => $this->sales->present($message)], 201);
    }

    public function typing(LiveSalesRequest $request): Response
    {
        $visitor = $this->visitor($request);
        if ($visitor) {
            $this->sales->typing($visitor, LiveSalesMessage::CUSTOMER);
        }

        return response()->noContent();
    }

    private function visitor(LiveSalesRequest $request): ?StorefrontVisitor
    {
        return StorefrontVisitor::query()
            ->where('workspace_id', $request->attributes->get('store_workspace')->id)
            ->where('visitor_key', (string) $request->validated('visitor_key'))
            ->first();
    }
}
