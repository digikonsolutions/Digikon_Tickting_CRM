<?php

namespace App\Services;

use App\Models\Agency;

/**
 * The owner's choice for how each kind of "Next action" is handled:
 *  - auto: it runs by itself once a day and shows up in Recent activity, where it can be undone;
 *  - ask:  it waits as a button for the owner (the default);
 *  - off:  it is never suggested.
 * `ai_notes` lets AI word the note that goes to the employee (only where the installation offers AI and the owner has it on).
 */
class ProjectAutomation
{
    public const MODES = ['auto', 'ask', 'off'];

    /** How often the project report is sent: never, every Monday, or on the 1st of the month. */
    public const REPORTS = ['off', 'weekly', 'monthly'];

    /** The most notes one automatic run sends for one agency, so a bad week cannot flood the team. */
    public const MAX_PER_RUN = 10;

    /** @return array{ask_update: string, ai_notes: bool, ticket_ask: string, ticket_ai_notes: bool, report_schedule: string, report_to_clients: bool} */
    public static function for(?Agency $agency): array
    {
        $stored = is_array($agency?->project_automation) ? $agency->project_automation : [];

        return [
            'ask_update' => in_array($stored['ask_update'] ?? null, self::MODES, true) ? $stored['ask_update'] : 'ask',
            'ai_notes' => (bool) ($stored['ai_notes'] ?? false),
            // The same two choices for tickets: late or stuck tickets, and AI wording of the notes on them.
            'ticket_ask' => in_array($stored['ticket_ask'] ?? null, self::MODES, true) ? $stored['ticket_ask'] : 'ask',
            'ticket_ai_notes' => (bool) ($stored['ticket_ai_notes'] ?? false),
            'report_schedule' => in_array($stored['report_schedule'] ?? null, self::REPORTS, true) ? $stored['report_schedule'] : 'off',
            'report_to_clients' => (bool) ($stored['report_to_clients'] ?? false),
        ];
    }

    /** @param  array{ask_update?: string, ai_notes?: bool}  $changes */
    public static function save(Agency $agency, array $changes): array
    {
        $next = [...self::for($agency), ...array_intersect_key($changes, ['ask_update' => 1, 'ai_notes' => 1, 'ticket_ask' => 1, 'ticket_ai_notes' => 1, 'report_schedule' => 1, 'report_to_clients' => 1])];
        $agency->forceFill(['project_automation' => $next])->save();

        return self::for($agency);
    }
}
