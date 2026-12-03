# Attendance: production roadmap for office and remote teams

Principles: server clock only; no camera, selfie, GPS or keystroke logging, and no biometric stored or processed by the
server (a phone may check its owner's fingerprint or face itself: see `thumb-attendance-plan.md`); every automatic
finding goes to a person, never to an automatic penalty; every admin change is audited.

Two kinds of employee, one engine. A **policy group** (Office, Remote, Hybrid, custom) decides *which controls apply*.
Office staff are checked by *where* (network); remote staff by *who and what* (device, output, attended-vs-tracked).

## Phase 0: Foundations (do first, small)
- Team timezone default `ATTENDANCE_TIMEZONE` (done). Show the timezone beside shift times in the UI.
- `TrustProxies` configured for the host; one `ClientIp::resolve()` helper; a diagnostics endpoint showing the IP the server sees.
- `attendance_events` table (one row per punch: action, at, ip, source, network/device status, reason, review state). Backfill
  existing records. Everything below hangs off this.
- Retention setting for events and audits; admin audit export (CSV).

## Phase 1: Policy groups and the network rule (office control)
- Tables: `attendance_policy_groups` (name, mode, checked actions, is_default), `attendance_networks` (group, label, CIDR),
  `attendance_network_audits`; `attendance_schedules.policy_group_id`.
- Modes per group: `off` / `flag` / `reason` / `block`. Default group starts `off`. A group may not go `off` -> `block`
  without at least a day in `flag`; the UI shows how many recent punches would have been flagged or blocked.
- Evaluation happens inside the existing locked, idempotent punch transaction; repeats never re-evaluate.
- Safety: self-lockout guard (saving admin's IP must be allowed), reject `0.0.0.0/0` and overly broad ranges, global kill
  switch, admin punch-on-behalf (marked `exempt`), rate limit on blocked attempts.
- Admin UI: groups, networks editor ("add my IP", "test an IP"), impact preview, review queue (approve/reject), audit log.
- Employee UI: status line ("On approved network"), reason modal, blocked message with "Request correction".

## Phase 2: Remote controls (identity and output)
- **Device binding**: `attendance_devices` (hashed token in an HttpOnly cookie, label, first/last seen, revoked). Limit per
  employee (default 2: laptop + phone). Unknown device follows the group's mode (flag / reason / block). Employees name and
  remove their own devices; admins approve and revoke. No fingerprinting.
- **Attended vs tracked** report per employee, team and range, from existing time entries. Informational, never edits attendance.
- **Gap flags**: a day with long attendance and almost no tracked time, or long silent stretches inside a session, goes to
  the review queue for a person.
- **End-of-day update** at check-out ("what did you finish / what is blocked"), required or optional per group, stored with the day.
- Optional MFA enforcement for the Remote group (account security is the real identity control).

## Phase 3: Data model upgrades (hard to retrofit, so before scale)
- **Multiple sessions per day** (off and back on) with gaps counted as time away, not breaks; existing days migrate as one session.
- **Flexible schedules**: per-weekday hours, part-time targets, temporary overrides, overnight shifts attached to the shift's start date.
- **Leave**: half-day morning/afternoon, cancel after approval, accrual from join date, carry-over, per-country/team holiday calendars.

## Phase 4: Approvals and visibility
- **Approval chain**: corrections, leave and outside-network/new-device punches go to the employee's team lead first, admin as
  fallback and override. Escalate automatically if a request waits more than N days.
- **Team view** for leads: in, late, away, on leave, quiet for hours.
- **Who is out this week** for everyone (planning and handover).
- Dashboards: admin board gets "outside network", "new device", "no end-of-day update" chips and filters.

## Phase 5: Alerts and reporting
- Pattern alerts and a weekly digest to admins/leads: repeated lateness, break overruns, missed check-outs, outside-network
  punches, same device on two accounts, impossible travel between punches, identical-second punches.
- Reports: monthly summary PDF + CSV, lateness trends, overtime, leave balances, payroll-ready export, office vs remote comparison.

## Phase 6: Reliability and operations
- **Offline/retry queue**: a failed punch is stored locally and sent on reconnect; the server still stamps the time and shows
  "attempted at HH:MM" so nobody loses a punch to a flaky connection.
- Scheduler health: alerts if `attendance:close-stale` or reminders did not run; idempotent, deduped (already so).
- Load and concurrency tests for 50+ simultaneous 09:00 check-ins; indexes reviewed (`work_date`, `status`, `user_id`).
- Backups and a restore drill covering attendance tables; error monitoring on punch endpoints.
- Accessibility pass (keyboard, screen reader labels on timers/status), mobile layout checks.

## Phase 7: Test and rollout plan
- Backend tests per rule (CIDR incl. IPv6/mapped, proxy headers, every mode x inside/outside/unknown, device limit/revoke,
  approvals, flexible schedules, multi-session maths, retention); frontend tests for punch card, reason modal, admin editors.
- Rollout: deploy with all groups `off` -> add networks -> Office `flag` for a week -> review impact -> move to `reason`/`block`
  only if wanted. Remote group: device binding `flag` first. Keep the kill switch in mind on day one.
- Communicate: a one-page "what is and is not tracked" note for staff (aligns with the monitoring-consent disclosure work).

## What stays out on purpose
GPS/geofencing, camera/selfie, biometrics, keystroke or screen logging for attendance, auto-penalties. A kiosk with a rotating
QR code can be added later for on-site staff if flag mode shows abuse.

## Recommended order and effort
| Order | Phase | Why now | Rough size |
|---|---|---|---|
| 1 | 0 + 1 | Your top priority; shared foundation | ~1 week |
| 2 | 2 | Gives remote staff real controls | ~1 week |
| 3 | 4 (approvals, team view) | Removes the admin bottleneck | ~1 week |
| 4 | 3 | Data model changes, best done before scale | ~1.5 weeks |
| 5 | 5 + 6 | Alerts, reports, hardening | ~1 week |
