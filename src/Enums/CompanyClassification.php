<?php

namespace Feeder\Core\Enums;

enum CompanyClassification: string
{
    case FULL_TIME = 'FULL_TIME';
    case PART_TIME = 'PART_TIME';

    public function label(): string
    {
        return match ($this) {
            self::FULL_TIME => 'Full-Time',
            self::PART_TIME => 'Part-Time',
        };
    }
}
