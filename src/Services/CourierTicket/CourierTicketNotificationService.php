<?php

namespace Feeder\Core\Services\CourierTicket;

use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Models\CourierTicket;
use Feeder\Core\Models\CourierTicketNotification;
use Feeder\Core\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class CourierTicketNotificationService
{
    public function notifyTicketCreated(CourierTicket $ticket): void
    {
        $courierUsers = $this->activeCourierUsersForService((int) $ticket->courier_service_id);
        $title = "New Courier Ticket {$ticket->reference}";
        $body = "A new {$ticket->issue_type->label()} ticket was opened for order {$ticket->order?->order_number}.";

        $this->deliver(
            ticket: $ticket,
            recipients: $courierUsers,
            eventType: 'TICKET_CREATED',
            eventKey: "created:{$ticket->id}",
            title: $title,
            body: $body,
        );
    }

    public function notifyCourierCommented(CourierTicket $ticket, int $commentId): void
    {
        $resellers = $this->activeResellerUsersForTicket($ticket);
        $title = "Courier Update on {$ticket->reference}";
        $body = "The courier posted an investigation update on ticket {$ticket->reference}.";

        $this->deliver(
            ticket: $ticket,
            recipients: $resellers,
            eventType: 'COURIER_COMMENTED',
            eventKey: "comment:{$commentId}",
            title: $title,
            body: $body,
        );
    }

    public function notifyResolutionProposed(CourierTicket $ticket, int $resolutionId): void
    {
        $resellers = $this->activeResellerUsersForTicket($ticket);
        $title = "Resolution Proposed for {$ticket->reference}";
        $body = "The courier proposed a resolution for ticket {$ticket->reference}. Please review and accept or reopen.";

        $this->deliver(
            ticket: $ticket,
            recipients: $resellers,
            eventType: 'RESOLUTION_PROPOSED',
            eventKey: "resolution_proposed:{$resolutionId}",
            title: $title,
            body: $body,
        );
    }

    public function notifyTicketReopened(CourierTicket $ticket, int $reopenCount): void
    {
        $courierUsers = $this->activeCourierUsersForService((int) $ticket->courier_service_id);
        $title = "Ticket {$ticket->reference} Reopened";
        $body = "The reseller reopened ticket {$ticket->reference} for further investigation.";

        $this->deliver(
            ticket: $ticket,
            recipients: $courierUsers,
            eventType: 'TICKET_REOPENED',
            eventKey: "reopened:{$ticket->id}:{$reopenCount}",
            title: $title,
            body: $body,
        );
    }

    public function notifyResolutionAccepted(CourierTicket $ticket): void
    {
        $courierUsers = $this->activeCourierUsersForService((int) $ticket->courier_service_id);
        $title = "Resolution Accepted for {$ticket->reference}";
        $body = "The reseller accepted the proposed resolution. Ticket {$ticket->reference} is now resolved.";

        $this->deliver(
            ticket: $ticket,
            recipients: $courierUsers,
            eventType: 'RESOLUTION_ACCEPTED',
            eventKey: "resolved:{$ticket->id}",
            title: $title,
            body: $body,
        );
    }

    public function markReadForUser(CourierTicket $ticket, User $user): void
    {
        CourierTicketNotification::query()
            ->where('ticket_id', $ticket->id)
            ->where('recipient_user_id', $user->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    public function unreadCountForUser(User $user): int
    {
        return CourierTicketNotification::query()
            ->where('recipient_user_id', $user->id)
            ->whereNull('read_at')
            ->count();
    }

    /**
     * @param  Collection<int, User>  $recipients
     */
    private function deliver(
        CourierTicket $ticket,
        Collection $recipients,
        string $eventType,
        string $eventKey,
        string $title,
        string $body,
    ): void {
        foreach ($recipients as $recipient) {
            $dedupeKey = "ct:{$eventKey}:u:{$recipient->id}";

            CourierTicketNotification::query()->firstOrCreate(
                ['dedupe_key' => $dedupeKey],
                [
                    'ticket_id' => $ticket->id,
                    'recipient_user_id' => $recipient->id,
                    'event_type' => $eventType,
                    'title' => $title,
                    'body' => $body,
                ]
            );
        }
    }

    /**
     * @return Collection<int, User>
     */
    private function activeCourierUsersForService(int $courierServiceId): Collection
    {
        return User::query()
            ->where('status', UserStatus::ACTIVE->value)
            ->whereNull('deleted_at')
            ->whereHas('courierAssignment', fn (Builder $q) => $q->where('courier_service_id', $courierServiceId))
            ->whereHas('role', fn (Builder $q) => $q->where('slug', 'courier')->whereNull('deleted_at'))
            ->get();
    }

    /**
     * @return Collection<int, User>
     */
    private function activeResellerUsersForTicket(CourierTicket $ticket): Collection
    {
        return User::query()
            ->where('company_id', $ticket->reseller_company_id)
            ->where('status', UserStatus::ACTIVE->value)
            ->whereNull('deleted_at')
            ->get();
    }
}
