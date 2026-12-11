<?php

namespace Feeder\Core\Enums;

enum OrderSource: string
{
    case MANUAL = 'MANUAL';
    case META_IMPORT = 'META_IMPORT';
    case API = 'API';
    case WEB = 'WEB';

    public function label(): string
    {
        return match ($this) {
            self::MANUAL => 'Manual',
            self::META_IMPORT => 'Meta Import',
            self::API => 'API',
            self::WEB => 'Web',
        };
    }

    /**
     * Compact labels for list/table surfaces (Call Center, filters chips).
     */
    public function shortLabel(): string
    {
        return match ($this) {
            self::MANUAL => 'Manual',
            self::META_IMPORT => 'Meta',
            self::API => 'API',
            self::WEB => 'Web',
        };
    }
}
