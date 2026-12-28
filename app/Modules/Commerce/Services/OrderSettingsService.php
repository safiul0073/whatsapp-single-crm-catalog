<?php

namespace App\Modules\Commerce\Services;

use App\Models\User;
use App\Modules\Commerce\Models\Catalog;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Contacts\Services\ContactService;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use App\Modules\MessageTemplates\Services\MessageTemplateService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Validation\ValidationException;

/** Checks and saves a store's order settings for the panel and the owner app. */
class OrderSettingsService
{
    /**
     * Confirms the WhatsApp channel and template belong to the store and puts phone numbers in one format.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function prepare(StoreOrderSetting $settings, array $data): array
    {
        foreach (['whatsapp_channel_id' => ChannelAccount::class, 'whatsapp_template_id' => MessageTemplate::class] as $field => $model) {
            if (! empty($data[$field])) {
                abort_unless($model::query()->where('workspace_id', $settings->workspace_id)->whereKey($data[$field])->exists(), 404);
            }
        }
        if (array_key_exists('owner_whatsapp_number', $data)) {
            try {
                $data['owner_whatsapp_number'] = filled($data['owner_whatsapp_number'])
                    ? app(ContactService::class)->normalizePhone($data['owner_whatsapp_number'])
                    : null;
            } catch (ValidationException) {
                throw ValidationException::withMessages(['owner_whatsapp_number' => 'Enter a valid international WhatsApp number, for example +8801711223344.']);
            }
        }
        if (array_key_exists('packing_slip_recipients', $data)) {
            $recipients = [];
            foreach ($data['packing_slip_recipients'] as $index => $recipient) {
                try {
                    $phone = app(ContactService::class)->normalizePhone($recipient['phone']);
                } catch (ValidationException) {
                    throw ValidationException::withMessages(["packing_slip_recipients.$index.phone" => 'Enter a valid international WhatsApp number, for example +8801711223344.']);
                }
                $recipients[$phone] = ['name' => trim($recipient['name']), 'phone' => $phone];
            }
            $data['packing_slip_recipients'] = array_values($recipients);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function save(Workspace $workspace, StoreOrderSetting $settings, array $data): void
    {
        $settings->update($data);
        Catalog::query()->where('workspace_id', $settings->workspace_id)->update(['currency' => $settings->currency]);
        $workspaceSettings = $workspace->settings ?? [];
        $workspaceSettings['commerce']['currency'] = $settings->currency;
        $workspace->update(['settings' => $workspaceSettings]);
    }

    /**
     * Submits the store's ready-made order update template draft to WhatsApp for approval and selects it.
     *
     * @return array{0: ?MessageTemplate, 1: ?string} the template, or why it could not be submitted
     */
    public function submitReadyTemplate(User $user, int $workspaceId, OrderWhatsAppTemplateFallbackService $drafts, MessageTemplateService $templates): array
    {
        $settings = StoreOrderSetting::forWorkspace($workspaceId);
        $channel = ChannelAccount::query()->where('workspace_id', $workspaceId)->where('provider', 'whatsapp')->where('status', 'connected')->find($settings->whatsapp_channel_id);
        if (! $channel) {
            return [null, 'Select and save the WhatsApp channel for order updates first.'];
        }

        $template = $drafts->ensureDraftTemplate($workspaceId);
        $submission = $templates->submit($user, $template, (string) $channel->provider_account_id);
        if (! ($submission['ok'] ?? false)) {
            return [null, 'WhatsApp did not accept the template: '.(data_get($submission, 'response.error.error_user_msg') ?: data_get($submission, 'response.error.message', 'unknown error'))];
        }
        $settings->update(['whatsapp_template_id' => $template->id]);

        return [$template, null];
    }
}
