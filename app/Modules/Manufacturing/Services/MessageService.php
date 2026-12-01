<?php

namespace App\Modules\Manufacturing\Services;

use App\Modules\Manufacturing\Jobs\NotifyManufacturingMessage;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\Message;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One conversation per inquiry/order between the customer and staff. Internal notes stay
 * on the staff side.
 */
class MessageService
{
    public function __construct(private MediaService $media) {}

    /**
     * @param  list<UploadedFile>  $files
     */
    public function post(Inquiry $inquiry, string $senderType, ?int $senderId, ?string $body, array $files, bool $internal = false): Message
    {
        $body = trim((string) $body);
        if ($body === '' && $files === []) {
            throw ValidationException::withMessages(['body' => __('Write a message or attach a file.')]);
        }
        $internal = $senderType === 'staff' && $internal;

        $message = DB::transaction(function () use ($inquiry, $senderType, $senderId, $body, $files, $internal): Message {
            $message = $inquiry->messages()->create(['sender_type' => $senderType, 'sender_id' => $senderId, 'body' => $body ?: null, 'internal' => $internal]);
            $this->media->storeMany($inquiry, 'message', $message->id, $files, $senderType, $senderId, ! $internal);

            return $message;
        });
        if (! $internal) {
            NotifyManufacturingMessage::dispatch($message->id)->afterCommit();
        }

        return $message->load('media');
    }

    /**
     * Messages the given side has not read yet are marked read.
     */
    public function markRead(Inquiry $inquiry, string $readerType): void
    {
        $inquiry->messages()->where('sender_type', '!=', $readerType)->where('internal', false)->whereNull('read_at')->update(['read_at' => now()]);
    }

    /**
     * @return array{id: int, from: string, body: ?string, at: ?string, read: bool, attachments: list<array<string, mixed>>}
     */
    public function present(Message $message): array
    {
        return [
            'id' => $message->id,
            'from' => $message->sender_type,
            'body' => $message->body,
            'at' => $message->created_at?->toIso8601String(),
            'read' => $message->read_at !== null,
            'attachments' => $message->media->where('customer_visible', true)->map(fn ($media): array => $this->media->present($media))->values()->all(),
        ];
    }
}
