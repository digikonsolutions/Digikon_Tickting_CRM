# Attendance system: production plan and task tracker

Date: 28 November 2026. Builds on the [inspection report](attendance-audit-report.md) and the [thumb check-in proposal](thumb-attendance-plan.md). For the order of work, this replaces `attendance-roadmap.md`.
This file mentions open security problems. Share it only with the people who run the system.

## 1. Urgent: do this first

`client.zip` was saved in the repository and pushed to the remote (`origin/main`, added 18 November). Its file list includes `backend/.env`, `backend/.env.e2e` and two database files. Only the file names were checked, not their contents.

The file is no longer on the tip of any remote branch (`main`: `946ded8`, `feat/profile-management`: `0b6ef13`), and is removed and ignored on the local branch; the copy on this computer is kept. **It is still in git history.** Treat every password and key in those files as exposed until changed. This is task T001.

## 2. What "complete" means

| Area | Today | Target |
|---|---|---|
| Check-in, check-out, breaks | Built, server time | Correct in every case, several work sessions a day, safe retry |
| Identity | Password only | Phone fingerprint or screen lock, approved phones, second factor for admins |
| Location control | Network and browser rules, with bugs | Fixed, visible, logged |
| Shifts and leave | One shift per person, basic leave | Flexible and night shifts, accrual, holiday calendars |
| Approvals | Admin only | Team lead first, admin as override |
| Payroll hand-over | Report and CSV | Overtime approval, month close, payroll export |
| Tracking and alerts | Today board | Attended against ticket time, alerts, weekly digest |
| History | Day edits logged | Every change logged, nothing erased with an account |
| Operations | Local development setup | HTTPS, backups, monitoring, automatic tests, safe releases |

Rules that stay: the server's clock only; fingerprints never leave the phone; no GPS or face recognition; no automatic penalties; a person reviews every flag.

## 3. Milestones

| Milestone | Result | Developer days |
|---|---|---|
| M0 Urgent safety | Secrets changed, tests run automatically | 1.25-2.25 |
| M1 Correct records | Report bugs fixed | 7.5-10.5 |
| M2 Production base | Secure staging and live servers | 7-10 |
| M3 Thumb check-in | Verified check-in on phones | 4.5-7 |
| M4 Go-live | Tested, piloted, rolled out | 5.5-7 |
| **Go-live total** | **Trustworthy core system in use** | **26-37 (about 5-8 weeks)** |
| M5 Shifts, leave, payroll | Real working patterns | 10-13.5 |
| M6 Approvals and team | Less admin work | 5-7.5 |
| M7 Tracking and reports | Early warning and insight | 6.5-9.5 |
| **Whole plan** | | **47-67 (about 10-14 weeks)** |

Estimates are for one developer, tests included. They exclude waiting for decisions and the two-week pilot period.

## 4. Task tracker

**Status:** `To do` · `In progress` · `Blocked` · `In review` · `Done`.
A task is **Done** only when its check below is true, `php artisan test`, `npm run lint`, `npm test` and `npm run build` pass, and it works on staging (from M2 on). Update the status here in the same commit as the work. B and S numbers refer to the inspection report.

### Already finished

| ID | Task | Status |
|---|---|---|
| T000 | Inspect the system and report bugs | Done (`e81dc8d`) |
| T000b | Propose the thumb check-in approach | Done, approved 30 November |

### M0 Urgent safety

| ID | Task | Status | Days | Needs | Done when |
|---|---|---|---|---|---|
| T001 | Remove `client.zip` (done on all remote branches), change every secret and password it held, decide whether to clean history | In progress | 0.5-1 | Owner of the servers and repository | Old secrets no longer work; stored encrypted data still opens |
| T002 | Stop tracking cache files in git | To do | 0.25 | | Running the app leaves git clean |
| T003 | Run all tests, lint and build on every push; make the two snapshot tests independent of local settings | To do | 0.5-1 | | A failing test blocks the merge |

If the application key is changed, keep the old one as a previous key until stored encrypted data has been re-encrypted.

### M1 Correct records

| ID | Task | Status | Days | Needs | Done when |
|---|---|---|---|---|---|
| T101 | Device rules: no free self-removal; replacements need approval (B1, B2) | In review | 0.5-1 | | Both bypasses are refused in tests |
| T102 | Forgotten check-out earns no hours until corrected, never overtime (B4) | In review | 0.5-1 | Decision D2 | Reports show no unproven hours |
| T103 | Proxy setting works; admin can see the address the server sees (B3) | In review | 0.5 | | Correct address behind the real proxy |
| T104 | Policy group survives shift changes; warn before removing the last network (B5) | In review | 0.5 | | Covered by tests |
| T105 | Count from joining date; keep leavers in reports (B6, B11) | In review | 0.5-1 | | New starter and leaver reports are right |
| T106 | One audit log for all changes; deleting an account keeps attendance (B9, B10) | In progress | 1-2 | Decision D5 | Every change shows who, when, before, after |
| T107 | Show rejected and blocked punches; blocked tries create no devices (B7, B8) | In review | 1 | | Visible on record, report and review list |
| T108 | Half-day leave, night shifts, day-off lateness, next-day check-in, input limits (B15-B21) | In review | 2 | | Each case has a passing test |
| T109 | Simultaneous punches, event saved with punch, stale corrections, retries (S1-S5) | In review | 1-1.5 | | Reproduced or ruled out, then fixed |

### M2 Production base

| ID | Task | Status | Days | Needs | Done when |
|---|---|---|---|---|---|
| T201 | Staging and live servers on a real domain with HTTPS | In progress (live opens over HTTPS; no staging recorded) | 1-2 | Decision D3 | Both open on a phone |
| T202 | Safe live settings: debug off, secure cookies, one allowed web address, exact proxy list | To do | 0.5-1 | T201 | Checklist passes on live |
| T203 | Background worker and scheduler run permanently, with an alert if they stop (S6) | To do | 1 | T201 | Stopping either raises an alert |
| T204 | Daily backups and a practised restore | To do | 1 | T201 | Restore succeeds on staging |
| T205 | Error and uptime alerts | To do | 0.5-1 | T201 | A test error reaches a person |
| T206 | Second sign-in factor for admins; list and end sessions | To do | 2-3 | | Admin cannot sign in with password alone |
| T207 | Repeatable release and rollback | To do | 1 | T201, T003 | Release and rollback rehearsed |

### M3 Thumb check-in

| ID | Task | Status | Days | Needs | Done when |
|---|---|---|---|---|---|
| T301 | Passkey library, storage, one-time challenges | In review | 0.5-1 | Decision D1 | Reused or expired challenges refused |
| T302 | Phone set-up, admin approval, lost or changed phone | In review | 1-1.5 | T301 | Unapproved or revoked phone refused |
| T303 | Verified check-in and out, rules per group, fallback | In review | 1-1.5 | T302 | Server refuses unverified punches in "required" |
| T304 | Phone screens for employees, control screens for admins | In review | 1-1.5 | T303 | Works at phone width |
| T305 | Tests for set-up, checking, refusals and access; real Android and iPhone trial | In progress (simulated phone tested; real Android and iPhone not yet) | 0.5-1 | T304, T201 | Passes on both real phones |
| T306 | Update documents and the staff notice | In progress (documents updated; staff notice unchanged, set-up screen explains what is stored) | 0.5 | T303 | Notice matches behaviour |

### M4 Go-live

| ID | Task | Status | Days | Needs | Done when |
|---|---|---|---|---|---|
| T401 | Load test: everyone checking in at 09:00 | To do | 1 | T201 | No errors at twice the staff count |
| T402 | Automated browser tests and accessibility check for attendance | To do | 1.5-2 | M3 | Main flows run automatically |
| T403 | Second security check, repeating the report's attacks | To do | 1 | M1-M3 | No High finding open |
| T404 | Two-week pilot with one team, rules on "flag"; fix what appears | To do | 1-2 | T401-T403 | Pilot team signs off |
| T405 | Short guides for staff and admins; who to call when it fails | To do | 1 | | Published before rollout |

### M5 Shifts, leave, payroll

| ID | Task | Status | Days | Needs | Done when |
|---|---|---|---|---|---|
| T501 | Several work sessions a day | To do | 3-4 | | Old days convert without changed totals |
| T502 | Per-day, part-time, temporary and rotating shifts | To do | 2-3 | T501 | Lateness follows the right shift |
| T503 | Overtime needs approval | In review | 1-1.5 | | Only approved overtime is exported |
| T504 | Leave accrual, carry-over, morning or afternoon half days, holiday calendars | To do | 2-3 | Decision D4 | Balances match HR rules |
| T505 | Month close and payroll export | In review | 2 | T503, D4 | A closed month cannot change without a logged reopen |

### M6 Approvals and team

| ID | Task | Status | Days | Needs | Done when |
|---|---|---|---|---|---|
| T601 | Team lead approves first, admin overrides, old requests escalate | To do | 2-3 | | Leads see only their own team |
| T602 | Team view: in, late, away, on leave | To do | 1-2 | T601 | Live for leads and admins |
| T603 | Retry a failed punch, showing when it was attempted; server time still decides | In review | 1-1.5 | | Nothing lost on a dropped connection |
| T604 | Add to home screen on phones | In review | 1 | T201 | Installs on Android and iPhone |

### M7 Tracking and reports

| ID | Task | Status | Days | Needs | Done when |
|---|---|---|---|---|---|
| T701 | Attendance against ticket time, per person and team | In review | 1-1.5 | | Informational only, never edits attendance |
| T702 | Alerts and weekly digest: lateness, missed check-outs, shared devices, identical punch times | In review | 2-3 | T106 | Each alert links to its evidence |
| T703 | Trends dashboard, monthly PDF and CSV | In review | 2 | | Figures match the records |
| T704 | Mark activity data as hints; check snapshot times (B12-B14) | To do | 0.5-1 | | Admin screens say what the data cannot prove |
| T705 | Data retention, employees see their own records, privacy notice | To do | 1-2 | Decision D5 | Old data is removed on schedule |

**28 November, second update.** Built in the working copy, not committed or on staging. T104 still needs the warning before
the last network is removed. T106 logs rule changes and blocks deleting accounts with history; export and retention remain.
T109 and B12-B14 are untouched.

**30 November.** Built in the working copy, not on staging: the last-network warning (T104), safe repeated punches, stale corrections and ticket-time history (T109, S1-S5, plus a warning when the scheduler is not running), asking to work on a leave day, month close with CSV and PDF (T505; the payroll columns still need HR's agreement, D4), keeping an unsent punch (T603), home-screen install (T604; needs HTTPS on phones), insights with a weekly summary (T701-T703). Not started: T502, T504, T601, T602 and T705. The thumb check-in (phone browser) was built later the same day (T301-T306), not committed or tried on a real phone.

## 5. Order and release rules

1. T001 now. Nothing else should delay it.
2. M1 and T201 can start together; thumb check-in needs T201 before it can be tried on phones.
3. Turn rules on gradually: off, then "flag" for at least a week, then "required" or "block".
4. Do not use hours for pay until M1 is done. Use month close (T505) before relying on the export.
5. Keep the existing switch that turns all access rules off, for emergencies.

## 6. Decisions needed

| ID | Question | Suggested | Blocks |
|---|---|---|---|
| D1 | Thumb check-in rules | See section 12 of the [thumb plan](thumb-attendance-plan.md): check-in and out; "flag" first; admin approves one phone each; per-person exemption instead of a password fallback; laptop only with phone confirmation | M3 |
| D2 | Hours for a forgotten check-out | None until a correction is approved | T102 |
| D3 | Where it will be hosted, and the domain | Domain: `technicalsupport.digikonsolution.com`, API `technicalsupportapi.digikonsolution.com` (30 November) | M2 |
| D4 | Leave and payroll rules, and the payroll file format | Ask HR or accounts | T504, T505 |
| D5 | How long records are kept, and what happens to leavers | Deactivate, never delete; agree a period | T106, T705 |

## 7. Not in this plan

GPS or geofencing, face recognition, office fingerprint scanners, a native phone app, and calculating salaries. Each can be added later as its own project.
