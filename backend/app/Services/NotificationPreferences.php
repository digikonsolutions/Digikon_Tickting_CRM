<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\NotificationPreference;
use App\Models\User;

/**
 * Per-user delivery preferences for each notification type.
 *
 * Defaults (when a row is missing): in-app on for everything; email on for needs_input,
 * rescheduled, project, and assignment. `needs_input` in-app can never be turned off (`locked`).
 */
class NotificationPreferences
{
    public const TYPES = [
        'needs_input' => [
            'label' => 'Needs your input',
            'description' => 'A ticket is waiting for your review or an answer.',
            'email_default' => true,
            'locked' => true,
        ],
        'rescheduled' => [
            'label' => 'Schedule changes',
            'description' => 'Delivery dates of a ticket moved.',
            'email_default' => true,
            'locked' => false,
        ],
        'status_changed' => [
            'label' => 'Status updates',
            'description' => 'Changes requested, blocked, approved.',
            'email_default' => false,
            'locked' => false,
        ],
        'comment' => [
            'label' => 'Comments',
            'description' => 'New comments on your tickets.',
            'email_default' => false,
            'locked' => false,
        ],
        'cancelled' => [
            'label' => 'Cancellations',
            'description' => 'A ticket was cancelled.',
            'email_default' => false,
            'locked' => false,
        ],
        'assigned' => [
            'label' => 'New tickets',
            'description' => 'A new ticket was added to your work.',
            'email_default' => false,
            'locked' => false,
        ],
        'project' => [
            'label' => 'Project updates',
            'description' => 'Projects created, cancelled, or completed.',
            'email_default' => true,
            'locked' => false,
        ],
        'timeline' => [
            'label' => 'Timeline reviews',
            'description' => 'A project or ticket timeline needs review, was confirmed, or needs changes.',
            'email_default' => true,
            'locked' => true,
        ],
        'hours' => [
            'label' => 'Hours requests',
            'description' => 'An employee asks for more hours on a ticket, or the answer to your request.',
            'email_default' => true,
            'locked' => false,
        ],
        'feedback' => [
            'label' => 'Feedback',
            'description' => 'Feedback about an employee, and the employee reply.',
            'email_default' => false,
            'locked' => false,
        ],
        'reminder' => [
            'label' => 'Work reminders',
            'description' => 'Work that should start today, and deadlines that are close or missed.',
            'email_default' => false,
            'locked' => false,
        ],
        'queue' => [
            'label' => 'Queue changes',
            'description' => 'Your queue of projects was reordered or changed.',
            'email_default' => false,
            'locked' => false,
        ],
        'rush' => [
            'label' => 'Urgent requests',
            'description' => 'Urgent requests, quotes and their outcome.',
            'email_default' => true,
            'locked' => false,
        ],
        'attendance' => [
            'label' => 'Attendance and leave',
            'description' => 'Reminders, missed check-outs, corrections and leave requests and their decisions.',
            'email_default' => false,
            'locked' => false,
        ],
        'private_report' => [
            'label' => 'Private reports',
            'description' => 'A new private report, a reply or a change of status. The message never contains the report.',
            'email_default' => true,
            'locked' => true,
        ],
        'employee_request' => [
            'label' => 'Employee requests',
            'description' => 'A request is sent, answered or decided, or has been waiting too long.',
            'email_default' => true,
            'locked' => false,
        ],
        'announcement' => [
            'label' => 'Announcements and policies',
            'description' => 'A new announcement or policy for the team.',
            'email_default' => false,
            'locked' => false,
        ],
        'document' => [
            'label' => 'My documents',
            'description' => 'A payslip or document was shared with you.',
            'email_default' => true,
            'locked' => false,
        ],
        'presence' => [
            'label' => 'Presence questions and notices',
            'description' => 'A question about your attendance, or a formal notice and its replies.',
            'email_default' => true,
            'locked' => true,
        ],
        'attendance_activity' => [
            'label' => 'Attendance confirmations',
            'description' => 'A confirmation each time you check in, check out or take a break.',
            'email_default' => false,
            'locked' => false,
        ],
        'team_task' => [
            'label' => 'Team tasks',
            'description' => 'A team task is assigned to you, blocked or ready for review, or someone mentions you on one.',
            'email_default' => false,
            'locked' => false,
            // Internal work: people outside the team never see that this setting exists.
            'team_only' => true,
        ],
        'ad_report' => [
            'label' => 'Ad results',
            'description' => 'A monthly ad results report is ready to read.',
            'email_default' => true,
            'locked' => false,
            'agency_only' => true,
        ],
        'weekly_digest' => [
            'label' => 'Weekly digest',
            'description' => 'Each Monday: last week against the week before, and what is due next. Email only if you turn it on.',
            'email_default' => false,
            // The in-app notice is what stops a week being told twice, so it stays on.
            'locked' => true,
            'agency_only' => true,
        ],
        'projects_report' => [
            'label' => 'Project reports',
            'description' => 'Your agency\'s scheduled summary of where projects stand: how many are on schedule, at risk or late.',
            'email_default' => true,
            'locked' => false,
            // The agency's owner and its clients; not our own team.
            'agency_people' => true,
        ],
        'assignment' => [
            'label' => 'Team assignments',
            'description' => 'Employee holds and assignment updates.',
            'email_default' => true,
            'locked' => false,
        ],
    ];

    /**
     * @return list<array{type: string, label: string, description: string, in_app: bool, email: bool, locked: bool}>
     */
    public function forUser(User $user): array
    {
        $stored = NotificationPreference::query()->where('user_id', $user->id)->get()->keyBy('type');

        $rows = [];
        foreach (self::TYPES as $type => $meta) {
            if (($meta['team_only'] ?? false) && ! in_array($user->role, [Role::Admin, Role::Employee], true)) {
                continue;
            }
            if (($meta['agency_only'] ?? false) && $user->role !== Role::AgencyOwner) {
                continue;
            }
            if (($meta['agency_people'] ?? false) && ! in_array($user->role, [Role::AgencyOwner, Role::AgencyClient], true)) {
                continue;
            }
            $row = $stored->get($type);
            $rows[] = [
                'type' => $type,
                'label' => $meta['label'],
                'description' => $meta['description'],
                'in_app' => $meta['locked'] ? true : ($row?->in_app ?? true),
                'email' => $row?->email ?? $meta['email_default'],
                'locked' => $meta['locked'],
            ];
        }

        return $rows;
    }

    /**
     * Channels to use for one notification type: any of 'database' and 'mail'. Inactive users get none.
     *
     * @return list<string>
     */
    public function channelsFor(User $user, string $type): array
    {
        if (! $user->is_active || ! isset(self::TYPES[$type])) {
            return [];
        }

        $row = collect($this->forUser($user))->firstWhere('type', $type);
        if ($row === null) {
            return [];
        }
        $channels = [];
        if ($row['in_app']) {
            $channels[] = 'database';
        }
        if ($row['email']) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * @param list<array{type: string, in_app?: bool, email?: bool}> $changes
     */
    public function update(User $user, array $changes): void
    {
        foreach ($changes as $change) {
            $type = $change['type'];
            if (! isset(self::TYPES[$type])) {
                continue;
            }
            $meta = self::TYPES[$type];
            $current = collect($this->forUser($user))->firstWhere('type', $type);
            if ($current === null) {
                continue;
            }

            NotificationPreference::query()->updateOrCreate(
                ['user_id' => $user->id, 'type' => $type],
                [
                    'in_app' => $meta['locked'] ? true : (bool) ($change['in_app'] ?? $current['in_app']),
                    'email' => (bool) ($change['email'] ?? $current['email']),
                ]
            );
        }
    }
}
