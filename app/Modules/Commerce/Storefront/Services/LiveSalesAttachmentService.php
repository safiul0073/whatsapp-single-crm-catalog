<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Photos, videos, voice messages and documents sent in Live Chat. They are kept on the private
 * disk and only streamed to the two sides of the chat.
 */
class LiveSalesAttachmentService
{
    /** The chat stops a recording at five minutes; the counter may run a moment longer. */
    public const MAX_VOICE_SECONDS = 305;

    public const MAX_KB = 16384;

    private const DISK = 'local';

    private const IMAGES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    private const VIDEOS = ['video/mp4', 'video/quicktime', 'video/webm'];

    private const SOUNDS = ['audio/mpeg', 'audio/mp4', 'audio/x-m4a', 'audio/aac', 'audio/ogg', 'application/ogg', 'audio/wav', 'audio/x-wav', 'audio/webm'];

    private const DOCUMENTS = [
        'application/pdf', 'text/plain', 'text/csv',
        'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'file' => ['nullable', 'file', 'max:'.self::MAX_KB, 'mimetypes:'.implode(',', [...self::IMAGES, ...self::VIDEOS, ...self::SOUNDS, ...self::DOCUMENTS])],
            // A recording made in the chat; browsers save these in video containers.
            'voice' => ['nullable', 'boolean'],
            'seconds' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_VOICE_SECONDS],
        ];
    }

    /** The largest upload this server accepts, for the browser to check before sending. */
    public static function maxBytes(): int
    {
        return (int) min(self::MAX_KB * 1024, UploadedFile::getMaxFilesize());
    }

    /**
     * Stores an upload and returns the message kind with its details.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function store(int $workspaceId, UploadedFile $file, bool $voice, ?int $seconds): array
    {
        $mime = (string) $file->getMimeType();
        $kind = match (true) {
            in_array($mime, self::IMAGES, true) => 'image',
            in_array($mime, self::SOUNDS, true), $voice && in_array($mime, ['video/webm', 'video/mp4'], true) => 'audio',
            in_array($mime, self::VIDEOS, true) => 'video',
            default => 'file',
        };
        $path = $file->store('live-chat/'.$workspaceId, self::DISK);
        abort_unless($path, 500, __('The file could not be saved. Try again.'));
        $name = Str::limit(trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', ' ', $file->getClientOriginalName())), 120, '');

        return [$kind, [
            'path' => $path,
            'mime' => $kind === 'audio' ? str_replace(['video/', 'application/ogg'], ['audio/', 'audio/ogg'], $mime) : $mime,
            'name' => $name !== '' ? $name : __('File'),
            'size' => (int) $file->getSize(),
            'seconds' => $kind === 'audio' ? $seconds : null,
        ]];
    }

    /** Streams a file, with range support so phones can play sound and video. */
    public function response(LiveSalesMessage $message): BinaryFileResponse
    {
        $meta = (array) $message->meta;
        abort_unless(filled($meta['path'] ?? null) && Storage::disk(self::DISK)->exists($meta['path']), 404);
        $response = response()->file(Storage::disk(self::DISK)->path($meta['path']), [
            'Content-Type' => $meta['mime'],
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
        $response->setPrivate()->setMaxAge(3600);
        $response->setContentDisposition($message->kind === 'file' ? 'attachment' : 'inline', $meta['name'], Str::ascii(str_replace('%', '', $meta['name'])) ?: 'file');

        return $response;
    }
}
