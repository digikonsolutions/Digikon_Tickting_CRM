<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Support\StaffCapability;

/**
 * The single source of truth for who may see, and who may see internal content on, a ticket.
 *
 * - admin: everything
 * - the assigned employee: the ticket and internal content (an employee in a suspended agency loses access)
 * - owner/client of the ticket's agency (agency must be active): the ticket, never internal content
 * - everyone else: nothing
 */
class TicketAccess
{
    public function canView(User $user, Ticket $ticket): bool
    {
        if ($user->role === Role::Admin) {
            return true;
        }

        if ($this->isAssignedEmployee($user, $ticket) || $this->isLenderOfLent($user, $ticket)) {
            return $user->agency_id === null || $user->agency?->status === 'active';
        }

        if ($this->isSupportStaff($user, $ticket)) {
            return true;
        }

        return $this->isAgencyParticipant($user, $ticket);
    }

    /** Internal comments, internal events and attachments on internal comments. */
    public function canSeeInternal(User $user, Ticket $ticket): bool
    {
        return $user->role === Role::Admin || $this->isAssignedEmployee($user, $ticket) || $this->isLenderOfLent($user, $ticket) || $this->isSupportStaff($user, $ticket);
    }

    /** Staff on a support-module ticket: anyone holding a capability, or the person it is assigned to. */
    public function isSupportStaff(User $user, Ticket $ticket): bool
    {
        return $ticket->usesLifecycle() && StaffCapability::isStaff($user) && (StaffCapability::seesQueue($user) || $ticket->assigned_to_id === $user->id || $ticket->reviewer_id === $user->id);
    }

    public function isAssignedEmployee(User $user, Ticket $ticket): bool
    {
        return $user->role === Role::Employee && ($ticket->workerId() === $user->id || ($ticket->work_item_id === null && $ticket->assigned_to_id === $user->id));
    }

    /** The project's own employee while a helper has the ticket: they still read and comment, but the work is not theirs. */
    private function isLenderOfLent(User $user, Ticket $ticket): bool
    {
        return $user->role === Role::Employee && $ticket->helper_id !== null && $ticket->workItem?->employee_id === $user->id;
    }

    public function isAgencyParticipant(User $user, Ticket $ticket): bool
    {
        return in_array($user->role, [Role::AgencyOwner, Role::AgencyClient], true)
            && $user->agency_id !== null
            && $user->agency_id === $ticket->agency_id
            && $user->agency?->status === 'active';
    }

    /** Owner of the ticket's agency (used for delete rights and notifications). */
    public function isAgencyOwner(User $user, Ticket $ticket): bool
    {
        return $user->role === Role::AgencyOwner && $this->isAgencyParticipant($user, $ticket);
    }

    /** Callers answer 404 so ticket existence is not disclosed. */
    public function authorizeView(User $user, Ticket $ticket): void
    {
        abort_unless($this->canView($user, $ticket), 404);
    }
}
