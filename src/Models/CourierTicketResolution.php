<?php

namespace Feeder\Core\Models;

use Feeder\Core\Enums\CourierTicketResolutionOutcome;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class CourierTicketResolution extends Model
{
    protected $table = 'courier_ticket_resolutions';

    protected $fillable = [
        'uuid',
        'ticket_id',
        'attempt_number',
        'proposed_by',
        'summary',
        'proposed_at',
        'outcome',
        'responded_by',
        'responded_at',
        'response_note',
    ];

    protected function casts(): array
    {
        return [
            'attempt_number' => 'integer',
            'proposed_at' => 'datetime',
            'outcome' => CourierTicketResolutionOutcome::class,
            'responded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CourierTicketResolution $resolution): void {
            if (empty($resolution->uuid)) {
                $resolution->uuid = (string) Str::uuid();
            }
        });
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(CourierTicket::class, 'ticket_id');
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by');
    }
}
