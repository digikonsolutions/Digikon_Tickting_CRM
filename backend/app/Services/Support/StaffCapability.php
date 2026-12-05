<?php

namespace App\Services\Support;

use App\Enums\Role;
use App\Models\User;

/**
 * Who may do what on the support side. Admins hold every capability; an employee holds the ones saved on their account.
 * An employee with none keeps working their assigned tickets exactly as before. Unless support.employee_dispatch is on,
 * no employee sees the whole queue or routes work, whatever capabilities their account holds.
 */
final class StaffCapability
{
    public const ALL = ['triage', 'builder', 'qa', 'delivery_manager', 'finance', self::AGENCY_MANAGER];

    /** Looks after the agencies they are account manager of (App\Services\Manager). Not a support permission. */
    public const AGENCY_MANAGER = 'agency_manager';

    public static function isStaff(?User $user): bool
    {
        return $user !== null && in_array($user->role, [Role::Admin, Role::Employee, Role::TeamLead, Role::Qa], true);
    }

    public static function has(?User $user, string ...$capabilities): bool
    {
        if (! self::isStaff($user)) {
            return false;
        }
        if ($user->role === Role::Admin) {
            return true;
        }
        $held = $user->staff_capabilities ?? [];
        if (! self::dispatches($user)) {
            $held = array_diff($held, ['triage', 'delivery_manager']);
        }

        return array_intersect($capabilities, $held) !== [];
    }

    /** Whether this person's role may route work at all. */
    public static function dispatches(?User $user): bool
    {
        return $user !== null && ($user->role !== Role::Employee || (bool) config('support.employee_dispatch', false));
    }

    /** Who sees every ticket, not only the ones given to them. */
    public static function seesQueue(?User $user): bool
    {
        return self::any($user) && self::dispatches($user);
    }

    /** Anyone on the support side with at least one capability (or an admin). */
    public static function any(?User $user): bool
    {
        return self::isStaff($user) && ($user->role === Role::Admin || array_diff($user->staff_capabilities ?? [], [self::AGENCY_MANAGER]) !== []);
    }

    /** Whether this person has a manager screen: admins, and staff given the agency manager permission. */
    public static function managesAgencies(?User $user): bool
    {
        return $user !== null && $user->is_active && in_array($user->role, [Role::Admin, Role::Employee], true)
            && self::has($user, self::AGENCY_MANAGER);
    }

    /**
     * Who can be chosen as an agency's account manager.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<User>|\Illuminate\Database\Query\Builder  $query  on the users table
     */
    public static function accountManagerChoices($query): void
    {
        $query->where('is_active', true)->where(fn ($any) => $any->whereIn('role', [Role::Admin->value, Role::TeamLead->value])
            ->orWhere(fn ($staff) => $staff->where('role', Role::Employee->value)->whereJsonContains('staff_capabilities', self::AGENCY_MANAGER)));
    }

    /** Triage and delivery managers route work and make the calls that need judgement. */
    public static function manages(?User $user): bool
    {
        return self::has($user, 'triage', 'delivery_manager');
    }
}
