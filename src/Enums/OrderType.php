<?php

namespace Feeder\Core\Enums;

enum OrderType: string
{
    case NEW = 'NEW';
    case EXCHANGE = 'EXCHANGE';
    case REORDER = 'REORDER';

    public function label(): string
    {
        return match ($this) {
            self::NEW => 'New',
            self::EXCHANGE => 'Exchange',
            self::REORDER => 'Re-order',
        };
    }

    public function isSupplierFulfillable(): bool
    {
        return $this === self::NEW || $this === self::REORDER;
    }

    /**
     * @return list<string>
     */
    public static function supplierFulfillableValues(): array
    {
        return [
            self::NEW->value,
            self::REORDER->value,
        ];
    }
}
