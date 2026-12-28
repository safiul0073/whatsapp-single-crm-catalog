<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Jobs\SendOrderReviewRequest;
use App\Modules\Commerce\Models\Order;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\Inbox\Models\Message;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Confirms the delivery (and completes a shipped order) when the customer says on WhatsApp that the parcel
 * arrived, by tapping the "I received it" button or replying with a word such as RECEIVED.
 */
class OrderReceiptReplyService
{
    public const BUTTON_PREFIX = 'order_received:';

    public const BUTTON_TITLE = '✅ I received it';

    /** Message payload key holding the completed order we asked the customer to confirm. */
    public const CHECK_REFERENCE = 'delivery_check_order_id';

    protected const CHECK_DAYS = 60;

    /**
     * @var array<int, string>
     */
    protected const PHRASES = ['received', 'i received it', 'i received', 'received it', 'got it', 'i got it', 'delivered', 'order received', 'parcel received', 'পেয়েছি', 'পেয়েছি'];

    public function __construct(protected OrderWorkflowService $workflow) {}

    public function handle(Conversation $conversation, Message $message): bool
    {
        $buttonOrderId = $this->buttonOrderId($message);
        $body = (string) $message->body;
        // "Delivered?" asks about the parcel, it does not confirm it.
        if ($buttonOrderId === null && (preg_match('/[?؟]/u', $body) || ! Str::startsWith($this->compact($body), $this->phrases()))) {
            return false;
        }
        $orders = $this->waitingOrders($conversation);
        $order = $buttonOrderId !== null ? $orders->firstWhere('id', $buttonOrderId) : $this->orderFromReply($orders, $body);
        if (! $order) {
            return false;
        }
        DB::transaction(function () use ($order): void {
            if ($order->status === 'shipped') {
                $this->workflow->transition($order, 'completed');
            }
            $order->confirmDelivery('customer');
        });
        SendOrderReviewRequest::dispatch($order->id);

        return true;
    }

    /**
     * Shipped orders of this customer, and completed ones we asked the customer to confirm.
     *
     * @return Collection<int, Order>
     */
    protected function waitingOrders(Conversation $conversation): Collection
    {
        $asked = Message::query()
            ->where('workspace_id', $conversation->workspace_id)
            ->where('contact_id', $conversation->contact_id)
            ->where('direction', 'outbound')
            ->where('created_at', '>=', now()->subDays(self::CHECK_DAYS))
            ->whereNotNull('payload->'.self::CHECK_REFERENCE)
            ->get(['id', 'payload'])
            ->map(fn (Message $check): int => (int) data_get($check->payload, self::CHECK_REFERENCE))
            ->all();

        return Order::query()
            ->where('workspace_id', $conversation->workspace_id)
            ->where('contact_id', $conversation->contact_id)
            ->where(fn ($query) => $query->where('status', 'shipped')->orWhere(fn ($completed) => $completed
                ->where('status', 'completed')->whereKey($asked)
                ->whereDoesntHave('events', fn ($events) => $events->where('key', Order::DELIVERY_CONFIRMED_EVENT))))
            ->get();
    }

    /**
     * The order named after the phrase ("RECEIVED ORD-0267"). Without a number the reply only counts
     * when a single order is waiting, so the wrong parcel is never confirmed.
     *
     * @param  Collection<int, Order>  $orders
     */
    protected function orderFromReply(Collection $orders, string $body): ?Order
    {
        $phrases = $this->phrases();
        $text = $this->compact($body);
        if (in_array($text, $phrases, true)) {
            return $orders->count() === 1 ? $orders->first() : null;
        }

        return $orders->first(function (Order $order) use ($phrases, $text): bool {
            $number = $this->compact((string) $order->number);

            return $number !== '' && str_ends_with($text, $number) && in_array(substr($text, 0, -strlen($number)), $phrases, true);
        });
    }

    protected function buttonOrderId(Message $message): ?int
    {
        $id = (string) data_get($message->payload, 'interactive.button_reply.id', '');

        return str_starts_with($id, self::BUTTON_PREFIX) ? (int) substr($id, strlen(self::BUTTON_PREFIX)) : null;
    }

    /**
     * @return array<int, string>
     */
    protected function phrases(): array
    {
        return array_map($this->compact(...), self::PHRASES);
    }

    protected function compact(string $text): string
    {
        return mb_strtolower((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', $text));
    }
}
