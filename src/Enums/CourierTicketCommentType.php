<?php

namespace Feeder\Core\Enums;

enum CourierTicketCommentType: string
{
    case COMMENT = 'COMMENT';
    case INVESTIGATION_UPDATE = 'INVESTIGATION_UPDATE';
    case PROPOSED_RESOLUTION = 'PROPOSED_RESOLUTION';
    case REOPEN_REASON = 'REOPEN_REASON';
    case RESOLUTION_ACCEPTED = 'RESOLUTION_ACCEPTED';
    case ADMIN_CLOSURE = 'ADMIN_CLOSURE';

    public function label(): string
    {
        return match ($this) {
            self::COMMENT => 'Comment',
            self::INVESTIGATION_UPDATE => 'Investigation Update',
            self::PROPOSED_RESOLUTION => 'Proposed Resolution',
            self::REOPEN_REASON => 'Ticket Reopened',
            self::RESOLUTION_ACCEPTED => 'Resolution Accepted',
            self::ADMIN_CLOSURE => 'Administrative Closure',
        };
    }
}
