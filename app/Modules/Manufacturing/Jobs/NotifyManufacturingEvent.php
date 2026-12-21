<?php

namespace App\Modules\Manufacturing\Jobs;

use App\Models\User;
use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\InquiryEvent;
use App\Modules\Manufacturing\Services\ManufacturingWhatsAppService;
use App\Modules\NotificationTemplates\Notifications\MobileAlert;
use App\Modules\SystemNotifications\Services\SystemNotificationService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

/**
 * Tells staff and the customer about an inquiry event. Staff get in-app and push alerts;
 * the customer gets an email for customer-visible events when the contact has one, and a WhatsApp
 * message for the updates ManufacturingWhatsAppService picks.
 */
class NotifyManufacturingEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public const STAFF_KEYS = ['submitted', 'status_accepted', 'status_rejected', 'status_revision_requested', 'status_cancelled', 'customer_files_added', 'sample_requested', 'sample_approved', 'sample_changes_requested', 'payment_submitted', 'customer_po_uploaded', 'order_created'];

    public function __construct(public int $eventId) {}

    public function handle(SystemNotificationService $notifications, ManufacturingWhatsAppService $whatsapp): void
    {
        $event = InquiryEvent::query()->with('inquiry.contact')->find($this->eventId);
        $inquiry = $event?->inquiry;
        if (! $inquiry) {
            return;
        }

        foreach ($this->staffRecipients($event, $inquiry) as $user) {
            $title = __('Manufacturing :number', ['number' => $inquiry->number]);
            $notifications->send($user, ['title' => $title, 'body' => $event->label, 'url' => route('user.manufacturing.inquiries.show', $inquiry)], 'manufacturing');
            rescue(fn () => $user->notify(new MobileAlert($title, $event->label, ['type' => 'owner_manufacturing', 'inquiry_id' => (string) $inquiry->id], $inquiry->workspace_id)), report: true);
        }

        $email = $inquiry->contact?->email;
        if ($event->visibility === 'customer' && ($event->actor_type !== 'customer' || $event->key === 'submitted') && filled($email)) {
            $payLink = $event->key === 'payment_requested' ? "\n".__('Pay here: :url', ['url' => app(StorefrontUrl::class)->path($inquiry->workspace_id, 'account/manufacturing/'.rawurlencode($inquiry->number).'#payment')]) : '';
            rescue(fn () => Mail::raw($event->label."\n".__('Inquiry: :number', ['number' => $inquiry->number])."\n".__('Product: :product × :qty pcs', ['product' => $inquiry->product_name, 'qty' => $inquiry->total_qty]).$payLink, function ($message) use ($email, $inquiry, $event): void {
                $message->to($email)->subject($inquiry->number.' – '.$event->label);
            }), report: true);
        }

        if ($whatsapp->shouldSend($event)) {
            SendManufacturingWhatsApp::dispatch($event->id);
        }
    }

    /**
     * @return list<User>
     */
    private function staffRecipients(InquiryEvent $event, Inquiry $inquiry): array
    {
        if ($event->key === 'assigned') {
            $assignee = isset($event->meta['assigned_to']) ? User::query()->find($event->meta['assigned_to']) : null;

            return $assignee && $assignee->id !== $event->actor_id ? [$assignee] : [];
        }
        if (! in_array($event->key, self::STAFF_KEYS, true)) {
            return [];
        }
        $owner = Workspace::query()->find($inquiry->workspace_id)?->owner;
        $assignee = $inquiry->assigned_to ? User::query()->find($inquiry->assigned_to) : null;

        return collect([$owner, $assignee])->filter()->unique('id')->values()->all();
    }
}
