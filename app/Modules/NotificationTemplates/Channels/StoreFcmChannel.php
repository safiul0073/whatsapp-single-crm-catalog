<?php

namespace App\Modules\NotificationTemplates\Channels;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\MulticastSendReport;
use NotificationChannels\Fcm\FcmChannel;

/**
 * FCM channel that resolves the global Firebase client only when a message
 * brings no client of its own. Store alerts send through each store's own
 * project, so they work without global Firebase credentials.
 */
class StoreFcmChannel extends FcmChannel
{
    public function __construct(Dispatcher $events)
    {
        $this->events = $events;
    }

    public function send(mixed $notifiable, Notification $notification): ?Collection
    {
        $tokens = Arr::wrap($notifiable->routeNotificationFor('fcm', $notification));

        if (empty($tokens)) {
            return null;
        }

        $message = $notification->toFcm($notifiable);
        $client = $message->client ?? app(Messaging::class);

        return Collection::make($tokens)
            ->chunk(self::TOKENS_PER_REQUEST)
            ->map(fn ($tokens) => $client->sendMulticast($message, $tokens->all()))
            ->map(fn (MulticastSendReport $report) => $this->checkReportForFailures($notifiable, $notification, $report));
    }
}
