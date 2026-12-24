<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Jobs\SendFollowUp;
use App\Modules\Commerce\Mail\FollowUpMail;
use App\Modules\Commerce\Models\FollowUp;
use App\Modules\Commerce\Models\FollowUpSetting;
use App\Modules\Commerce\Models\MobileCustomerDevice;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Services\LiveChatCatalogService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Services\ContactConsentService;
use App\Modules\Crm\Services\TaskService;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\Inbox\Models\Message;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MarketingChannels\Services\ChannelManager;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use App\Modules\NotificationTemplates\Notifications\MobileAlert;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Checks back with a customer 3 to 180 days after delivery: by one message on a channel they
 * allow, or by a task for the team when no channel may be used.
 */
class FollowUpService
{
    /** How late a step may still go out. Turning follow-ups on never reaches back further than this. */
    private const GRACE_DAYS = 2;

    /** From this day on, emails also show the newest products. */
    private const SHOW_PRODUCTS_FROM = 30;

    public function __construct(
        protected ContactConsentService $consent,
        protected ChannelManager $channels,
        protected StorefrontUrl $urls,
        protected TaskService $tasks,
        protected LiveChatCatalogService $catalog,
    ) {}

    /** Queues every step that has come due, at the time of day the order was delivered. */
    public function queueDue(): int
    {
        $queued = 0;
        FollowUpSetting::query()->where('enabled', true)->each(function (FollowUpSetting $settings) use (&$queued): void {
            foreach ($settings->allSteps() as $days => $step) {
                if ($step['mode'] === 'off') {
                    continue;
                }
                Order::query()->where('workspace_id', $settings->workspace_id)->where('status', 'completed')
                    ->whereNotNull('contact_id')->whereNull('refunded_at')
                    ->whereBetween('delivered_at', [now()->subDays($days + self::GRACE_DAYS), now()->subDays($days)])
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('commerce_follow_ups as f')->whereColumn('f.order_id', 'commerce_orders.id')->where('f.days', $days))
                    ->eachById(function (Order $order) use ($days, &$queued): void {
                        SendFollowUp::dispatch($order->id, $days);
                        $queued++;
                    });
            }
        });

        return $queued;
    }

    public function send(Order $order, int $days): ?FollowUp
    {
        $settings = FollowUpSetting::forWorkspace($order->workspace_id);
        $step = $settings->allSteps()[$days] ?? null;
        $contact = Contact::query()->with('preference')->where('workspace_id', $order->workspace_id)->find($order->contact_id);
        if (! $settings->enabled || ! $step || $step['mode'] === 'off' || ! $contact || $order->status !== 'completed') {
            return null;
        }
        $record = FollowUp::query()->firstOrCreate(['order_id' => $order->id, 'days' => $days], ['workspace_id' => $order->workspace_id, 'contact_id' => $contact->id, 'status' => FollowUp::WORKING]);
        if (! $record->wasRecentlyCreated) {
            return null;
        }
        $skip = match (true) {
            $this->consent->refusesAll($contact) => 'refused',
            FollowUpSetting::needsConsent($days) && $this->orderedAgain($order) => 'ordered_again',
            $this->contactedToday($record) => 'contacted_recently',
            default => null,
        };
        if ($skip) {
            $record->update(['status' => FollowUp::SKIPPED, 'reason' => $skip]);

            return $record;
        }
        if ($step['mode'] === 'task') {
            return $this->giveToTeam($record, $order, $contact, $step, 'step_is_task');
        }

        $marketing = FollowUpSetting::needsConsent($days);
        $allowed = array_filter($this->channelOrder($settings), fn (string $channel): bool => $this->consent->allows($contact, $channel, $marketing));
        $words = $this->words($order, $contact, $days);
        $subject = strtr($step['subject'], $words);
        $message = strtr($step['message'], $words);
        foreach ($allowed as $channel) {
            // A channel that breaks must not stop the next one from being tried.
            $sent = rescue(fn (): bool => match ($channel) {
                'whatsapp' => $this->whatsapp($settings, $order, $contact, $message, $marketing),
                'email' => $this->email($order, $contact, $subject, $message, $days),
                'app' => $this->app($order, $contact, $subject, $message),
            }, false);
            if ($sent) {
                $record->update(['status' => FollowUp::SENT, 'channel' => $channel]);

                return $record;
            }
        }
        $reason = $allowed === [] ? 'no_consent' : 'unreachable';
        if ($settings->task_when_unreachable) {
            return $this->giveToTeam($record, $order, $contact, $step, $reason);
        }
        $record->update(['status' => FollowUp::SKIPPED, 'reason' => $reason]);

        return $record;
    }

    /** The signed link in every email; it keeps working for as long as someone may still open the email. */
    public static function unsubscribeUrl(Contact $contact): string
    {
        return URL::signedRoute('commerce.message-preferences.show', ['contact' => $contact->id]);
    }

    /**
     * @return list<string>
     */
    private function channelOrder(FollowUpSetting $settings): array
    {
        return array_values(array_unique([$settings->first_channel, 'whatsapp', 'email', 'app']));
    }

    /** Someone who has already bought again does not need to be asked to come back. */
    private function orderedAgain(Order $order): bool
    {
        return Order::query()->where('workspace_id', $order->workspace_id)->where('contact_id', $order->contact_id)
            ->whereKeyNot($order->id)->where('created_at', '>', $order->created_at)
            ->whereNotIn('status', StoreDashboardService::NOT_PLACED)->exists();
    }

    /** Two orders delivered together must not ask the same person twice. */
    private function contactedToday(FollowUp $record): bool
    {
        return FollowUp::query()->where('contact_id', $record->contact_id)->whereKeyNot($record->id)
            ->whereIn('status', [FollowUp::WORKING, FollowUp::SENT, FollowUp::TASK])->where('created_at', '>', now()->subDay())->exists();
    }

    /**
     * @return array<string, string>
     */
    private function words(Order $order, Contact $contact, int $days): array
    {
        $names = $order->items()->pluck('product_name')->unique()->values();
        $more = $names->count() - 1;

        return [
            '{name}' => $contact->hasPlaceholderName() ? __('there') : Str::before(trim((string) $contact->name).' ', ' '),
            '{order}' => (string) $order->number,
            '{products}' => $names->isEmpty() ? __('your order') : ($more > 0 ? trans_choice(':name and :count other item|:name and :count other items', $more, ['name' => $names[0], 'count' => $more]) : $names[0]),
            '{store}' => (string) Workspace::query()->whereKey($order->workspace_id)->value('name'),
            '{link}' => $this->urls->path($order->workspace_id, $days >= self::SHOW_PRODUCTS_FROM ? '/products' : '/'),
        ];
    }

    /**
     * @param  array{mode: string, subject: string, message: string}  $step
     */
    private function giveToTeam(FollowUp $record, Order $order, Contact $contact, array $step, string $reason): FollowUp
    {
        $words = $this->words($order, $contact, $record->days);
        $this->tasks->create($order->workspace_id, [
            'contact_id' => $contact->id,
            'title' => Str::limit(__('Day :days: :subject', ['days' => $record->days, 'subject' => strtr($step['subject'], $words)]), 250),
            'description' => __('Order :order.', ['order' => $order->number])."\n\n".strtr($step['message'], $words),
            'due_at' => now()->addDay()->startOfHour(),
        ]);
        $record->update(['status' => FollowUp::TASK, 'reason' => $reason]);

        return $record;
    }

    private function email(Order $order, Contact $contact, string $subject, string $message, int $days): bool
    {
        if (! filter_var($contact->email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $workspace = Workspace::query()->with('owner')->findOrFail($order->workspace_id);
        $products = $days >= self::SHOW_PRODUCTS_FROM ? $this->catalog->newest($workspace->id, $contact->country, 3)->all() : [];
        Mail::to($contact->email)->send(new FollowUpMail($subject, $message, (string) $workspace->name, self::unsubscribeUrl($contact), $workspace->owner?->email, $products));

        return true;
    }

    private function app(Order $order, Contact $contact, string $title, string $message): bool
    {
        $customerId = Customer::query()->where('workspace_id', $order->workspace_id)->where('contact_id', $contact->id)->value('id');
        $devices = $customerId ? MobileCustomerDevice::query()->where('workspace_id', $order->workspace_id)->where('customer_reference', 'storefront:'.$customerId)->get() : collect();
        $alert = new MobileAlert($title, Str::limit(Str::squish($message), 160), ['type' => 'order', 'reference' => (string) $order->submission_reference], $order->workspace_id);
        $devices = $devices->filter(fn (MobileCustomerDevice $device): bool => $alert->via($device) !== []);
        $devices->each(fn (MobileCustomerDevice $device) => $device->notify($alert));

        return $devices->isNotEmpty();
    }

    /** Free text inside WhatsApp's 24-hour window, an approved template outside it. */
    private function whatsapp(FollowUpSetting $settings, Order $order, Contact $contact, string $message, bool $marketing): bool
    {
        $orderSettings = StoreOrderSetting::forWorkspace($order->workspace_id);
        if (! $orderSettings->whatsapp_notifications || ! $contact->hasValidPhone()) {
            return false;
        }
        $account = ChannelAccount::query()->where('workspace_id', $order->workspace_id)->where('provider', 'whatsapp')->where('status', 'connected')->find($order->channel_account_id ?? $orderSettings->whatsapp_channel_id);
        if (! $account) {
            return false;
        }
        $key = ['workspace_id' => $order->workspace_id, 'provider' => 'whatsapp', 'contact_id' => $contact->id, 'channel_account_id' => $account->id];
        $conversation = Conversation::query()->where($key)->latest('id')->first();
        $text = $message."\n\n".__('Reply STOP to stop these messages.');
        if ($conversation?->session_expires_at?->isFuture()) {
            $payload = ['type' => 'text', 'body' => $text];
        } else {
            // WhatsApp wants a yes before any business-started message, and a marketing template for offers.
            $payload = $this->consent->allows($contact, 'whatsapp')
                ? $this->template($order->workspace_id, $account, $marketing ? $settings->whatsapp_template_id : $orderSettings->whatsapp_template_id, $marketing ? 'marketing' : 'utility', $text)
                : null;
            if ($payload === null) {
                return false;
            }
            $conversation ??= Conversation::query()->create([...$key, 'provider_conversation_id' => ltrim((string) $contact->phone, '+'), 'status' => 'open', 'labels' => []]);
        }
        $result = $this->channels->sendMessage($account, ['to' => $contact->phone], $payload);
        $ok = (bool) ($result['ok'] ?? false);
        Message::query()->create([...$key, 'conversation_id' => $conversation->id, 'direction' => 'outbound', 'type' => $payload['type'], 'body' => $text, 'payload' => ['follow_up_order_id' => $order->id, 'request' => $payload], 'status' => $ok ? 'sent' : 'failed', 'provider_message_id' => $result['provider_message_id'] ?? null, 'whatsapp_message_id' => $result['provider_message_id'] ?? null]);

        // A dropped connection may still have delivered it, so it counts as sent rather than being repeated elsewhere.
        return $ok || ($result['error_code'] ?? '') === 'connection_error';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function template(int $workspaceId, ChannelAccount $account, ?int $templateId, string $category, string $text): ?array
    {
        $template = $templateId ? MessageTemplate::query()->where('workspace_id', $workspaceId)->where('provider', 'whatsapp')->where('category', $category)->find($templateId) : null;
        if (! $template || ! self::usableTemplate($template) || ! $template->approvedForWaba($account->provider_account_id)) {
            return null;
        }

        return ['type' => 'template', 'template_name' => $template->name, 'language' => $template->language, 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => trim((string) preg_replace('/\s*\n+\s*/', ' ', $text))]]]]];
    }

    /** The message goes into the template's only variable, so it must have exactly one and nothing else to fill in. */
    public static function usableTemplate(MessageTemplate $template): bool
    {
        $components = collect($template->components ?? []);
        $body = $components->first(fn ($component): bool => strtoupper($component['type'] ?? '') === 'BODY');
        preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $body['text'] ?? '', $variables);

        return array_values(array_unique($variables[1])) === ['1'] && ! $components->contains(fn ($component): bool => in_array(strtoupper($component['type'] ?? ''), ['HEADER', 'BUTTONS'], true));
    }
}
