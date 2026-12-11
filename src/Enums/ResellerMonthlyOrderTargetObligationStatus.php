<?php

namespace Feeder\Core\Enums;

enum ResellerMonthlyOrderTargetObligationStatus: string
{
    case MET = 'MET';
    case MISSED = 'MISSED';
    case PAID = 'PAID';

    public function label(): string
    {
        return match ($this) {
            self::MET => 'Target met',
            self::MISSED => 'Target missed',
            self::PAID => 'Fine paid',
        };
    }

    public function isOpenFine(): bool
    {
        return $this === self::MISSED;
    }
}
