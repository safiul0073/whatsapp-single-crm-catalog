<?php

namespace App\Modules\Manufacturing\Services;

use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\Media;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Stores sample and production photos/videos, payment proofs, message attachments and
 * shipment documents on the private local disk, scoped to an inquiry.
 */
class MediaService
{
    public const DISK = 'local';

    public const FILE_KILOBYTES = 25600;

    public const VIDEO_KILOBYTES = 204800;

    public const DOCUMENT_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'heic', 'pdf', 'ai', 'eps', 'psd', 'svg', 'zip', 'xlsx', 'xls', 'csv', 'docx'];

    public const VIDEO_EXTENSIONS = ['mp4', 'mov', 'webm', 'm4v'];

    public const PROOF_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'heic', 'pdf'];

    /**
     * @return list<string|Rule>
     */
    public static function fileRules(bool $allowVideo): array
    {
        $extensions = $allowVideo ? [...self::DOCUMENT_EXTENSIONS, ...self::VIDEO_EXTENSIONS] : self::DOCUMENT_EXTENSIONS;

        return ['file', 'max:'.($allowVideo ? self::VIDEO_KILOBYTES : self::FILE_KILOBYTES), 'extensions:'.implode(',', $extensions)];
    }

    /**
     * @param  iterable<UploadedFile>  $files
     * @return list<Media>
     */
    public function storeMany(Inquiry $inquiry, string $ownerType, int $ownerId, iterable $files, string $uploaderType, ?int $uploaderId, bool $customerVisible = true): array
    {
        $stored = [];
        foreach ($files as $file) {
            $stored[] = $this->store($inquiry, $ownerType, $ownerId, $file, $uploaderType, $uploaderId, $customerVisible);
        }

        return $stored;
    }

    public function store(Inquiry $inquiry, string $ownerType, int $ownerId, UploadedFile $file, string $uploaderType, ?int $uploaderId, bool $customerVisible = true): Media
    {
        $mime = (string) $file->getMimeType();
        $path = $file->store("manufacturing/{$inquiry->workspace_id}/{$inquiry->id}/{$ownerType}", self::DISK);

        return Media::query()->create([
            'workspace_id' => $inquiry->workspace_id,
            'inquiry_id' => $inquiry->id,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'kind' => str_starts_with($mime, 'image/') ? 'photo' : (str_starts_with($mime, 'video/') ? 'video' : 'file'),
            'disk' => self::DISK,
            'path' => $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'mime' => $mime,
            'size' => (int) $file->getSize(),
            'customer_visible' => $customerVisible,
            'uploaded_by_type' => $uploaderType,
            'uploaded_by_id' => $uploaderId,
        ]);
    }

    public function delete(Media $media): void
    {
        Storage::disk($media->disk)->delete($media->path);
        $media->delete();
    }

    /**
     * @return array{id: int, kind: string, name: string, mime: ?string, size: int, at: ?string}
     */
    public function present(Media $media): array
    {
        return [
            'id' => $media->id,
            'kind' => $media->kind,
            'name' => $media->original_name,
            'mime' => $media->mime,
            'size' => (int) $media->size,
            'at' => $media->created_at?->toIso8601String(),
        ];
    }
}
