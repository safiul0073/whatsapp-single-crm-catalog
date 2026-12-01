<?php

namespace App\Modules\Manufacturing\Services;

use App\Modules\Commerce\Jobs\SendOrderTemplateFallback;
use App\Modules\Commerce\Models\CommerceMessageAttempt;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderWhatsAppTemplateFallbackService;
use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Contacts\Enums\ContactOptInStatus;
use App\Modules\Inbox\Enums\ConversationStatus;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\Inbox\Models\Message;
use App\Modules\Manufacturing\Models\InquiryEvent;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MarketingChannels\Services\ChannelManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Sends customer-facing manufacturing updates to the customer's WhatsApp, the same way order updates go out:
 * free-form text first on the store's order channel, then the approved order update template when WhatsApp
 * blocks it because the 24-hour window is closed.
 */
class ManufacturingWhatsAppService
{
    public function __construct(
        protected ChannelManager $channels,
        protected OrderWhatsAppTemplateFallbackService $fallback,
        protected StorefrontUrl $urls,
    ) {}

    /**
     * Whether this event is worth a WhatsApp message: customer-visible updates made by staff (plus the
     * inquiry receipt), without per-photo uploads or intermediate stage moves.
     */
    public function shouldSend(InquiryEvent $event): bool
    {
        if ($event->visibility !== 'customer') {
            return false;
        }
        if ($event->key === 'submitted') {
            return true;
        }
        if ($event->actor_type === 'customer' || Str::endsWith($event->key, '_media')) {
            return false;
        }

        return ! Str::startsWith($event->key, 'stage_') || Str::endsWith($event->key, '_done');
    }

    /**
     * @return bool true when sent or intentionally skipped; false when store setup is missing
     *
     * @throws RuntimeException when WhatsApp rejects the message, so the queue retries
     */
    public function send(InquiryEvent $event): bool
    {
        $inquiry = $event->inquiry;
        $settings = ManufacturingSetting::forWorkspace($inquiry->workspace_id);
        if (! $settings->enabled || ! ($settings->options['whatsapp_notifications'] ?? true) || ! $this->shouldSend($event)) {
            return true;
        }
        $contact = $inquiry->contact;
        if (! $contact || blank($contact->phone) || $contact->blocked_at || $contact->opt_out_at || $contact->opt_in_status === ContactOptInStatus::Unsubscribed) {
            return $this->skipped($event, 'customer cannot receive WhatsApp (no contact or phone, blocked or opted out)', true);
        }
        $orderSettings = StoreOrderSetting::forWorkspace($inquiry->workspace_id);
        $account = ChannelAccount::query()->where('workspace_id', $inquiry->workspace_id)->where('provider', 'whatsapp')->where('status', 'connected')->find($orderSettings->whatsapp_channel_id);
        if (! $account) {
            return $this->skipped($event, 'no connected WhatsApp channel selected in order settings', false);
        }

        $body = $this->body($event);
        $payload = ['type' => 'text', 'body' => $body];
        $conversation = Conversation::query()->where('workspace_id', $inquiry->workspace_id)->where('contact_id', $contact->id)->where('channel_account_id', $account->id)->latest('id')->first()
            ?? Conversation::query()->firstOrCreate(
                ['workspace_id' => $inquiry->workspace_id, 'provider' => $account->provider, 'contact_id' => $contact->id, 'channel_account_id' => $account->id],
                ['provider_conversation_id' => ltrim((string) $contact->phone, '+'), 'status' => ConversationStatus::Open->value, 'labels' => []],
            );
        $attempt = CommerceMessageAttempt::query()->firstOrCreate(
            ['idempotency_key' => hash('sha256', 'mfg-event:'.$event->id)],
            ['workspace_id' => $inquiry->workspace_id, 'conversation_id' => $conversation->id, 'message_type' => 'text', 'status' => 'pending', 'request_payload' => $payload],
        );
        if (in_array($attempt->status, ['completed', 'uncertain', 'processing'], true)) {
            return true;
        }
        $message = $attempt->message ?? Message::query()->create([
            'workspace_id' => $inquiry->workspace_id,
            'channel_account_id' => $account->id,
            'provider' => 'whatsapp',
            'conversation_id' => $conversation->id,
            'contact_id' => $contact->id,
            'direction' => 'outbound',
            'type' => 'text',
            'body' => $body,
            'payload' => ['mfg_event_id' => $event->id, 'request' => $payload],
            'status' => 'queued',
        ]);
        $attempt->update(['message_id' => $message->id, 'status' => 'processing']);

        $result = $this->channels->sendMessage($account, ['to' => $contact->phone], $payload);
        $ok = (bool) ($result['ok'] ?? false);
        $message->update(['provider_message_id' => $result['provider_message_id'] ?? null, 'whatsapp_message_id' => $result['provider_message_id'] ?? null, 'status' => $ok ? 'sent' : 'failed']);
        if (! $ok && $this->fallback->blockedByWindow($result)) {
            if ($this->fallback->templatePayload($inquiry->workspace_id, $account, $body) === null) {
                $attempt->update(['status' => 'failed', 'last_error' => $result['error'] ?? null]);

                return $this->skipped($event, 'WhatsApp blocked the free message (24-hour window closed) and no approved utility template is selected', false);
            }
            $attempt->update(['status' => 'completed', 'last_error' => $result['error'] ?? null]);
            SendOrderTemplateFallback::dispatch($message->id);

            return true;
        }
        $attempt->update(['status' => $ok ? 'completed' : (($result['error_code'] ?? '') === 'connection_error' ? 'uncertain' : 'failed'), 'last_error' => $result['error'] ?? null]);
        if ($attempt->status === 'failed') {
            throw new RuntimeException($result['error'] ?? 'Manufacturing WhatsApp update failed.');
        }

        return true;
    }

    /**
     * One line that also reads well inside the {{1}} of the order update template.
     */
    public function body(InquiryEvent $event): string
    {
        $inquiry = $event->inquiry;

        return Str::limit(trim((string) preg_replace('/\s+/', ' ', $event->label)), 600).' · '.__('Inquiry :number', ['number' => $inquiry->number])
            .' · '.$this->urls->path($inquiry->workspace_id, 'account/manufacturing/'.rawurlencode($inquiry->number));
    }

    protected function skipped(InquiryEvent $event, string $reason, bool $isFinal): bool
    {
        Log::warning('Manufacturing WhatsApp update skipped: '.$reason.'.', ['event' => $event->id, 'workspace' => $event->inquiry?->workspace_id]);

        return $isFinal;
    }
}
