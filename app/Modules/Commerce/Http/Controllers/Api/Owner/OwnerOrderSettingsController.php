<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\StoreOrderSettingsRequest;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderSettingsService;
use App\Modules\Commerce\Services\OrderWhatsAppTemplateFallbackService;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use App\Modules\MessageTemplates\Services\MessageTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Order settings of the owner web app. Payment services have their own page and are not changed here. */
class OwnerOrderSettingsController extends Controller
{
    private const FIELDS = [
        'currency', 'reservation_hours', 'payment_instructions', 'order_number_prefix', 'order_number_digits', 'next_order_sequence',
        'review_request_enabled', 'review_request_delay_hours', 'low_stock_alerts_enabled', 'low_stock_threshold',
        'whatsapp_notifications', 'whatsapp_channel_id', 'whatsapp_template_id', 'owner_whatsapp_number',
    ];

    public function __construct(protected WorkspaceResolver $workspaces, protected OrderSettingsService $settings) {}

    public function show(Request $request, OrderWhatsAppTemplateFallbackService $templates): JsonResponse
    {
        $storeId = $this->workspaces->current($request->user())->id;
        $templates->ensureDraftTemplate($storeId);

        return response()->json(['data' => $this->payload($request, $storeId)]);
    }

    public function update(StoreOrderSettingsRequest $request): JsonResponse
    {
        $store = $this->workspaces->current($request->user());
        $settings = StoreOrderSetting::forWorkspace($store->id);
        $data = $request->safe()->only([...self::FIELDS, 'packing_slip_recipients']);
        $this->settings->save($store, $settings, $this->settings->prepare($settings, $data));

        return response()->json(['message' => __('Order settings saved.'), 'data' => $this->payload($request, $store->id)]);
    }

    /** Submits the store's ready-made order update template to WhatsApp for approval and selects it. */
    public function submitTemplate(Request $request, OrderWhatsAppTemplateFallbackService $drafts, MessageTemplateService $templates): JsonResponse
    {
        $storeId = $this->workspaces->current($request->user())->id;
        [$template, $error] = $this->settings->submitReadyTemplate($request->user(), $storeId, $drafts, $templates);
        if ($error !== null) {
            throw ValidationException::withMessages(['whatsapp_template_id' => $error]);
        }

        return response()->json([
            'message' => __('Template ":name" submitted to WhatsApp and selected.', ['name' => $template->name]),
            'data' => $this->payload($request, $storeId),
        ]);
    }

    /** @return array<string, mixed> */
    protected function payload(Request $request, int $storeId): array
    {
        $settings = StoreOrderSetting::forWorkspace($storeId)->refresh();

        return [
            'settings' => $settings->only(self::FIELDS) + ['packing_slip_recipients' => array_values($settings->packing_slip_recipients ?? [])],
            'currencies' => StoreOrderSettingsRequest::CURRENCIES,
            'channels' => ChannelAccount::query()->where('workspace_id', $storeId)->where('provider', 'whatsapp')->where('status', 'connected')->orderBy('name')->get()
                ->map(fn (ChannelAccount $channel): array => ['id' => $channel->id, 'name' => $channel->name])->all(),
            'templates' => MessageTemplate::query()->where('workspace_id', $storeId)->where('provider', 'whatsapp')->where('category', 'utility')->orderBy('name')->get()
                ->map(fn (MessageTemplate $template): array => ['id' => $template->id, 'name' => $template->name, 'status' => $template->status?->value])->all(),
            'links' => [
                'payment_services' => route('user.commerce.payment-services.index'),
                'customer_login' => $request->user()->can('channels.manage') ? route('user.whatsapp-cloud.customer-login') : null,
            ],
        ];
    }
}
