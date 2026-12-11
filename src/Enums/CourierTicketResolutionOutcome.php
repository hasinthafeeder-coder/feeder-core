<?php

namespace Feeder\Core\Enums;

enum CourierTicketResolutionOutcome: string
{
    case PENDING = 'PENDING';
    case ACCEPTED = 'ACCEPTED';
    case REOPENED = 'REOPENED';
    case SUPERSEDED = 'SUPERSEDED';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Pending Confirmation',
            self::ACCEPTED => 'Accepted by Reseller',
            self::REOPENED => 'Reopened by Reseller',
            self::SUPERSEDED => 'Superseded',
        };
    }
}
