<?php

namespace App\Services\Attendance;

use App\Enums\Role;
use App\Models\User;
use App\Notifications\AttendanceActivityNotice;
use App\Notifications\AttendanceNotice;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;

/** Sends attendance notifications through the app's notifications and preferences. A failed delivery never breaks an action. */
class AttendanceNotifier
{
    private const EMPLOYEE_URL = '/my-work/attendance';

    private const ADMIN_URL = '/admin/attendance/requests';

    /** A confirmation of the employee's own action (quiet; see the preference "Attendance confirmations"). */
    public function activity(User $employee, string $kind, string $title, string $body): void
    {
        $this->send($employee, new AttendanceActivityNotice(['kind' => $kind, 'title' => $title, 'body' => $body, 'url_path' => self::EMPLOYEE_URL]));
    }

    /** News for an employee. With a `$dedupe` key the same notice is never sent twice. */
    public function employee(User $employee, string $kind, string $title, string $body, ?string $dedupe = null, string $url = self::EMPLOYEE_URL): bool
    {
        if ($dedupe !== null && $this->alreadySent($employee, $dedupe)) {
            return false;
        }

        return $this->send($employee, new AttendanceNotice(['kind' => $kind, 'dedupe_key' => $dedupe, 'title' => $title, 'body' => $body, 'url_path' => $url]));
    }

    /** News for every active administrator. */
    public function admins(string $kind, string $title, string $body, string $url = self::ADMIN_URL, ?User $except = null): void
    {
        User::query()->where('role', Role::Admin->value)->where('is_active', true)
            ->when($except, fn ($query) => $query->where('id', '!=', $except->id))
            ->get()
            ->each(fn (User $admin) => $this->send($admin, new AttendanceNotice(['kind' => $kind, 'title' => $title, 'body' => $body, 'url_path' => $url, 'action_text' => 'Review'])));
    }

    private function alreadySent(User $user, string $dedupe): bool
    {
        return DatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->id)
            ->where('data->dedupe_key', $dedupe)
            ->exists();
    }

    private function send(User $user, object $notification): bool
    {
        // Inside a punch's transaction nothing is told until it is really saved.
        $sent = true;
        DB::afterCommit(function () use ($user, $notification, &$sent): void {
            $sent = (bool) rescue(function () use ($user, $notification): bool {
                $user->notifyNow($notification);

                return true;
            }, false);
        });

        return $sent;
    }
}
