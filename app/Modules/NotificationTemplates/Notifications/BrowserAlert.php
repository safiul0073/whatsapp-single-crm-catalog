<?php

namespace App\Modules\NotificationTemplates\Notifications;

use App\Modules\NotificationTemplates\Services\OwnerAlertService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Store alert for browsers where the team member turned push on. It is skipped until the
 * platform has its Web Push (VAPID) keys.
 */
class BrowserAlert extends Notification implements ShouldQueue
{
    use Queueable;

    /** A ringing call is of no use later; other alerts wait for a phone that is offline. */
    public const TTL_SECONDS = ['call' => 45];

    public function __construct(public string $alert, public string $title, public string $body, public string $url, public bool $sound, public bool $vibrate) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return app(OwnerAlertService::class)->pushKey() ? [WebPushChannel::class] : [];
    }

    public function toWebPush(object $notifiable, mixed $notification = null): WebPushMessage
    {
        $message = (new WebPushMessage)
            ->title($this->title)
            ->body($this->body)
            ->icon(asset('apple-touch-icon.png'))
            ->data(['url' => $this->url, 'silent' => ! $this->sound && ! $this->vibrate])
            ->options(['TTL' => self::TTL_SECONDS[$this->alert] ?? 3600, 'urgency' => 'high']);
        if ($this->alert === 'call') {
            $message->requireInteraction();
        }

        return $this->vibrate ? $message->vibrate([200, 100, 200]) : $message;
    }
}
