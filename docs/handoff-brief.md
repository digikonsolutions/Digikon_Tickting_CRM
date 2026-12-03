# Handoff brief: what I want

Written 3 December 2026.

## The app

An app run by Digikon for agencies. Agencies hold employees and order work as projects and tickets, on a monthly plan of hours. Code: Laravel backend, React frontend, folder `D:\client`, branch `feat/profile-management`.

## What I want

### 1. Plan hours
Each plan is one month and its hours are for the whole month, not per week. When the hours are used up the plan ends, even if days are left. (Built.)

### 2. More services than GoHighLevel
The app started with GoHighLevel (GHL) projects only. Agencies must also be able to order other services: web development, Meta ads, Google ads and others. Our team members can be given these tickets. (Built.)

### 3. A separate module for our internal team (Stages A to F built)
Something like ClickUp, for our own team's work:

- Assign tasks, track them and see progress.
- Tasks are not GHL specific; any kind of work.
- It has its own separate dashboard that is clear and easy to use.
- Internal employees get the same things agency employees already have: attendance, timer and hours tracking, snapshots, requests and so on. Hours tracking stays the same.
- There is a Team lead role. A team lead can assign tasks.
- Only the admin can see snapshots. A team lead cannot.

### Order of work
I asked to finish the remaining agency-side tasks first, and to have a well defined plan for the internal module.

## Where things stand

Built, tested and committed locally (not pushed or deployed):

| Commit | What |
|---|---|
| 13fea71 | New service lines (web, Meta ads, Google ads) and an admin screen for employee support permissions |
| 0d1b53c | Tickets without a project: assign, timer, plan hours, service filter |
| 1db34d6 | Web and ads tickets ask their own questions; GHL wording only on GHL work in project ticket forms |
| 305a390 | Team tasks Stage F: timeline, waiting links, own statuses and fields, rules, templates |
| 7b9579a | Repeating tickets ask the web and ads questions |
| 364d364 | Browsing and snapshots are recorded while a ticket without a project is timed |
| 06c57e8 | Ads extras: ad accounts by invitation, monthly results and spend, monthly tasks |
| 6b0a597 | Administrator second sign-in step, error notes, scheduler health address, database backups |

The table leaves out earlier commits; `git log` has them all.

Last full test run (at 6b0a597): backend 1462, frontend 351 passed, build succeeded.

The full plan for the internal module is in `docs/team-tasks-plan.md`; the service plan, including the ads extras, is in `docs/service-lines-plan.md`. Going live is described in `docs/go-live-steps.md`. A prompt for testing with real email and accounts is in `docs/real-email-testing-prompt.md`.

Stages A to F of the team tasks plan are built.

## Still open

- Nothing from Stage C onwards has been tried with a real account, real email or the real browser extension.
- Not built: team leads per service line (Phase 3 of the service plan, not needed while one administrator assigns) and several employees on one project (Phase 5, the largest and riskiest).
- Ad figures are typed in by hand; nothing is read from Meta or Google.
- Before going live: change the exposed secrets, run the new database migrations, switch on scheduler, worker, error notes and backups.
- Not done: a load and security check, a practised restore, the pilot sign-off.

## Choices made as defaults (I can change them)

- Time on web, Meta ads and Google ads tickets without a project uses the agency's monthly plan hours, unless the ticket is non-billable or complimentary.
- Internal task time never uses a client's plan hours, and agencies never see internal tasks.
- "Team lead" is a role per space (department) on a normal employee account.
- Employees assign tasks only to themselves. Team leads do not approve leave or correct time.

## Rules to follow

- Interface in English. Say "Employee".
- Text an agency can read never mentions the platform's internals, admins or other agencies.
- Existing GHL projects, tickets and plans keep working as they do now.
- Use the local database only. Never write a password into any file, log, screenshot or commit.
- Prefix test records with `QA-TEST-`, list them afterwards and ask before deleting.
- Do not push, deploy or call a real paid API without my permission.
- Build one stage at a time, test it, then commit only the related files.
- These uncommitted items are not part of this work, leave them alone: `backend/config/performance.php`, `frontend/src/features/services/ServiceFields.jsx`, `frontend/src/features/services/services.test.jsx`, `docs/extension-testing.md`, `docs/go-live-steps.md`, `extension.zip`, `.claude/worktrees/ticket-module`.
