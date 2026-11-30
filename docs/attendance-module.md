# Attendance module: plan and decisions

For a remote team of 50+. Attendance is **account-based and server-timed**: no camera, selfie, GPS or location, and no
use of browser activity or project time as proof. The server's clock is the only source of a punch time. A punch can be
confirmed with the employee's approved phone (section 11): the phone checks a fingerprint, face or screen lock itself,
and no biometric ever reaches the server.

## 1. What exists and what we reuse
- Roles: `employee` does self-service, `admin` manages. Team lead and QA have no workspace, so they get nothing here.
- Notifications: the existing `TicketNotification` family, `NotificationPreferences` and the bell. We add two types
  (`attendance`, `attendance_activity`), so users control them in the existing settings page.
- Scheduler: `routes/console.php` (two new commands). Time tracking (`time_entries`) stays separate; it is only *shown*
  beside attendance as "tracked on tickets".
- UI: `components/ui` (Card, Badge, Tabs, Modal, Drawer, Table, FilterChips, Pagination…), tokens in `index.css`.
- Timezone: each employee's `employee_profiles.timezone`, else the policy timezone, else `app.timezone`.

## 2. Definitions (shown to users as written here)
- **Attendance duration** = check-out − check-in.
- **Working time** = attendance duration − breaks.
- **Tracked on tickets/projects** = `time_entries` of that day. Informational only; never changes attendance.
- **Day** = the employee's local calendar date of the check-in (`work_date`). One record per employee per day.

## 3. Policy (admin, `attendance_settings`; per-employee overrides in `attendance_schedules`)
Defaults: 6 expected working hours a day (360 min, half-day line 180 min), 36 a week, shift 10:00-17:00, Monday to Saturday (Sunday off), 15 min grace. Changing the working days applies from that day; earlier dates keep the old ones. Timezone · workdays (ISO weekdays; the rest are weekly offs) · shift start/end · expected minutes · late grace ·
half-day threshold (working time below it = half day) · break allowance · overtime on/off and threshold · auto-close
window after shift end · reminder timings · how many days back a correction may be requested.
Company holidays: `attendance_holidays`. Leave: types and yearly allowances in `config/attendance.php`, per-employee
overrides in `leave_allowances`.

## 4. Statuses
`present` · `late` · `half_day` · `absent` · `on_leave` · `holiday` · `weekly_off` · `incomplete`.
Stored for days with a record; derived for days without one (holiday → leave → weekly off → absent when the day is over).
Priority for a record: incomplete > half day > late > present. `is_late` is kept separately so a late half day shows both.
Working on a weekly off or holiday is allowed and counts as present (flagged "worked on a day off").

## 5. Reliability rules
- Actions are **idempotent state transitions** locked per employee-day: a repeated check-in, check-out, break start or
  break end returns the current state (`repeated: true`), never a second row. Safe after a network retry or from two devices.
- Check-in after check-out the same day is refused with a pointer to "request a correction" (no duplicate days).
- Check-out ends any open break at that moment. Only one break is open at a time; breaks need an active check-in.
- Forgotten check-out: `attendance:close-stale` closes the day at the scheduled shift end (or the check-in if later) once the
  auto-close window passes (and always before the next shift starts), marks it **incomplete + auto-closed**, counts **no
  working hours or overtime** for it, and notifies the employee to request a correction.
- **Work needs attendance.** Employees start tickets, projects and timers only while checked in, add time by hand only to
  days they attended, and start nothing on approved leave. `ATTENDANCE_REQUIRE_CHECK_IN=false` switches this off.
- A forgotten day stays open until an hour before the next shift. Checking out after more than 10 working hours asks for
  confirmation. Checking in again the same day reopens the record; the time away is not counted.
- **Normal hours, overtime and day-off work are separate.** Overtime (workdays, beyond the expected time plus the
  threshold) and all work on a weekly off or holiday wait for an administrator's approval (Requests, Extra hours).
  Changing a day's hours asks for a new decision. The week is measured against 36 normal hours.
- Times typed in the team timezone are stored as the real moment (earlier versions stored them shifted).
- **Signing out is not checking out.** An employee who is checked in (or has a ticket timer running) is asked: check out and
  sign out, sign out and stay checked in, or cancel. Signing out while open also sends a notice. Checking out stops a
  running ticket timer.
- On a shift that runs past midnight, a punch before that shift ends belongs to the day it started.
- Nobody is late on a weekly off or holiday. A half day of leave still allows check-in. Leave cannot be approved for a day
  that already has attendance. Admins cannot record a time that has not happened.
- Reports count a person from their joining date and keep deactivated employees for the days they worked. An account with
  attendance or leave history cannot be deleted, only deactivated.
- Corrections: one pending request per employee per date; approving applies it with a before/after audit row; admins can
  also edit directly (reason required, audited). Leave blocks self check-in on approved leave days.

## 6. API (all under `/api`, session auth)
Employee (`role:employee`): `GET attendance/today`, `POST attendance/{check-in|check-out|break/start|break/end}`,
`GET attendance/days?from&to`, `GET attendance/corrections`, `POST attendance/corrections`, `DELETE attendance/corrections/{id}`,
`GET attendance/leave`, `POST attendance/leave`, `DELETE attendance/leave/{id}`.
Admin (`role:admin`, prefix `admin/attendance`): `overview?date`, `records`, `employees/{id}?month`, `records` (PUT edit),
`corrections` (+ approve/reject), `leave` (+ approve/reject), `allowances`, `settings` (GET/PUT), `holidays`, `schedules/{id}`,
`report?from&to&type&format=json|csv`.

## 7. Notifications
In-app (and optional email) for: check-in, check-out, break start/end (type `attendance_activity`); missed check-out,
check-in reminder, check-out reminder, correction and leave submissions (to admins) and decisions (to the employee) (type `attendance`).
Reminders and auto-close run from the scheduler and carry a dedupe key, so they are sent once.

## 8. Screens
Employee `/my-work/attendance` (Today · Calendar · History · Requests): large check-in/out control with live timer and ring,
break control, day timeline, week and month summaries, month calendar with status colours and a day drawer, history table
with filters, correction and leave forms, leave balances.
Admin `/admin/attendance` (Today board · Records · Requests · Reports · Settings) and `/admin/attendance/employees/:id`.

## 9. Not in this module (on purpose)
Location, camera, or any biometric stored or processed by the server; payroll; shifts that change daily (one schedule per employee); several check-in/out spans per day
(breaks cover that); overnight shifts are supported by shift end rolling to the next day, but the day belongs to the check-in date.

## 10. Access rules (network and device)
Built from `docs/attendance-roadmap.md` phases 0-2 (first slice). Admin: Attendance -> Access.
- **Policy groups** (`attendance_policy_groups`): a mode per rule (`off`, `flag`, `reason`, `block`), the punches checked
  (default check-in and check-out), device limit (default 2), optional end-of-day note at check-out. Everyone starts in the
  default group (`off`); new groups start in `flag`. `block` needs a day in `flag` first and the saving admin's own connection
  inside the networks (or an explicit confirm). A group with no networks never stops anyone. Kill switch: `attendance_settings.access_enabled`.
- **Networks** (`attendance_networks`): IPv4/IPv6 CIDR; ranges wider than /16 (IPv4) or /32 (IPv6) are refused.
- **Devices** (`attendance_devices`): an HttpOnly cookie `att_device`; only its SHA-256 is stored. The first browser is trusted,
  more within the limit are accepted and shown once for review, beyond the limit they wait for approval (and follow the group's mode).
  Employees can remove their own browsers; admins approve or revoke. After any removal or revocation, a new browser waits
  for an administrator. Removals and rule changes (settings, shifts, holidays, allowances) are written to the access audit log.
- **Events** (`attendance_events`): one row per real punch (IP, network/device status, reason, day note, review state), plus blocked
  attempts. Repeated punches write nothing. Admin-only; employees never see addresses.
- Judged in `AccessGuard` before the punch; auto-close and corrections are not punches and are never blocked.
- Behind a host's proxy set `TRUSTED_PROXIES` (comma list or `*`, in `.env` or the server) so `X-Forwarded-For` gives the real visitor address.
- Team timezone: `ATTENDANCE_TIMEZONE` (default Asia/Karachi); an employee profile timezone still wins.
Not built yet: team-lead approvals, alerts/digests, attended-vs-tracked report, multiple sessions per day, offline retry.

## 11. Phone check-in (passkeys)
Built from `docs/thumb-attendance-plan.md`. A third rule per policy group beside network and device, with the same four
modes. An employee sets up one phone (password again, then the phone unlock); an administrator approves it. Each punch
signs a one-time challenge (2 minutes, one use, saved with the punch). Administrators can excuse a person, with a reason
and an optional end date. The server stores a public key and the phone type only. It cannot know whose finger was used.
