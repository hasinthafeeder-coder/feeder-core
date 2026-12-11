<?php

namespace Feeder\Core\Services\CourierTicket;

use Feeder\Core\Models\CourierTicket;
use Feeder\Core\Models\CourierTicketAttachment;
use Feeder\Core\Models\CourierTicketComment;
use Feeder\Core\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CourierTicketAttachmentService
{
    public const DEFAULT_MAX_FILES = 5;

    public const DEFAULT_MAX_FILE_SIZE_KB = 5120; // 5 MB

    /**
     * @var list<string>
     */
    public const ALLOWED_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
        'application/pdf',
    ];

    /**
     * @var array<string, string>
     */
    private const MIME_TO_EXTENSION = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'application/pdf' => 'pdf',
    ];

    public function maxFiles(): int
    {
        return (int) config('feeder.courier_tickets.max_attachments', self::DEFAULT_MAX_FILES);
    }

    public function maxFileSizeKb(): int
    {
        return (int) config('feeder.courier_tickets.max_attachment_size_kb', self::DEFAULT_MAX_FILE_SIZE_KB);
    }

    /**
     * @param  list<UploadedFile>  $files
     * @return list<CourierTicketAttachment>
     */
    public function storeMany(
        CourierTicket $ticket,
        User $uploader,
        string $uploaderRole,
        array $files,
        ?CourierTicketComment $comment = null,
    ): array {
        $files = array_values(array_filter($files, static fn ($f): bool => $f instanceof UploadedFile));
        if ($files === []) {
            return [];
        }

        $maxFiles = $this->maxFiles();
        if (count($files) > $maxFiles) {
            throw ValidationException::withMessages([
                'attachments' => ["You may upload at most {$maxFiles} files at a time."],
            ]);
        }

        $maxBytes = $this->maxFileSizeKb() * 1024;
        $stored = [];

        foreach ($files as $index => $file) {
            if (! $file->isValid()) {
                throw ValidationException::withMessages([
                    "attachments.{$index}" => ['One of the uploaded files is invalid.'],
                ]);
            }

            $mime = (string) ($file->getMimeType() ?: '');
            if (! in_array($mime, self::ALLOWED_MIME_TYPES, true)) {
                throw ValidationException::withMessages([
                    "attachments.{$index}" => ['Only JPG, PNG, WEBP, GIF, and PDF files are allowed.'],
                ]);
            }

            $size = (int) $file->getSize();
            if ($size <= 0 || $size > $maxBytes) {
                $maxMb = round($maxBytes / 1048576, 1);
                throw ValidationException::withMessages([
                    "attachments.{$index}" => ["Each attachment must be smaller than {$maxMb} MB."],
                ]);
            }

            $ext = self::MIME_TO_EXTENSION[$mime] ?? 'bin';
            $generatedName = Str::uuid()->toString().'.'.$ext;
            $directory = 'courier-tickets/'.$ticket->uuid;
            $disk = 'local';

            $path = Storage::disk($disk)->putFileAs($directory, $file, $generatedName);
            if ($path === false) {
                throw ValidationException::withMessages([
                    "attachments.{$index}" => ['Unable to store the uploaded file. Please try again.'],
                ]);
            }

            $safeOriginalName = Str::limit(
                preg_replace('/[^\w.\- ()]/u', '_', basename((string) $file->getClientOriginalName())) ?: $generatedName,
                250,
                ''
            );

            $stored[] = CourierTicketAttachment::query()->create([
                'ticket_id' => $ticket->id,
                'comment_id' => $comment?->id,
                'uploaded_by' => $uploader->id,
                'uploader_role' => $uploaderRole,
                'storage_disk' => $disk,
                'storage_path' => $path,
                'original_name' => $safeOriginalName,
                'mime_type' => $mime,
                'size_bytes' => $size,
            ]);
        }

        return $stored;
    }

    public function streamResponse(CourierTicketAttachment $attachment, bool $download = false): StreamedResponse
    {
        $disk = $attachment->storage_disk ?: 'local';
        $path = (string) $attachment->storage_path;

        // Prevent path traversal
        if ($path === '' || str_contains($path, '..') || ! str_starts_with($path, 'courier-tickets/')) {
            abort(404);
        }

        if (! Storage::disk($disk)->exists($path)) {
            abort(404);
        }

        $disposition = $download ? 'attachment' : 'inline';
        $filename = str_replace(['"', "\r", "\n"], '', (string) $attachment->original_name);

        return Storage::disk($disk)->response($path, $filename, [
            'Content-Type' => $attachment->mime_type,
            'Content-Disposition' => "{$disposition}; filename=\"{$filename}\"",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }
}
