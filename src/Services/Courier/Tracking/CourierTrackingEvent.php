<?php

namespace Feeder\Core\Services\Courier\Tracking;

final class CourierTrackingEvent
{
    public function __construct(
        public readonly string $status,
        public readonly ?string $statusColor = null,
        public readonly ?string $occurredAt = null,
        public readonly ?string $occurredAtFormatted = null,
        public readonly ?string $relativeTime = null,
        public readonly ?string $location = null,
        public readonly ?string $remarks = null,
        public readonly ?string $actor = null,
    ) {
    }

    /**
     * @return array{
     *     status: string,
     *     status_color: ?string,
     *     occurred_at: ?string,
     *     occurred_at_formatted: ?string,
     *     relative_time: ?string,
     *     location: ?string,
     *     remarks: ?string,
     *     actor: ?string
     * }
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'status_color' => $this->statusColor,
            'occurred_at' => $this->occurredAt,
            'occurred_at_formatted' => $this->occurredAtFormatted,
            'relative_time' => $this->relativeTime,
            'location' => $this->location,
            'remarks' => $this->remarks,
            'actor' => $this->actor,
        ];
    }
}
