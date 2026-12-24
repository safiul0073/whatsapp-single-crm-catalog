<?php

namespace App\Modules\Commerce\Storefront\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells every open owner page that the ringing calls changed. It carries no customer details:
 * the page asks the server, which checks who is signed in.
 */
class LiveSalesRingEvent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $workspaceId) {}

    public static function send(int $workspaceId): void
    {
        rescue(fn () => static::dispatch($workspaceId));
    }

    /** The channel is public, so its name cannot be guessed from the store's number. */
    public static function channelName(int $workspaceId): string
    {
        return 'sales-agents.'.substr(hash_hmac('sha256', 'sales-agents:'.$workspaceId, (string) config('app.key')), 0, 40);
    }

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new Channel(self::channelName($this->workspaceId))];
    }

    public function broadcastAs(): string
    {
        return 'sales.ring';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [];
    }
}
