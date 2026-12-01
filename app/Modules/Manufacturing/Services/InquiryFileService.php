<?php

namespace App\Modules\Manufacturing\Services;

use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\InquiryFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Design files, logos, references and tech packs. Stored on the private local disk and
 * only served through authorised controller routes.
 */
class InquiryFileService
{
    public const DISK = 'local';

    public const MAX_FILES = 15;

    public const MAX_KILOBYTES = 25600;

    public const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'pdf', 'ai', 'eps', 'psd', 'svg', 'zip', 'xlsx', 'xls', 'csv', 'docx'];

    /**
     * @param  array<string, list<UploadedFile>>  $filesByKind
     */
    public function storeMany(Inquiry $inquiry, array $filesByKind, string $uploaderType, ?int $uploaderId): int
    {
        $incoming = collect($filesByKind)->flatten()->count();
        if ($inquiry->files()->count() + $incoming > self::MAX_FILES) {
            throw ValidationException::withMessages(['files' => __('An inquiry can hold at most :max files.', ['max' => self::MAX_FILES])]);
        }

        $stored = 0;
        foreach ($filesByKind as $kind => $files) {
            foreach ($files as $file) {
                $this->store($inquiry, $kind, $file, $uploaderType, $uploaderId);
                $stored++;
            }
        }

        return $stored;
    }

    public function store(Inquiry $inquiry, string $kind, UploadedFile $file, string $uploaderType, ?int $uploaderId): InquiryFile
    {
        $path = $file->store("manufacturing/{$inquiry->workspace_id}/{$inquiry->id}", self::DISK);

        return $inquiry->files()->create([
            'kind' => in_array($kind, InquiryFile::KINDS, true) ? $kind : 'reference',
            'disk' => self::DISK,
            'path' => $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'mime' => $file->getMimeType(),
            'size' => (int) $file->getSize(),
            'uploaded_by_type' => $uploaderType,
            'uploaded_by_id' => $uploaderId,
        ]);
    }

    public function delete(InquiryFile $file): void
    {
        Storage::disk($file->disk)->delete($file->path);
        $file->delete();
    }
}
