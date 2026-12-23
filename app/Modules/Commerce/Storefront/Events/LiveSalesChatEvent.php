<?php

namespace App\Modules\Commerce\Storefront\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Pushes a live sales chat change to one storefront visitor. The channel name carries the
 * visitor's random cookie key, so only that browser knows which channel to listen on.
 */
class LiveSalesChatEvent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $visitorKey,
        public string $type,
        public array $payload = [],
    ) {}

    /**
     * Broadcasts without ever failing the request: the change is already saved, and the
     * storefront and admin polls pick it up if the socket server is down.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function send(string $visitorKey, string $type, array $payload = []): void
    {
        rescue(fn () => static::dispatch($visitorKey, $type, $payload));
    }

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new Channel('sales-visitor.'.$this->visitorKey)];
    }

    public function broadcastAs(): string
    {
        return 'sales.'.$this->type;
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
