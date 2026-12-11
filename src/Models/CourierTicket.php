<?php

namespace Feeder\Core\Models;

use Feeder\Core\Enums\CourierTicketIssueType;
use Feeder\Core\Enums\CourierTicketStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class CourierTicket extends Model
{
    protected $table = 'courier_tickets';

    protected $fillable = [
        'uuid',
        'reference',
        'order_id',
        'shipment_id',
        'reseller_id',
        'reseller_company_id',
        'courier_id',
        'courier_service_id',
        'tracking_number',
        'issue_type',
        'status',
        'description',
        'latest_proposed_resolution',
        'latest_proposed_resolution_at',
        'latest_proposed_resolution_by',
        'resolved_at',
        'resolved_by',
        'resolved_by_admin',
        'admin_closure_reason',
        'reopened_count',
        'last_reopened_at',
        'last_reopened_by',
        'last_reopen_reason',
        'last_activity_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'issue_type' => CourierTicketIssueType::class,
            'status' => CourierTicketStatus::class,
            'latest_proposed_resolution_at' => 'datetime',
            'resolved_at' => 'datetime',
            'resolved_by_admin' => 'boolean',
            'reopened_count' => 'integer',
            'last_reopened_at' => 'datetime',
            'last_activity_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CourierTicket $ticket): void {
            if (empty($ticket->uuid)) {
                $ticket->uuid = (string) Str::uuid();
            }
            if ($ticket->status === null) {
                $ticket->status = CourierTicketStatus::OPEN;
            }
            if ($ticket->last_activity_at === null) {
                $ticket->last_activity_at = now();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reseller_id');
    }

    public function resellerCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'reseller_company_id');
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(Courier::class);
    }

    public function courierService(): BelongsTo
    {
        return $this->belongsTo(CourierService::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function proposedResolutionBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'latest_proposed_resolution_by');
    }

    public function resolvedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function lastReopenedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_reopened_by');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(CourierTicketComment::class, 'ticket_id')->orderBy('created_at')->orderBy('id');
    }

    public function resolutions(): HasMany
    {
        return $this->hasMany(CourierTicketResolution::class, 'ticket_id')->orderBy('attempt_number');
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(CourierTicketStatusHistory::class, 'ticket_id')->orderBy('created_at')->orderBy('id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(CourierTicketAttachment::class, 'ticket_id')->orderBy('created_at')->orderBy('id');
    }

    public function initialAttachments(): HasMany
    {
        return $this->hasMany(CourierTicketAttachment::class, 'ticket_id')
            ->whereNull('comment_id')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(CourierTicketNotification::class, 'ticket_id');
    }

    public function isActive(): bool
    {
        $status = $this->status instanceof CourierTicketStatus
            ? $this->status
            : CourierTicketStatus::tryFrom((string) $this->status);

        return $status !== null && $status->isActive();
    }

    public function isResolved(): bool
    {
        return ! $this->isActive();
    }

    public function scopeForCourierService(Builder $query, int $courierServiceId): Builder
    {
        return $query->where('courier_service_id', $courierServiceId);
    }

    public function scopeForResellerCompany(Builder $query, int $companyId): Builder
    {
        return $query->where('reseller_company_id', $companyId);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', CourierTicketStatus::activeStatusValues());
    }
}
