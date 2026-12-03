# Handoff brief: what I want

Written 3 December 2026.

## The app

An app run by Digikon for agencies. Agencies hold employees and order work as projects and tickets, on a monthly plan of hours. Code: Laravel backend, React frontend, folder `D:\client`, branch `feat/profile-management`.

## What I want

### 1. Plan hours
Each plan is one month and its hours are for the whole month, not per week. When the hours are used up the plan ends, even if days are left. (Built.)

### 2. More services than GoHighLevel
The app started with GoHighLevel (GHL) projects only. Agencies must also be able to order other services: web development, Meta ads, Google ads and others. Our team members can be given these tickets. (Built.)

### 3. A separate module for our internal team (Stages A to E built)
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

Last full test run (at 1db34d6): backend 1395 passed, frontend 333 passed, build succeeded.

The full plan for the internal module is in `docs/team-tasks-plan.md`. The earlier service plan is in `docs/service-lines-plan.md`.

Stages A (spaces, team lead role, tasks, assigning, notifications), B (timer and manual time on tasks, dashboards, person view) C (snapshots and browser activity linked to the timed task, seen by the admin only, new monitoring notice version), D (board view, comments with mentions, files, checklists, tags) and E (calendar view, recurring tasks, daily due and overdue summary, task export; the last two scheduled jobs need the server scheduler) of `docs/team-tasks-plan.md` are built. Last full test run (at Stage E): backend 1444, frontend 345 passed. Only Stage F is left, and only if wanted (timeline, dependencies, custom statuses and fields, automations, templates). I have not asked for it.

## Still open

- The Team tasks dashboard was checked in a browser with stand-in data only, not with a real account.
- Snapshots and browser records on team tasks have only been tested with made-up data, not with the real extension.
- Ads extras are not built: monthly recurring ad tasks, monthly results report per client, ad spend tracking, ad account access by invitation.
- Repeating tickets do not ask the new web and ads questions.
- The extension does not record browsing for tickets without a project.
- Before going live, run the new database migrations.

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
