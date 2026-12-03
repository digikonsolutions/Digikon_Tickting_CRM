<?php

namespace App\Services\Ai;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * Whether AI help is switched on for someone's agency. Every AI feature asks here. Two switches must both be on: the
 * installation's (config/ai.php, which names the agencies that may have it) and the agency owner's own.
 */
class AiAccess
{
    public static function allows(User $user): bool
    {
        return self::offered($user) && self::ownerAllows($user);
    }

    /** Our own administrators and employees (no agency): switched on by the installation's staff switch. */
    public static function staff(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Employee], true) && $user->agency_id === null
            && config('ai.enabled') && config('ai.staff.enabled') && Schema::hasTable('ai_usages');
    }

    /** May this person use the AI conversation: an agency person whose agency has it, or our own staff. */
    public static function conversation(User $user): bool
    {
        return self::allows($user) || self::staff($user);
    }

    /** Switched on for this person's agency by the installation, whatever its owner has chosen. */
    public static function offered(User $user): bool
    {
        if (! config('ai.enabled') || $user->agency_id === null) {
            return false;
        }
        $allowed = trim((string) config('ai.agencies'));
        $listed = $allowed === '*' || in_array((string) $user->agency_id, array_map('trim', explode(',', $allowed)), true);

        // Switched on before the database was updated: stay hidden instead of failing.
        return $listed && Schema::hasTable('ai_usages');
    }

    /** The owner has not turned the helpers off. A database without the column counts as on. */
    public static function ownerAllows(User $user): bool
    {
        return $user->agency?->ai_helper_enabled !== false;
    }
}
