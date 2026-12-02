<?php

namespace App\Services\Ai;

use App\Models\User;
use Illuminate\Support\Facades\Schema;

/** Whether AI help is switched on for someone's agency (config/ai.php). Every AI feature asks here. */
class AiAccess
{
    public static function allows(User $user): bool
    {
        if (! config('ai.enabled') || $user->agency_id === null) {
            return false;
        }
        $allowed = trim((string) config('ai.agencies'));
        $listed = $allowed === '*' || in_array((string) $user->agency_id, array_map('trim', explode(',', $allowed)), true);

        // Switched on before the database was updated: stay hidden instead of failing.
        return $listed && Schema::hasTable('ai_usages');
    }
}
