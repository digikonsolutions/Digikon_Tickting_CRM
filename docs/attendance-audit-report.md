# Attendance system: inspection report

Date: 28 November 2026. Branch: `feat/profile-management` (commit `d2147a6`).
This report contains ways to cheat the system. Share it with the people who run it, not with all staff.

## 1. The short answer

**The clock times can be trusted. Who was working, from where, and for how long cannot yet.**

| Question | Answer |
|---|---|
| Can an employee fake the *time* of a check-in? | **No.** The server stamps it; the app sends no time. Manual changes need a correction an admin approves. |
| Can a colleague check in *for* someone? | **Yes, easily.** A password is the only identity check, and network and device rules are off by default. |
| Do the device rules stop that when switched on? | **No.** Two bugs let an employee get past them from any browser (B1, B2). |
| Do the network rules prove someone was at the office? | **Partly.** They prove the request came through an approved address (office Wi-Fi or VPN), not who sent it. Behind a proxy they are currently misconfigured (B3). |
| Are the worked hours correct? | **Not always.** A forgotten check-out is counted as a full shift, with overtime (B4). |
| Can you see who changed what? | **Partly.** Edits to a day are logged. Changes to rules, shifts, holidays and leave allowances are not (B9). |
| Do activity tracking and screenshots prove presence? | **No.** All three can be produced by a script (B12, B13, B14). |

## 2. What records attendance or presence

| Record | Where | What it proves | Used for attendance? |
|---|---|---|---|
| Check-in, check-out, breaks | `backend/app/Services/Attendance/` | Someone signed in to the account pressed the button at that server time | Yes. This is the attendance record |
| Access events (IP, network, browser) | `AccessGuard.php`, `attendance_events` | Which address and which browser cookie sent the punch | Review only |
| Sign-ins, heartbeats, idle time | `ActivityLogger.php`, `useHeartbeat.js` | Something sent a request about once a minute | No (shown to admins) |
| Ticket timers and manual time | `TimeTracker.php` | What the employee says they worked | Shown beside attendance only |
| Browser tab history | `extension/`, `BrowserHistoryController.php` | What a client sent | No |
| Work snapshots | `WorkSnapshotController.php` | A picture a client uploaded | No |

There is no camera, location, fingerprint or hardware device anywhere in the current system.

## 3. How far the network and identity checks go

| Way to cheat | Possible today? | Notes |
|---|---|---|
| Change the phone or computer clock | No | Server time only |
| Send a false time in the request | No | Check-in takes no time field |
| Replay the same check-in | No harm | A repeat changes nothing |
| Share a password (proxy attendance) | **Yes** | No second sign-in factor, no limit on simultaneous sessions |
| Automate the check-in with a script | **Yes** | A script with the password can sign in and check in every morning |
| Reuse a stolen session cookie | **Yes, while it lasts** | It is not tied to a device unless device rules apply, and B1 and B2 weaken those |
| Punch from home on an "office only" group | Blocked in `block` mode, **unless** the employee uses the office VPN or a machine left in the office | Correct address, wrong place |
| Fake the IP address with `X-Forwarded-For` | No by default. **Yes** if `TRUSTED_PROXIES=*` is set as a server variable and the app is reachable without going through the proxy | Use exact proxy addresses |
| Get past the device rule | **Yes** | B1, B2 |
| Request forged from another website (CSRF) | No | Protected by the framework token (from code reading) |
| Employee reads or edits someone else's attendance | No | Self-service routes only touch the signed-in user; admin routes need the admin role |
| Admin changes history without trace | **Yes** | B9, B10; anyone with database access can also edit the audit tables, which are ordinary tables |

Also worth knowing:

- The default policy group has every rule **off**. Until an admin creates groups and networks, punches are accepted from anywhere.
- A group with **no networks** never stops anyone, even in `block` mode. Deleting the last network switches the rule off without a warning.
- A new browser is **trusted automatically** while the employee is under the device limit (default 2). If the first punch ever made comes from a colleague's computer, that computer becomes the trusted one.
- Access rules check check-in and check-out only, unless an admin also ticks breaks.
- Approved corrections are the intended way around the rules, so correction approval is where an admin's judgement matters most.

## 4. Bugs

Severity: **High** = records or controls can be wrong or bypassed in normal use. **Medium** = wrong in particular situations, or evidence can be lost. **Low** = small or unlikely.

**Confirmed** = reproduced with an automated test on a temporary in-memory database. **From code** = read in the code, not reproduced. Nothing was run against your real database.

Paths are under `backend/` unless shown otherwise.

### High

**B1. Revoking a device does not keep the person out.** Confirmed.
`app/Services/Attendance/AccessGuard.php:163-172`
Reproduce: group with device rule `block`, limit 1. Employee checks in. Admin revokes the device. Employee clears cookies (or uses a private window) and checks out: accepted, not marked for review. Revoked devices are not counted against the limit, so the next unknown browser takes the free place.

**B2. Employees can remove their own devices and then punch from any browser.** Confirmed.
`app/Http/Controllers/AttendanceController.php:76-82`
Reproduce: same group. A second browser is refused. Employee removes the trusted device on their own page, then punches from the second browser: accepted, status "known", no review, nothing in the access log.

**B3. `TRUSTED_PROXIES` in `.env` has no effect.** Confirmed.
`bootstrap/app.php:26`
Reproduce: put `TRUSTED_PROXIES=*` in `.env` only and send a request with `X-Forwarded-For: 203.0.113.9`: the app still sees the proxy's address. With the same value as a real server variable it works. The setting is read before `.env` is loaded. Effect behind a load balancer: every employee appears to come from the proxy, so the network rule refuses everyone, or lets everyone in if someone "fixes" it by approving the proxy's address.

**B4. A forgotten check-out is credited as a full shift, including overtime.** Confirmed.
`app/Services/Attendance/AttendanceService.php:359-363`
Reproduce: check in at 09:00, never check out, run `attendance:close-stale` next morning. Result: 9 h worked and 3 h overtime against a 6 h day, in the record and the report. The day is marked "incomplete", but the minutes count. Someone can check in, leave, and still be credited.

**B5. Clearing an employee's custom shift also removes them from their policy group.** Confirmed.
`app/Http/Controllers/AdminAttendanceController.php:249-250`
Reproduce: put an employee in a strict group, then save their shift with all fields empty. They silently fall back to the default group, where rules are normally off.

**B6. Days before a person joined are counted as absent.** Confirmed.
`app/Services/Attendance/AttendanceService.php:107-108`
Reproduce: create an employee on 1 December and run a November report: 21 absences. Reports and any pay based on them are wrong for new starters.

### Medium

**B7. Rejecting a flagged punch changes nothing.** Confirmed (the screen says "the punch stays recorded", so it is intended, but the effect is easy to misread).
`app/Http/Controllers/AdminAttendanceAccessController.php:183-197`
Hours and presence in the record and report are identical after rejection, and neither shows that a punch was rejected.

**B8. Blocked attempts are saved but never shown, and each can create a new "waiting" device.** Confirmed.
`app/Http/Controllers/AdminAttendanceAccessController.php:174`, `app/Services/Attendance/AccessGuard.php:166`
Five refused tries without a cookie added five device rows; the review list (filter "All") showed none of the five.

**B9. Changes to rules are not logged.** Confirmed.
`app/Http/Controllers/AdminAttendanceController.php:185-260`
Shift start, grace period, a personal shift, a holiday and a leave allowance were changed: no audit row. Moving the shift start or grace affects who counts as late with no trace of who did it.

**B10. Deleting an account erases that person's attendance and its audit trail.** Confirmed.
`database/migrations/2026_12_14_100000_create_attendance_tables.php:55,121`, `app/Services/UserAccountService.php:238`

**B11. Deactivated employees disappear from reports.** Confirmed.
`app/Services/Attendance/AttendanceAdminService.php:23,145`
A leaver's final month cannot be reported, even by selecting them.

**B12. Active time can be produced with nobody there.** Confirmed.
`app/Services/ActivityLogger.php:123`
Sending one heartbeat a minute for an hour recorded 60 minutes active. The server only receives "idle: yes or no" from the client.

**B13. Browser history is whatever the client sends.** Confirmed.
`app/Http/Controllers/BrowserHistoryController.php:73-170`
A made-up visit dated two weeks earlier, with 24 hours' duration, was accepted. The test had the "only during ticket work" setting off; with it on (the default), the invented time must also fall inside a real work period (from code).

**B14. Snapshot spacing can be skipped, and any picture is accepted.** Confirmed.
`app/Http/Controllers/WorkSnapshotController.php:48-49`
Four pictures in a row were accepted by dating them minutes in the past. The picture and the website name come from the client, so the blocked-site list can be dodged by naming another site.

**B15. Half-day leave blocks check-in.** Confirmed.
`app/Services/Attendance/AttendanceService.php:179`
The screen offers "Check in", the server refuses it, so the worked half cannot be recorded.

**B16. An overnight worker who arrives after midnight is not late.** Confirmed.
`app/Services/Attendance/AttendanceCalculator.php:44-45`
Shift 22:00-06:00, arrival 01:30: on time, and filed under the next day.

**B17. An open day can swallow the next day's check-in.** Confirmed with the auto-close window set to 24 h; it applies whenever the window reaches into the next working time.
`app/Services/Attendance/AttendanceService.php:174-177`
The morning check-in is treated as a repeat of yesterday's. The evening check-out records 32 hours on yesterday and today has no record.

### Low

**B18. Working on a day off can be marked late.** Confirmed. `AttendanceCalculator.php:45`
**B19. Leave end date has no limit.** Confirmed: a 200-year unpaid request was accepted and took 4 s to count; much longer ranges would tie up the server (and fail to save on MySQL, from code). `app/Http/Requests/StoreLeaveRequest.php:20`, `LeaveService.php:52`
**B20. An admin can record a check-out time that has not happened yet.** Confirmed. `AdminAttendanceController.php:104`
**B21. Leave can be approved for a day already worked,** using up the balance. Confirmed. `LeaveService.php:62-90`

### Suspected, not reproduced

| # | Issue | Where | How to check |
|---|---|---|---|
| S1 | Two check-ins at the same instant may both log an event and notify twice | `AttendanceService.php:167-194` | Parallel requests on a multi-worker server |
| S2 | The access event is saved after the punch, not together with it; a crash between leaves a punch with no event | `AttendanceController.php:54-58` | Fault injection |
| S3 | Approving an old correction can overwrite a newer admin edit | `CorrectionService.php:77` | Request, edit, then approve |
| S4 | With a required end-of-day note, a retried check-out without the note shows an error instead of "already done" | `AccessGuard.php:105` | Repeat a check-out |
| S5 | Employees can change their own ticket time for 48 h and no earlier value is kept | `TimeTracker.php:300` | Edit an entry and look for history |
| S6 | If the scheduler is not running, auto-close and reminders only happen when someone opens a page | `routes/console.php` | Check that `schedule:work` or cron runs on the server |

## 5. Improvements, in order

Effort: rough working time for one developer, tests included.

| # | Improvement | Fixes | Effort |
|---|---|---|---|
| 1 | Device rules: employees can no longer remove a device freely; a revoked or removed device means the next one needs approval; log every change | B1, B2 | 0.5-1 day |
| 2 | Forgotten check-out: count no hours (or only up to the last known activity) until a correction is approved; never award overtime | B4 | 0.5-1 day |
| 3 | Fix proxy setting; add an admin page line showing the address the server sees; refuse `*` in production | B3 | 0.5 day |
| 4 | Keep the policy group when a shift is cleared; warn before the last network is removed | B5 | 0.5 day |
| 5 | Count absence only from the joining date, and keep leavers in reports | B6, B11 | 0.5-1 day |
| 6 | Verify identity at punch time with the phone's screen lock (passkeys), with admin-approved enrolment | Password sharing, scripted check-ins | 4-6 days |
| 7 | One audit log for every rule, shift, holiday, allowance and device change; never delete attendance with an account (deactivate or anonymise); export | B9, B10 | 1-2 days |
| 8 | Show rejected punches on the record and report; list blocked attempts; stop blocked tries creating devices | B7, B8 | 1 day |
| 9 | Half-day leave, overnight shifts, day-off lateness, next-day check-in, input limits | B15-B21 | 2 days |
| 10 | Require a second sign-in factor for admins first, then employees; show active sessions | Account takeover | 2-3 days |
| 11 | Alerts: same device on two accounts, identical-second punches, long day with no activity, many corrections | Detection | 2-3 days |
| 12 | Treat heartbeats, history and snapshots as hints only; say so on admin screens; compare snapshot upload time with capture time | B12-B14 | 0.5-1 day |
| 13 | Confirm the scheduler runs, back up attendance tables, test with many simultaneous check-ins | S1, S6 | 1 day |

Items 1 to 5 are small and remove the most serious problems. Item 6 gains little until item 1 is done.

## 6. What was and was not checked

- Checked: attendance, access rules, sign-in, activity heartbeats, time tracking, browser history and snapshots, in the code; 21 reproductions and one proxy test on temporary data; the 52 existing attendance tests pass, so these cases are not covered by them.
- Not checked: your live server's settings (HTTPS, proxy, scheduler, database permissions, backups), the real database contents, the installed browser extension on a real computer, and load with many users.
- No application code was changed for this report.
