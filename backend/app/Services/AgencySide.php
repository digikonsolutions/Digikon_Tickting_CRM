<?php

namespace App\Services;

use App\Models\EmployeeAssignment;
use App\Models\TicketLoan;

/** What an agency may know about who did something on its work. */
class AgencySide
{
    /** Whether this person has been lent to one of the agency's tickets. */
    public static function helps(int $agencyId, int $userId): bool
    {
        return TicketLoan::query()->where('helper_id', $userId)->whereHas('ticket', fn ($q) => $q->where('agency_id', $agencyId))->exists();
    }

    /**
     * Whether an agency sees this person only as "{agency} Support": our internal roles always, and an employee who has
     * never been this agency's own, such as the manager who added a ticket.
     */
    public static function seesAsSupport(int $agencyId, ?int $userId, ?string $role): bool
    {
        if (in_array($role, ['admin', 'team_lead', 'qa'], true)) {
            return true;
        }

        return $role === 'employee' && $userId !== null
            && ! EmployeeAssignment::query()->where('agency_id', $agencyId)->where('employee_id', $userId)->exists();
    }
}
