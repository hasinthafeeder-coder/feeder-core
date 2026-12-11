<?php

namespace Feeder\Core\Models;

use Feeder\Core\Enums\CourierTicketStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class CourierTicketStatusHistory extends Model
{
    public $timestamps = false;

    protected $table = 'courier_ticket_status_histories';

    protected $fillable = [
        'uuid',
        'ticket_id',
        'from_status',
        'to_status',
        'actor_id',
        'actor_role',
        'note',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'from_status' => CourierTicketStatus::class,
            'to_status' => CourierTicketStatus::class,
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CourierTicketStatusHistory $history): void {
            if (empty($history->uuid)) {
                $history->uuid = (string) Str::uuid();
            }
            if ($history->created_at === null) {
                $history->created_at = now();
            }
        });
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(CourierTicket::class, 'ticket_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
