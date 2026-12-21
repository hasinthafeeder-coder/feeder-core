<?php

namespace Feeder\Core\Services\CourierTicket;

use Feeder\Core\Enums\CourierTicketCommentType;
use Feeder\Core\Enums\CourierTicketIssueType;
use Feeder\Core\Enums\CourierTicketResolutionOutcome;
use Feeder\Core\Enums\CourierTicketStatus;
use Feeder\Core\Models\CourierTicket;
use Feeder\Core\Models\CourierTicketComment;
use Feeder\Core\Models\CourierTicketResolution;
use Feeder\Core\Models\CourierTicketStatusHistory;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\User;
use Feeder\Core\Policies\CourierTicketPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CourierTicketService
{
    public function __construct(
        private readonly CourierTicketEligibilityService $eligibility,
        private readonly CourierTicketAttachmentService $attachments,
        private readonly CourierTicketNotificationService $notifications,
        private readonly CourierTicketPolicy $policy,
    ) {}

    /**
     * @param  list<UploadedFile>  $files
     */
    public function createTicket(
        User $reseller,
        Order $order,
        CourierTicketIssueType $issueType,
        ?string $description = null,
        array $files = [],
    ): CourierTicket {
        if (! $this->eligibility->canResellerReportIssue($reseller, $order)) {
            throw new AuthorizationException('This order is not eligible for a courier follow-up ticket.');
        }

        $order->loadMissing('shipment');
        $shipment = $order->shipment;

        if ($shipment === null || (int) $shipment->courier_service_id <= 0 || (int) $shipment->courier_id <= 0) {
            throw ValidationException::withMessages([
                'order' => ['The order does not have a valid dispatched shipment with an assigned courier service.'],
            ]);
        }

        $normalizedDescription = $description !== null ? trim($description) : null;
        if ($normalizedDescription === '') {
            $normalizedDescription = null;
        }

        // Pre-generate uuid and upload to feeder-files before opening a DB transaction.
        $ticketUuid = (string) Str::uuid();
        $preparedAttachments = $this->attachments->uploadMany($ticketUuid, $reseller, 'RESELLER', $files);

        $ticket = DB::transaction(function () use (
            $reseller,
            $order,
            $shipment,
            $issueType,
            $normalizedDescription,
            $ticketUuid,
            $preparedAttachments,
        ): CourierTicket {
            // Prevent duplicate active tickets for the same order and issue type
            $duplicateExists = CourierTicket::query()
                ->where('order_id', $order->id)
                ->where('issue_type', $issueType->value)
                ->whereIn('status', CourierTicketStatus::activeStatusValues())
                ->lockForUpdate()
                ->exists();

            if ($duplicateExists) {
                throw ValidationException::withMessages([
                    'issue_type' => ['An active ticket already exists for this order and issue type.'],
                ]);
            }

            $now = now();
            $ticket = CourierTicket::query()->create([
                'uuid' => $ticketUuid,
                'reference' => $this->generateUniqueReference(),
                'order_id' => $order->id,
                'shipment_id' => $shipment->id,
                'reseller_id' => $order->reseller_id,
                'reseller_company_id' => $order->reseller_company_id,
                'courier_id' => $shipment->courier_id,
                'courier_service_id' => $shipment->courier_service_id,
                'tracking_number' => $shipment->tracking_number,
                'issue_type' => $issueType,
                'status' => CourierTicketStatus::OPEN,
                'description' => $normalizedDescription,
                'last_activity_at' => $now,
                'created_by' => $reseller->id,
                'updated_by' => $reseller->id,
            ]);

            CourierTicketStatusHistory::query()->create([
                'ticket_id' => $ticket->id,
                'from_status' => null,
                'to_status' => CourierTicketStatus::OPEN,
                'actor_id' => $reseller->id,
                'actor_role' => 'RESELLER',
                'note' => 'Ticket created by reseller.',
                'created_at' => $now,
            ]);

            $this->attachments->persistMany($ticket, $reseller, 'RESELLER', $preparedAttachments);

            return $ticket->fresh(['order', 'shipment', 'courier', 'courierService', 'initialAttachments']);
        });

        $this->notifications->notifyTicketCreated($ticket);

        return $ticket;
    }

    public function startInvestigation(User $courier, CourierTicket $ticket, ?string $note = null): CourierTicket
    {
        if (! $this->policy->startInvestigation($courier, $ticket)) {
            throw new AuthorizationException('You are not authorized to investigate this ticket.');
        }

        return DB::transaction(function () use ($courier, $ticket, $note): CourierTicket {
            /** @var CourierTicket $locked */
            $locked = CourierTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [CourierTicketStatus::OPEN, CourierTicketStatus::REOPENED], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Investigation can only be started when the ticket is Open or Reopened.'],
                ]);
            }

            $from = $locked->status;
            $now = now();

            $locked->forceFill([
                'status' => CourierTicketStatus::IN_PROGRESS,
                'last_activity_at' => $now,
                'updated_by' => $courier->id,
            ])->save();

            $cleanNote = $note !== null && trim($note) !== '' ? trim($note) : 'Courier started investigation.';

            CourierTicketStatusHistory::query()->create([
                'ticket_id' => $locked->id,
                'from_status' => $from,
                'to_status' => CourierTicketStatus::IN_PROGRESS,
                'actor_id' => $courier->id,
                'actor_role' => 'COURIER',
                'note' => $cleanNote,
                'created_at' => $now,
            ]);

            if ($note !== null && trim($note) !== '') {
                CourierTicketComment::query()->create([
                    'ticket_id' => $locked->id,
                    'author_id' => $courier->id,
                    'author_role' => 'COURIER',
                    'comment_type' => CourierTicketCommentType::INVESTIGATION_UPDATE,
                    'body' => trim($note),
                ]);
            }

            return $locked->fresh();
        });
    }

    /**
     * @param  list<UploadedFile>  $files
     */
    public function addComment(
        User $actor,
        CourierTicket $ticket,
        string $body,
        array $files = [],
    ): CourierTicketComment {
        if (! $this->policy->comment($actor, $ticket)) {
            throw new AuthorizationException('You are not authorized to comment on this ticket.');
        }

        $body = trim($body);
        if ($body === '') {
            throw ValidationException::withMessages([
                'body' => ['Comment text is required.'],
            ]);
        }

        $actorRole = $actor->isCourierUser() ? 'COURIER' : 'RESELLER';
        $commentType = $actorRole === 'COURIER'
            ? CourierTicketCommentType::INVESTIGATION_UPDATE
            : CourierTicketCommentType::COMMENT;

        $preparedAttachments = $this->attachments->uploadMany((string) $ticket->uuid, $actor, $actorRole, $files);

        $comment = DB::transaction(function () use (
            $actor,
            $ticket,
            $body,
            $actorRole,
            $commentType,
            $preparedAttachments,
        ): CourierTicketComment {
            /** @var CourierTicket $locked */
            $locked = CourierTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

            if ($locked->isResolved()) {
                throw ValidationException::withMessages([
                    'status' => ['Resolved tickets cannot be modified.'],
                ]);
            }

            $now = now();

            // Automatically transition OPEN or REOPENED to IN_PROGRESS when courier posts an update
            if ($actorRole === 'COURIER' && in_array($locked->status, [CourierTicketStatus::OPEN, CourierTicketStatus::REOPENED], true)) {
                $from = $locked->status;
                $locked->status = CourierTicketStatus::IN_PROGRESS;

                CourierTicketStatusHistory::query()->create([
                    'ticket_id' => $locked->id,
                    'from_status' => $from,
                    'to_status' => CourierTicketStatus::IN_PROGRESS,
                    'actor_id' => $actor->id,
                    'actor_role' => 'COURIER',
                    'note' => 'Courier posted an investigation update.',
                    'created_at' => $now,
                ]);
            }

            $locked->last_activity_at = $now;
            $locked->updated_by = $actor->id;
            $locked->save();

            $comment = CourierTicketComment::query()->create([
                'ticket_id' => $locked->id,
                'author_id' => $actor->id,
                'author_role' => $actorRole,
                'comment_type' => $commentType,
                'body' => $body,
            ]);

            $this->attachments->persistMany($locked, $actor, $actorRole, $preparedAttachments, $comment);

            return $comment->fresh(['author', 'attachments']);
        });

        if ($actorRole === 'COURIER') {
            $this->notifications->notifyCourierCommented($ticket->fresh(), (int) $comment->id);
        }

        return $comment;
    }

    /**
     * @param  list<UploadedFile>  $files
     */
    public function proposeResolution(
        User $courier,
        CourierTicket $ticket,
        string $summary,
        array $files = [],
    ): CourierTicketResolution {
        if (! $this->policy->proposeResolution($courier, $ticket)) {
            throw new AuthorizationException('You are not authorized to propose a resolution for this ticket.');
        }

        $summary = trim($summary);
        if ($summary === '') {
            throw ValidationException::withMessages([
                'resolution_summary' => ['A resolution summary is required.'],
            ]);
        }

        $preparedAttachments = $this->attachments->uploadMany((string) $ticket->uuid, $courier, 'COURIER', $files);

        $resolution = DB::transaction(function () use (
            $courier,
            $ticket,
            $summary,
            $preparedAttachments,
        ): CourierTicketResolution {
            /** @var CourierTicket $locked */
            $locked = CourierTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

            if (! CourierTicketStatus::canTransitionTo($locked->status, CourierTicketStatus::AWAITING_RESELLER)) {
                throw ValidationException::withMessages([
                    'status' => ['A resolution cannot be proposed while the ticket is in '.$locked->status->label().' status.'],
                ]);
            }

            $from = $locked->status;
            $now = now();
            $nextAttempt = ((int) $locked->resolutions()->max('attempt_number')) + 1;

            // Mark any prior pending resolution as superseded (defensive)
            $locked->resolutions()
                ->where('outcome', CourierTicketResolutionOutcome::PENDING->value)
                ->update(['outcome' => CourierTicketResolutionOutcome::SUPERSEDED->value]);

            $resolution = CourierTicketResolution::query()->create([
                'ticket_id' => $locked->id,
                'attempt_number' => $nextAttempt,
                'proposed_by' => $courier->id,
                'summary' => $summary,
                'proposed_at' => $now,
                'outcome' => CourierTicketResolutionOutcome::PENDING,
            ]);

            $comment = CourierTicketComment::query()->create([
                'ticket_id' => $locked->id,
                'author_id' => $courier->id,
                'author_role' => 'COURIER',
                'comment_type' => CourierTicketCommentType::PROPOSED_RESOLUTION,
                'body' => $summary,
            ]);

            $this->attachments->persistMany($locked, $courier, 'COURIER', $preparedAttachments, $comment);

            $locked->forceFill([
                'status' => CourierTicketStatus::AWAITING_RESELLER,
                'latest_proposed_resolution' => $summary,
                'latest_proposed_resolution_at' => $now,
                'latest_proposed_resolution_by' => $courier->id,
                'last_activity_at' => $now,
                'updated_by' => $courier->id,
            ])->save();

            CourierTicketStatusHistory::query()->create([
                'ticket_id' => $locked->id,
                'from_status' => $from,
                'to_status' => CourierTicketStatus::AWAITING_RESELLER,
                'actor_id' => $courier->id,
                'actor_role' => 'COURIER',
                'note' => "Proposed resolution (Attempt #{$nextAttempt}).",
                'created_at' => $now,
            ]);

            return $resolution;
        });

        $this->notifications->notifyResolutionProposed($ticket->fresh(), (int) $resolution->id);

        return $resolution;
    }

    public function acceptResolution(User $reseller, CourierTicket $ticket, ?string $note = null): CourierTicket
    {
        if (! $this->policy->acceptResolution($reseller, $ticket)) {
            throw new AuthorizationException('You are not authorized to accept the resolution for this ticket.');
        }

        $updated = DB::transaction(function () use ($reseller, $ticket, $note): CourierTicket {
            /** @var CourierTicket $locked */
            $locked = CourierTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CourierTicketStatus::AWAITING_RESELLER) {
                throw ValidationException::withMessages([
                    'status' => ['Only tickets awaiting reseller confirmation can be accepted.'],
                ]);
            }

            $now = now();
            $cleanNote = $note !== null && trim($note) !== '' ? trim($note) : null;

            $pendingResolution = $locked->resolutions()
                ->where('outcome', CourierTicketResolutionOutcome::PENDING->value)
                ->latest('attempt_number')
                ->first();

            if ($pendingResolution !== null) {
                $pendingResolution->forceFill([
                    'outcome' => CourierTicketResolutionOutcome::ACCEPTED,
                    'responded_by' => $reseller->id,
                    'responded_at' => $now,
                    'response_note' => $cleanNote,
                ])->save();
            }

            CourierTicketComment::query()->create([
                'ticket_id' => $locked->id,
                'author_id' => $reseller->id,
                'author_role' => 'RESELLER',
                'comment_type' => CourierTicketCommentType::RESOLUTION_ACCEPTED,
                'body' => $cleanNote ?? 'Reseller accepted the proposed resolution.',
            ]);

            $locked->forceFill([
                'status' => CourierTicketStatus::RESOLVED,
                'resolved_at' => $now,
                'resolved_by' => $reseller->id,
                'resolved_by_admin' => false,
                'last_activity_at' => $now,
                'updated_by' => $reseller->id,
            ])->save();

            CourierTicketStatusHistory::query()->create([
                'ticket_id' => $locked->id,
                'from_status' => CourierTicketStatus::AWAITING_RESELLER,
                'to_status' => CourierTicketStatus::RESOLVED,
                'actor_id' => $reseller->id,
                'actor_role' => 'RESELLER',
                'note' => $cleanNote ?? 'Resolution accepted by reseller.',
                'created_at' => $now,
            ]);

            return $locked->fresh();
        });

        $this->notifications->notifyResolutionAccepted($updated);

        return $updated;
    }

    /**
     * @param  list<UploadedFile>  $files
     */
    public function reopenTicket(
        User $reseller,
        CourierTicket $ticket,
        string $reason,
        array $files = [],
    ): CourierTicket {
        if (! $this->policy->reopen($reseller, $ticket)) {
            throw new AuthorizationException('You are not authorized to reopen this ticket.');
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => ['A reason is required to reopen the ticket.'],
            ]);
        }

        $preparedAttachments = $this->attachments->uploadMany((string) $ticket->uuid, $reseller, 'RESELLER', $files);

        $updated = DB::transaction(function () use (
            $reseller,
            $ticket,
            $reason,
            $preparedAttachments,
        ): CourierTicket {
            /** @var CourierTicket $locked */
            $locked = CourierTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CourierTicketStatus::AWAITING_RESELLER) {
                throw ValidationException::withMessages([
                    'status' => ['Only tickets awaiting reseller confirmation can be reopened.'],
                ]);
            }

            $now = now();

            $pendingResolution = $locked->resolutions()
                ->where('outcome', CourierTicketResolutionOutcome::PENDING->value)
                ->latest('attempt_number')
                ->first();

            if ($pendingResolution !== null) {
                $pendingResolution->forceFill([
                    'outcome' => CourierTicketResolutionOutcome::REOPENED,
                    'responded_by' => $reseller->id,
                    'responded_at' => $now,
                    'response_note' => $reason,
                ])->save();
            }

            $comment = CourierTicketComment::query()->create([
                'ticket_id' => $locked->id,
                'author_id' => $reseller->id,
                'author_role' => 'RESELLER',
                'comment_type' => CourierTicketCommentType::REOPEN_REASON,
                'body' => $reason,
            ]);

            $this->attachments->persistMany($locked, $reseller, 'RESELLER', $preparedAttachments, $comment);

            $locked->forceFill([
                'status' => CourierTicketStatus::REOPENED,
                'reopened_count' => (int) $locked->reopened_count + 1,
                'last_reopened_at' => $now,
                'last_reopened_by' => $reseller->id,
                'last_reopen_reason' => $reason,
                'last_activity_at' => $now,
                'updated_by' => $reseller->id,
            ])->save();

            CourierTicketStatusHistory::query()->create([
                'ticket_id' => $locked->id,
                'from_status' => CourierTicketStatus::AWAITING_RESELLER,
                'to_status' => CourierTicketStatus::REOPENED,
                'actor_id' => $reseller->id,
                'actor_role' => 'RESELLER',
                'note' => $reason,
                'created_at' => $now,
            ]);

            return $locked->fresh();
        });

        $this->notifications->notifyTicketReopened($updated, (int) $updated->reopened_count);

        return $updated;
    }

    /**
     * Exceptional administrative closure — auditable and explicitly marked as admin-closed,
     * never presented as reseller-confirmed resolution.
     */
    public function adminCloseTicket(User $admin, CourierTicket $ticket, string $reason): CourierTicket
    {
        if (! $this->policy->adminClose($admin, $ticket)) {
            throw new AuthorizationException('You are not authorized to administratively close this ticket.');
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => ['An administrative closure reason is required.'],
            ]);
        }

        return DB::transaction(function () use ($admin, $ticket, $reason): CourierTicket {
            /** @var CourierTicket $locked */
            $locked = CourierTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

            if ($locked->isResolved()) {
                throw ValidationException::withMessages([
                    'status' => ['This ticket is already resolved.'],
                ]);
            }

            $from = $locked->status;
            $now = now();

            CourierTicketComment::query()->create([
                'ticket_id' => $locked->id,
                'author_id' => $admin->id,
                'author_role' => 'ADMIN',
                'comment_type' => CourierTicketCommentType::ADMIN_CLOSURE,
                'body' => $reason,
            ]);

            $locked->forceFill([
                'status' => CourierTicketStatus::RESOLVED,
                'resolved_at' => $now,
                'resolved_by' => $admin->id,
                'resolved_by_admin' => true,
                'admin_closure_reason' => $reason,
                'last_activity_at' => $now,
                'updated_by' => $admin->id,
            ])->save();

            CourierTicketStatusHistory::query()->create([
                'ticket_id' => $locked->id,
                'from_status' => $from,
                'to_status' => CourierTicketStatus::RESOLVED,
                'actor_id' => $admin->id,
                'actor_role' => 'ADMIN',
                'note' => 'Administrative closure: '.$reason,
                'created_at' => $now,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * @param  array{search?: string|null, status?: string|null, issue_type?: string|null, date_from?: string|null, date_to?: string|null, courier_service_id?: int|null}  $filters
     */
    public function paginateForActor(User $actor, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = CourierTicket::query()
            ->with([
                'order',
                'shipment',
                'resellerCompany',
                'courier',
                'courierService',
            ])
            ->orderByDesc('last_activity_at')
            ->orderByDesc('id');

        if ($actor->isCourierUser()) {
            $serviceId = $actor->assignedCourierServiceId();
            if ($serviceId === null) {
                $query->whereRaw('1 = 0');
            } else {
                $query->forCourierService($serviceId);
            }
        } elseif ($actor->isReseller()) {
            $query->forResellerCompany((int) $actor->company_id);
        } elseif ($this->policy->isAdminOversight($actor)) {
            if (! empty($filters['courier_service_id'])) {
                $query->forCourierService((int) $filters['courier_service_id']);
            }
        } else {
            $query->whereRaw('1 = 0');
        }

        return $this->applyFilters($query, $filters)
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @param  array{search?: string|null, status?: string|null, issue_type?: string|null, date_from?: string|null, date_to?: string|null}  $filters
     */
    private function applyFilters(Builder $query, array $filters): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function (Builder $inner) use ($like): void {
                $inner->where('reference', 'like', $like)
                    ->orWhere('tracking_number', 'like', $like)
                    ->orWhereHas('order', fn (Builder $o) => $o->where('order_number', 'like', $like))
                    ->orWhereHas('resellerCompany', fn (Builder $c) => $c->where('name', 'like', $like));
            });
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && CourierTicketStatus::tryFrom($status) !== null) {
            $query->where('status', $status);
        }

        $issueType = trim((string) ($filters['issue_type'] ?? ''));
        if ($issueType !== '' && CourierTicketIssueType::tryFrom($issueType) !== null) {
            $query->where('issue_type', $issueType);
        }

        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        if ($dateFrom !== '') {
            $query->whereDate('created_at', '>=', $dateFrom);
        }

        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        if ($dateTo !== '') {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        return $query;
    }

    private function generateUniqueReference(): string
    {
        $prefix = 'CTK-'.now()->format('Ymd').'-';

        for ($i = 0; $i < 10; $i++) {
            $candidate = $prefix.strtoupper(Str::random(5));
            if (! CourierTicket::query()->where('reference', $candidate)->exists()) {
                return $candidate;
            }
        }

        return $prefix.strtoupper(Str::random(8));
    }
}
