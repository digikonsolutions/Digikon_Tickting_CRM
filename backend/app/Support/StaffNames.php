<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\User;

/** Agencies see our employees by first name only, so a full name cannot be used to find them elsewhere. */
class StaffNames
{
    /**
     * A name one of the agency's own people also has is left alone, so their details are never rewritten.
     *
     * @return array<string, string> full name => first name, longest first
     */
    public static function short(?int $agencyId): array
    {
        $names = [];
        $theirs = User::query()->where('agency_id', $agencyId)->where('role', '!=', Role::Employee->value)->select('name');
        foreach (User::query()->where('role', Role::Employee->value)->whereNotIn('name', $theirs)->pluck('name') as $full) {
            $full = trim((string) $full);
            $first = (string) strtok($full, ' ');
            if ($first !== '' && $first !== $full) {
                $names[$full] = $first;
            }
        }
        uksort($names, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $names;
    }
}
