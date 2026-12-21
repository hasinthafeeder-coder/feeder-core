<?php

namespace Feeder\Core\Services\CourierTicket;

use Feeder\Core\Enums\ApplicationType;
use Feeder\Core\Enums\FileCategory;
use Feeder\Core\Models\CourierTicket;
use Feeder\Core\Models\CourierTicketAttachment;
use Feeder\Core\Models\CourierTicketComment;
use Feeder\Core\Models\File;
use Feeder\Core\Models\User;
use Feeder\Core\Policies\CourierTicketPolicy;
use Feeder\Core\Services\FileService;
use Feeder\Core\Services\UuidService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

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

    public function __construct(
        private readonly FileService $files,
        private readonly CourierTicketPolicy $policy,
    ) {}

    public function maxFiles(): int
    {
        return (int) config('feeder.courier_tickets.max_attachments', self::DEFAULT_MAX_FILES);
    }

    public function maxFileSizeKb(): int
    {
        return (int) config('feeder.courier_tickets.max_attachment_size_kb', self::DEFAULT_MAX_FILE_SIZE_KB);
    }

    /**
     * Upload attachments to feeder-files before any DB transaction is opened.
     *
     * @param  list<UploadedFile>  $files
     * @return list<array{uuid: string, original_name: string, mime_type: string, size_bytes: int}>
     */
    public function uploadMany(
        string $ticketUuid,
        User $uploader,
        string $uploaderRole,
        array $files,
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
        $prepared = [];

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

            $uploaded = $this->uploadToFileServer($ticketUuid, $uploader, $uploaderRole, $file, $index);

            $safeOriginalName = Str::limit(
                preg_replace('/[^\w.\- ()]/u', '_', basename((string) ($uploaded['original_name'] ?? $file->getClientOriginalName()))) ?: 'attachment',
                250,
                ''
            );

            $prepared[] = [
                'uuid' => $uploaded['uuid'],
                'original_name' => $safeOriginalName,
                'mime_type' => $mime,
                'size_bytes' => $size,
            ];
        }

        return $prepared;
    }

    /**
     * Persist previously uploaded feeder-files references on the ticket.
     *
     * @param  list<array{uuid: string, original_name: string, mime_type: string, size_bytes: int}>  $prepared
     * @return list<CourierTicketAttachment>
     */
    public function persistMany(
        CourierTicket $ticket,
        User $uploader,
        string $uploaderRole,
        array $prepared,
        ?CourierTicketComment $comment = null,
    ): array {
        if ($prepared === []) {
            return [];
        }

        $stored = [];

        foreach ($prepared as $item) {
            $stored[] = CourierTicketAttachment::query()->create([
                'ticket_id' => $ticket->id,
                'comment_id' => $comment?->id,
                'uploaded_by' => $uploader->id,
                'uploader_role' => $uploaderRole,
                'storage_disk' => 'feeder-files',
                'storage_path' => null,
                'file_uuid' => $item['uuid'],
                'original_name' => $item['original_name'],
                'mime_type' => $item['mime_type'],
                'size_bytes' => $item['size_bytes'],
            ]);
        }

        return $stored;
    }

    /**
     * Validate, upload to feeder-files, and persist attachment rows.
     *
     * Prefer uploadMany() + persistMany() when a DB transaction is involved so
     * remote uploads never hold row locks.
     *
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
        $prepared = $this->uploadMany((string) $ticket->uuid, $uploader, $uploaderRole, $files);

        return $this->persistMany($ticket, $uploader, $uploaderRole, $prepared, $comment);
    }

    public function streamResponse(CourierTicketAttachment $attachment, bool $download = false): Response
    {
        $fileUuid = strtoupper(trim((string) $attachment->file_uuid));

        if ($fileUuid !== '') {
            return $this->streamFromFileServer($attachment, $fileUuid, $download);
        }

        return $this->streamFromLegacyLocalDisk($attachment, $download);
    }

    /**
     * Portal file-proxy gate for COURIER_TICKET_ATTACHMENT.
     *
     * Non-ticket files keep their existing access rules. Ticket attachments require
     * the actor to pass CourierTicketPolicy::view for the linked ticket.
     */
    public function authorizeFileAccess(User $actor, string $fileUuid): void
    {
        $fileUuid = strtoupper(trim($fileUuid));

        if ($fileUuid === '') {
            abort(404);
        }

        $attachment = CourierTicketAttachment::query()
            ->where('file_uuid', $fileUuid)
            ->first();

        $file = File::query()->where('uuid', $fileUuid)->first();
        $isCourierTicketAttachment = $attachment !== null
            || ($file !== null && (string) $file->category === FileCategory::COURIER_TICKET_ATTACHMENT->value);

        if (! $isCourierTicketAttachment) {
            return;
        }

        if ($attachment === null) {
            abort(403);
        }

        $ticket = $attachment->ticket()->first();

        if ($ticket === null || ! $this->policy->view($actor, $ticket)) {
            abort(403);
        }
    }

    /**
     * @return array{uuid: string, original_name: ?string}
     */
    private function uploadToFileServer(
        string $ticketUuid,
        User $uploader,
        string $uploaderRole,
        UploadedFile $file,
        int $index,
    ): array {
        $application = strtoupper($uploaderRole) === 'RESELLER'
            ? ApplicationType::RESELLER->value
            : ApplicationType::ADMIN->value;

        $entityUuid = $this->resolveFeederFilesEntityUuid($ticketUuid);
        $uploadedBy = $this->resolveFeederFilesActorUuid($uploader->uuid);

        try {
            $response = $this->files->upload(
                $file,
                $application,
                'COURIER_TICKET',
                $entityUuid,
                FileCategory::COURIER_TICKET_ATTACHMENT->value,
                $uploadedBy,
                [
                    'ticket_uuid' => $ticketUuid,
                    'uploader_role' => $uploaderRole,
                ],
            );
        } catch (RequestException|ConnectionException|Throwable $e) {
            report($e);

            throw ValidationException::withMessages([
                "attachments.{$index}" => ['Unable to store the uploaded file. Please try again.'],
            ]);
        }

        $uuid = strtoupper(trim((string) data_get($response, 'file.uuid')));

        if ($uuid === '' || preg_match('/^[A-Z0-9]{10}$/', $uuid) !== 1) {
            throw ValidationException::withMessages([
                "attachments.{$index}" => ['Unable to store the uploaded file. Please try again.'],
            ]);
        }

        return [
            'uuid' => $uuid,
            'original_name' => data_get($response, 'file.original_name'),
        ];
    }

    private function streamFromFileServer(
        CourierTicketAttachment $attachment,
        string $fileUuid,
        bool $download,
    ): Response {
        try {
            $remote = $download
                ? $this->files->download($fileUuid)
                : $this->files->view($fileUuid);
        } catch (Throwable $e) {
            report($e);
            abort(404);
        }

        if ($remote->status() === 404) {
            abort(404);
        }

        if (! $remote->successful()) {
            abort(502);
        }

        $disposition = $download ? 'attachment' : 'inline';
        $filename = str_replace(['"', "\r", "\n"], '', (string) $attachment->original_name);
        $contentType = $remote->header('Content-Type') ?: (string) $attachment->mime_type;

        return response($remote->body(), 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => "{$disposition}; filename=\"{$filename}\"",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    private function streamFromLegacyLocalDisk(
        CourierTicketAttachment $attachment,
        bool $download,
    ): StreamedResponse {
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

    /**
     * feeder-files entity_uuid must be exactly 10 characters.
     */
    private function resolveFeederFilesEntityUuid(string $ticketUuid): string
    {
        $ticketUuid = trim($ticketUuid);
        $compact = strtoupper(str_replace('-', '', $ticketUuid));

        if (strlen($compact) >= 10) {
            return substr($compact, 0, 10);
        }

        return UuidService::generate();
    }

    /**
     * feeder-files uploaded_by is optional but must be exactly 10 characters when present.
     */
    private function resolveFeederFilesActorUuid(?string $actorUuid): ?string
    {
        $actorUuid = is_string($actorUuid) ? trim($actorUuid) : '';

        if (strlen($actorUuid) === 10) {
            return strtoupper($actorUuid);
        }

        return null;
    }
}
