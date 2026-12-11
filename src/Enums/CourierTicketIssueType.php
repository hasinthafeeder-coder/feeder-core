<?php

namespace Feeder\Core\Enums;

enum CourierTicketIssueType: string
{
    case MISSING_ORDER = 'MISSING_ORDER';
    case DAMAGED_ITEM = 'DAMAGED_ITEM';
    case WRONG_ITEM = 'WRONG_ITEM';
    case OTHER = 'OTHER';

    public function label(): string
    {
        return match ($this) {
            self::MISSING_ORDER => 'Missing Order',
            self::DAMAGED_ITEM => 'Damaged Item / Damaged Return',
            self::WRONG_ITEM => 'Wrong Item Delivered',
            self::OTHER => 'Other',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
