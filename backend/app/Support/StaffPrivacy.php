<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AgencyProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Privacy between agencies and the employees who work for them. An employee sees an agency only by its alias (the admin's
 * "name shown to staff", or "Client" and the ticket prefix) and never its owner's or clients' names, emails or phones.
 * The admin, and the employee who is that agency's account manager, still see the real name.
 */
class StaffPrivacy
{
    /** Whether what this viewer reads must be anonymised: employees only (admins and agency users are handled elsewhere). */
    public static function applies(?User $viewer): bool
    {
        return $viewer !== null && $viewer->role === Role::Employee;
    }

    /** The name staff see for the agency. */
    public static function alias(Agency $agency): string
    {
        return filled($agency->staff_alias) ? trim((string) $agency->staff_alias) : 'Client '.($agency->ticket_prefix ?: '#'.$agency->id);
    }

    /** @return list<int> the agencies this employee is the account manager of (they may see these in full) */
    public static function managedAgencyIds(User $viewer): array
    {
        $memo = request()->attributes;
        $key = "staff_privacy.managed.{$viewer->id}";
        if (! $memo->has($key)) {
            $memo->set($key, AgencyProfile::query()->where('account_manager_id', $viewer->id)->pluck('agency_id')->map(fn ($id): int => (int) $id)->all());
        }

        return $memo->get($key);
    }

    /** Whether this viewer must not learn who the agency is. */
    public static function hides(?User $viewer, int|Agency|null $agency): bool
    {
        if (! self::applies($viewer) || $agency === null) {
            return false;
        }
        $id = $agency instanceof Agency ? $agency->id : $agency;

        return ! in_array($id, self::managedAgencyIds($viewer), true);
    }

    /** The agency's name as this viewer may see it. */
    public static function agencyName(?Agency $agency, ?User $viewer): ?string
    {
        if ($agency === null) {
            return null;
        }

        return self::hides($viewer, $agency) ? self::alias($agency) : $agency->name;
    }

    /** A person from the agency (owner or client), as an employee may see them: the agency's alias, no name. */
    public static function agencyPerson(User $person, ?User $viewer): ?array
    {
        if (! self::hides($viewer, $person->agency_id) || ! $person->role->isAgencyRole()) {
            return null;
        }

        return ['id' => null, 'name' => self::alias($person->agency).' (client)', 'role' => 'client'];
    }

    /**
     * Notification and message text for an employee: every agency name becomes its alias and every agency user's name
     * becomes "{alias} (client)". Done once where notifications are sent, so every type is covered.
     */
    public static function redact(?string $text, User $recipient): ?string
    {
        if ($text === null || $text === '' || ! self::applies($recipient)) {
            return $text;
        }
        $managed = self::managedAgencyIds($recipient);
        $pairs = [];
        foreach (Agency::query()->whereNotIn('id', $managed)->get(['id', 'name', 'staff_alias', 'ticket_prefix']) as $agency) {
            if (mb_strlen((string) $agency->name) >= 3) {
                $pairs[(string) $agency->name] = self::alias($agency);
            }
        }
        $people = DB::table('users as u')->join('agencies as a', 'a.id', '=', 'u.agency_id')
            ->whereIn('u.role', [Role::AgencyOwner->value, Role::AgencyMember->value, Role::AgencyClient->value])
            ->whereNotIn('a.id', $managed)->get(['u.name', 'a.id', 'a.staff_alias', 'a.ticket_prefix']);
        foreach ($people as $person) {
            if (mb_strlen((string) $person->name) >= 3) {
                $pairs[(string) $person->name] = (filled($person->staff_alias) ? trim($person->staff_alias) : 'Client '.($person->ticket_prefix ?: '#'.$person->id)).' (client)';
            }
        }
        if ($pairs === []) {
            return $text;
        }
        // Longest names first, so "Alpha Clinic Ltd" is replaced before "Alpha Clinic".
        uksort($pairs, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return str_replace(array_keys($pairs), array_values($pairs), $text);
    }
}
