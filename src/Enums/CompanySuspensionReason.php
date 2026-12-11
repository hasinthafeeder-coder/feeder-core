<?php

namespace Feeder\Core\Enums;

/**
 * Attribution for CompanyStatus::SUSPENDED without inventing a parallel status system.
 */
enum CompanySuspensionReason: string
{
    case ADMIN = 'ADMIN';
    case MONTHLY_ORDER_TARGET_FINE = 'MONTHLY_ORDER_TARGET_FINE';

    public function label(): string
    {
        return match ($this) {
            self::ADMIN => 'Administrator suspension',
            self::MONTHLY_ORDER_TARGET_FINE => 'Unpaid monthly order-target fine',
        };
    }
}
