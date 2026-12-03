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
    public const ALL = ['triage', 'builder', 'qa', 'delivery_manager', 'finance'];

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
        return self::isStaff($user) && ($user->role === Role::Admin || ($user->staff_capabilities ?? []) !== []);
    }

    /** Triage and delivery managers route work and make the calls that need judgement. */
    public static function manages(?User $user): bool
    {
        return self::has($user, 'triage', 'delivery_manager');
    }
}
