<?php

namespace Feeder\Core\Policies;

use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\CourierTicket;
use Feeder\Core\Models\User;

class CourierTicketPolicy
{
    public function view(User $user, CourierTicket $ticket): bool
    {
        if ($this->isAdminOversight($user)) {
            return true;
        }

        if ($user->isCourierUser()) {
            $assignedServiceId = $user->assignedCourierServiceId();

            return $assignedServiceId !== null
                && $assignedServiceId === (int) $ticket->courier_service_id
                && $user->hasPermission('courier_tickets.view');
        }

        if ($user->isReseller()) {
            return (int) $user->company_id > 0
                && (int) $user->company_id === (int) $ticket->reseller_company_id
                && $user->hasPermission('courier_tickets.view');
        }

        return false;
    }

    public function comment(User $user, CourierTicket $ticket): bool
    {
        if ($ticket->isResolved()) {
            return false;
        }

        if ($user->isCourierUser()) {
            return $this->view($user, $ticket) && $user->hasPermission('courier_tickets.update');
        }

        if ($user->isReseller()) {
            return $this->view($user, $ticket) && $user->hasPermission('courier_tickets.respond');
        }

        return false;
    }

    public function startInvestigation(User $user, CourierTicket $ticket): bool
    {
        return $user->isCourierUser()
            && ! $ticket->isResolved()
            && $this->view($user, $ticket)
            && $user->hasPermission('courier_tickets.update');
    }

    public function proposeResolution(User $user, CourierTicket $ticket): bool
    {
        return $user->isCourierUser()
            && ! $ticket->isResolved()
            && $this->view($user, $ticket)
            && $user->hasPermission('courier_tickets.resolve');
    }

    public function acceptResolution(User $user, CourierTicket $ticket): bool
    {
        return $user->isReseller()
            && ! $ticket->isResolved()
            && $this->view($user, $ticket)
            && $user->hasPermission('courier_tickets.respond');
    }

    public function reopen(User $user, CourierTicket $ticket): bool
    {
        return $user->isReseller()
            && ! $ticket->isResolved()
            && $this->view($user, $ticket)
            && $user->hasPermission('courier_tickets.respond');
    }

    public function adminClose(User $user, CourierTicket $ticket): bool
    {
        if ($ticket->isResolved() || $user->isCourierUser() || $user->isReseller()) {
            return false;
        }

        return $this->isSuperAdmin($user) || $user->hasPermission('courier_tickets.admin.close');
    }

    public function isAdminOversight(User $user): bool
    {
        if ($user->isCourierUser() || $user->isReseller()) {
            return false;
        }

        return $this->isSuperAdmin($user) || $user->hasPermission('courier_tickets.admin.view');
    }

    private function isSuperAdmin(User $user): bool
    {
        $userType = $user->user_type instanceof UserType
            ? $user->user_type->value
            : (string) $user->user_type;

        return $userType === UserType::SUPER_ADMIN->value;
    }
}
