<?php

namespace App\Modules\MetaSocial\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Relays a Messenger/Instagram webhook, byte for byte, to another platform sharing this Meta app.
 * The raw body and Meta's signature are kept, so the receiver verifies it with the shared app secret.
 */
class ForwardMetaWebhookJob implements ShouldQueue
{
    use Queueable;

    public const FORWARDED_HEADER = 'X-Meta-Forwarded';

    public int $tries = 3;

    public function __construct(
        public string $baseUrl,
        public string $token,
        public string $body,
        public string $signature,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function handle(): void
    {
        $url = $this->baseUrl.'/webhooks/meta/'.rawurlencode($this->token);

        $response = Http::timeout(10)
            ->withHeaders([
                'X-Hub-Signature-256' => $this->signature,
                self::FORWARDED_HEADER => '1',
            ])
            ->withBody($this->body, 'application/json')
            ->post($url);

        // 404 means the other platform has no account for this event either: nothing to retry.
        if ($response->successful() || $response->status() === 404) {
            return;
        }

        Log::warning('Meta webhook forward failed.', ['target' => $this->baseUrl, 'status' => $response->status()]);

        throw new RuntimeException('Meta webhook forward to '.$this->baseUrl.' failed with HTTP '.$response->status().'.');
    }
}
