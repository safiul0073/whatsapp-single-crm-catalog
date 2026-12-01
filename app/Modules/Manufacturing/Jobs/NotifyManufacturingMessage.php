<?php

namespace App\Modules\Manufacturing\Jobs;

use App\Models\User;
use App\Modules\Manufacturing\Models\Message;
use App\Modules\NotificationTemplates\Notifications\MobileAlert;
use App\Modules\SystemNotifications\Services\SystemNotificationService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * A customer message alerts the merchandiser (or owner); a staff reply emails the customer.
 */
class NotifyManufacturingMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $messageId) {}

    public function handle(SystemNotificationService $notifications): void
    {
        $message = Message::query()->with('inquiry.contact')->find($this->messageId);
        $inquiry = $message?->inquiry;
        if (! $inquiry || $message->internal) {
            return;
        }
        $preview = Str::limit((string) ($message->body ?? __('Sent an attachment')), 140);
        $title = __('Message on :number', ['number' => $inquiry->number]);

        if ($message->sender_type === 'customer') {
            $recipient = $inquiry->assigned_to ? User::query()->find($inquiry->assigned_to) : Workspace::query()->find($inquiry->workspace_id)?->owner;
            if ($recipient) {
                $notifications->send($recipient, ['title' => $title, 'body' => $preview, 'url' => route('user.manufacturing.inquiries.show', $inquiry).'#messages'], 'manufacturing');
                rescue(fn () => $recipient->notify(new MobileAlert($title, $preview, ['type' => 'owner_manufacturing', 'inquiry_id' => (string) $inquiry->id], $inquiry->workspace_id)), report: true);
            }

            return;
        }

        $email = $inquiry->contact?->email;
        if (filled($email)) {
            rescue(fn () => Mail::raw($preview."\n\n".__('Reply from your account: Custom manufacturing → :number', ['number' => $inquiry->number]), function ($mail) use ($email, $title): void {
                $mail->to($email)->subject($title);
            }), report: true);
        }
    }
}
