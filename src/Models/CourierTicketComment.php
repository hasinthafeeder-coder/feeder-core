<?php

namespace Feeder\Core\Models;

use Feeder\Core\Enums\CourierTicketCommentType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class CourierTicketComment extends Model
{
    protected $table = 'courier_ticket_comments';

    protected $fillable = [
        'uuid',
        'ticket_id',
        'author_id',
        'author_role',
        'comment_type',
        'body',
    ];

    protected function casts(): array
    {
        return [
            'comment_type' => CourierTicketCommentType::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CourierTicketComment $comment): void {
            if (empty($comment->uuid)) {
                $comment->uuid = (string) Str::uuid();
            }
        });
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(CourierTicket::class, 'ticket_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(CourierTicketAttachment::class, 'comment_id')->orderBy('created_at')->orderBy('id');
    }
}
