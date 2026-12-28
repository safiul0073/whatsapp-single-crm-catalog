<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\StorePaymentServicesRequest;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\PaymentServicesService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** How customers pay by hand: bank accounts, wallets and QR codes, in the owner web app. */
class OwnerPaymentServiceController extends Controller
{
    public function __construct(protected WorkspaceResolver $workspaces) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->payload($this->workspaces->current($request->user())->id)]);
    }

    /** The whole list is replaced, so a list that changed since it was opened is refused instead of overwritten. */
    public function update(StorePaymentServicesRequest $request, PaymentServicesService $services): JsonResponse
    {
        $store = $this->workspaces->current($request->user());
        if ($request->input('version') !== $this->version(StoreOrderSetting::paymentMethods($store->id))) {
            throw ValidationException::withMessages(['version' => __('Someone changed the payment services just now. Reload the page and try again.')]);
        }
        $services->save($store, $request->validated('payment_methods'), $request->file('payment_icons', []), $request->file('payment_qr_codes', []));

        return response()->json(['message' => __('Payment services saved.'), 'data' => $this->payload($store->id)]);
    }

    /** @return array<string, mixed> */
    protected function payload(int $storeId): array
    {
        $methods = StoreOrderSetting::paymentMethods($storeId);

        return [
            'version' => $this->version($methods),
            'services' => array_map($this->service(...), $methods),
            'examples' => array_map(fn (array $method): array => ['id' => $method['id'], 'name' => $method['name'], 'instructions' => $method['instructions'], 'fields' => $this->fields($method)], StoreOrderSetting::defaultPaymentMethods()),
        ];
    }

    /**
     * @param  array<string, mixed>  $method
     * @return array<string, mixed>
     */
    protected function service(array $method): array
    {
        return [
            'id' => $method['id'],
            'name' => $method['name'],
            'recipient_details' => $method['recipient_details'] ?? null,
            'instructions' => $method['instructions'] ?? null,
            'video_url' => ($method['video_url'] ?? null) ?: null,
            'help_url' => ($method['help_url'] ?? null) ?: null,
            'active' => ! empty($method['active']),
            'fields' => $this->fields($method),
            'icon_url' => $method['icon_url'],
            'has_own_icon' => ! empty($method['icon_path']),
            'qr_url' => $method['qr_url'],
            'asks_receiver_name' => $method['requires_receiver_name'] === '1',
        ];
    }

    /**
     * @param  array<string, mixed>  $method
     * @return list<array{name: string, label: string, required: bool}>
     */
    protected function fields(array $method): array
    {
        return array_map(fn (array $field): array => ['name' => $field['name'], 'label' => $field['label'], 'required' => ! empty($field['required'])], array_values($method['fields'] ?? []));
    }

    /** @param  list<array<string, mixed>>  $methods */
    protected function version(array $methods): string
    {
        return hash('sha256', (string) json_encode($methods));
    }
}
