<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Jobs\SendOrderReviewRequest;
use App\Modules\Commerce\Models\Order;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\Inbox\Models\Message;

/**
 * Completes a shipped order when the customer confirms on WhatsApp that the parcel arrived,
 * by tapping the "I received it" button or replying with a word such as RECEIVED.
 */
class OrderReceiptReplyService
{
    public const BUTTON_PREFIX = 'order_received:';

    public const BUTTON_TITLE = '✅ I received it';

    /**
     * @var array<int, string>
     */
    protected const PHRASES = ['received', 'i received it', 'i received', 'received it', 'got it', 'i got it', 'delivered', 'order received', 'parcel received', 'পেয়েছি', 'পেয়েছি'];

    public function __construct(protected OrderWorkflowService $workflow) {}

    public function handle(Conversation $conversation, Message $message): bool
    {
        $buttonOrderId = $this->buttonOrderId($message);
        if ($buttonOrderId === null && ! $this->isReceiptPhrase((string) $message->body)) {
            return false;
        }
        $order = Order::query()
            ->where('workspace_id', $conversation->workspace_id)
            ->where('contact_id', $conversation->contact_id)
            ->where('status', 'shipped')
            ->when($buttonOrderId !== null, fn ($query) => $query->whereKey($buttonOrderId))
            ->latest('id')
            ->first();
        if (! $order) {
            return false;
        }
        $this->workflow->transition($order, 'completed');
        SendOrderReviewRequest::dispatch($order->id);

        return true;
    }

    protected function buttonOrderId(Message $message): ?int
    {
        $id = (string) data_get($message->payload, 'interactive.button_reply.id', '');

        return str_starts_with($id, self::BUTTON_PREFIX) ? (int) substr($id, strlen(self::BUTTON_PREFIX)) : null;
    }

    protected function isReceiptPhrase(string $body): bool
    {
        $text = mb_strtolower(trim(preg_replace('/[^\p{L}\p{M}\p{N}\s]+/u', '', $body)));

        return in_array(preg_replace('/\s+/u', ' ', $text), self::PHRASES, true);
    }
}
