<?php

namespace Feeder\Core\Enums;

enum CourierTicketStatus: string
{
    case OPEN = 'OPEN';
    case IN_PROGRESS = 'IN_PROGRESS';
    case AWAITING_RESELLER = 'AWAITING_RESELLER';
    case REOPENED = 'REOPENED';
    case RESOLVED = 'RESOLVED';

    public function label(): string
    {
        return match ($this) {
            self::OPEN => 'Open',
            self::IN_PROGRESS => 'In Progress',
            self::AWAITING_RESELLER => 'Awaiting Reseller',
            self::REOPENED => 'Reopened',
            self::RESOLVED => 'Resolved',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::OPEN => 'courier-status-open bg-primary-subtle text-primary-emphasis border border-primary-subtle',
            self::IN_PROGRESS => 'courier-status-in-progress bg-info-subtle text-info-emphasis border border-info-subtle',
            self::AWAITING_RESELLER => 'courier-status-awaiting-reseller bg-warning-subtle text-warning-emphasis border border-warning-subtle',
            self::REOPENED => 'courier-status-reopened bg-danger-subtle text-danger-emphasis border border-danger-subtle',
            self::RESOLVED => 'courier-status-resolved bg-success-subtle text-success-emphasis border border-success-subtle',
        };
    }

    public function isActive(): bool
    {
        return $this !== self::RESOLVED;
    }

    public function isTerminal(): bool
    {
        return $this === self::RESOLVED;
    }

    /**
     * @return list<self>
     */
    public static function activeStatuses(): array
    {
        return [
            self::OPEN,
            self::IN_PROGRESS,
            self::AWAITING_RESELLER,
            self::REOPENED,
        ];
    }

    /**
     * @return list<string>
     */
    public static function activeStatusValues(): array
    {
        return array_map(
            static fn (self $status): string => $status->value,
            self::activeStatuses(),
        );
    }

    /**
     * Authoritative state transition matrix for courier tickets.
     */
    public static function canTransitionTo(self $from, self $to): bool
    {
        return match ($from) {
            self::OPEN => in_array($to, [self::IN_PROGRESS, self::AWAITING_RESELLER], true),
            self::IN_PROGRESS => $to === self::AWAITING_RESELLER,
            self::AWAITING_RESELLER => in_array($to, [self::RESOLVED, self::REOPENED], true),
            self::REOPENED => in_array($to, [self::IN_PROGRESS, self::AWAITING_RESELLER], true),
            self::RESOLVED => false,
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
