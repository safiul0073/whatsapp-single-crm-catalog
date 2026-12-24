<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Storefront\Http\Requests\TrendLabRequest;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\TrendIdea;
use App\Modules\Commerce\Storefront\Services\TrendLabService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\RateLimiter;

class TrendLabController extends Controller
{
    public const IDEAS_PER_HOUR = 10;

    public function __construct(private TrendLabService $lab) {}

    public function index(TrendLabRequest $r): JsonResponse
    {
        $workspaceId = $this->workspaceId($r);
        $page = $this->lab->page($workspaceId, $this->customer($r), $r->validated());

        return response()->json(['data' => [
            'ideas' => $page->items(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'currency' => $this->lab->currency($workspaceId),
        ]]);
    }

    public function show(TrendLabRequest $r, int $id): JsonResponse
    {
        return $this->reply($r, $id);
    }

    public function store(TrendLabRequest $r): JsonResponse
    {
        $this->workspaceId($r);
        $key = 'trend-lab-ideas:'.$this->customer($r)->id;
        abort_if(RateLimiter::tooManyAttempts($key, self::IDEAS_PER_HOUR), 429, __('You have sent several ideas recently. Please try again in an hour.'));
        $idea = $this->lab->suggest($this->customer($r), $r->validated(), $r->file('photos', []));
        RateLimiter::hit($key, 3600);

        return $this->reply($r, $idea->id, 201);
    }

    /** A customer can take back an idea nobody has seen yet. */
    public function destroy(TrendLabRequest $r, int $id): JsonResponse
    {
        TrendIdea::query()->where('workspace_id', $this->workspaceId($r))->where('customer_id', $this->customer($r)->id)
            ->where('status', TrendIdea::PENDING)->findOrFail($id)->delete();

        return response()->json(['data' => ['success' => true]]);
    }

    public function vote(TrendLabRequest $r, int $id): JsonResponse
    {
        $customer = $this->customer($r);
        $this->lab->vote($this->lab->find($this->workspaceId($r), $id, $customer), $customer, $r->boolean('voted'));

        return $this->reply($r, $id);
    }

    public function interest(TrendLabRequest $r, int $id): JsonResponse
    {
        $customer = $this->customer($r);
        $this->lab->interest($this->lab->find($this->workspaceId($r), $id, $customer), $customer, $r->validated());

        return $this->reply($r, $id);
    }

    private function reply(TrendLabRequest $r, int $id, int $status = 200): JsonResponse
    {
        $workspaceId = $this->workspaceId($r);
        $customer = $this->customer($r);

        return response()->json(['data' => [
            ...$this->lab->payload($this->lab->find($workspaceId, $id, $customer), $customer, withUpdates: true),
            'currency' => $this->lab->currency($workspaceId),
        ]], $status);
    }

    private function workspaceId(TrendLabRequest $r): int
    {
        $workspaceId = (int) $r->attributes->get('store_workspace')->id;
        abort_unless($this->lab->enabled($workspaceId), 404);

        return $workspaceId;
    }

    private function customer(TrendLabRequest $r): ?Customer
    {
        return $r->attributes->get('store_customer');
    }
}
