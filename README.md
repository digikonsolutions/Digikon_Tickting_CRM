# Digikon Solutions: agency work platform

Digikon is a web app where **agencies** (the clients) order work from **Digikon's own employees**: GoHighLevel builds, funnels, automations, support. Agencies create projects and tickets, employees do and deliver the work, and administrators run the whole thing.

This README covers the whole product, with the most detail on the **employee** side (what an employee sees, can do, and what is recorded about their work).

- [What is in this repo](#what-is-in-this-repo)
- [Roles](#roles)
- [Run it locally](#run-it-locally)
- [Employee guide](#employee-guide)
- [Administrators and agencies, briefly](#administrators-and-agencies-briefly)
- [Background jobs](#background-jobs)
- [Configuration reference](#configuration-reference)
- [API cheat sheet for employee features](#api-cheat-sheet-for-employee-features)
- [Testing](#testing)
- [Security and privacy notes](#security-and-privacy-notes)
- [Troubleshooting](#troubleshooting)

## What is in this repo

| Folder | What it is |
|---|---|
| `backend/` | Laravel 11 JSON API. Session (cookie) authentication, MySQL or SQLite, queued mail and notifications, PHPUnit tests. Detailed route tables are in `backend/README.md`. |
| `frontend/` | React 19 + Vite single-page app. Plain CSS with design tokens in `src/index.css`, shared UI in `src/components/ui/`, one folder per feature in `src/features/`. Vitest unit tests and Playwright end-to-end tests. |
| `extension/` | Chrome extension (Manifest V3) that reports an employee's browser tab activity while they work. Optional, consent-based. See `extension/README.md`. |
| `docs/` | QA scripts (`queue-qa.md`, `whitelabel-qa.md`). |
| `ux-audit/` | A UX audit report and screenshots. |

## Roles

| Role | Who | Lands on |
|---|---|---|
| `admin` | Digikon staff who run the platform. Created from the command line. | `/admin/dashboard` |
| `employee` | Digikon specialists who do the work. Created by an admin. | `/my-work` |
| `agency_owner` | The account owner of a client agency. Created by an admin together with the agency. | `/agency/dashboard` |
| `agency_client` | A person at the agency who creates work. Invited by the owner. | `/agency/dashboard` |
| `agency_member` | Legacy agency role (read only). | `/agency/dashboard` |
| `team_lead`, `qa` | Reserved roles with no workspace yet. They land on their profile page. | `/profile` |

There is no public sign-up. Every account is created by an administrator or an agency owner, and the person sets their own password from an emailed link.

## Run it locally

You need PHP 8.2+, Composer, Node 20+ and a database (SQLite works; the project is also run on MySQL via XAMPP).

```bash
# 1. Backend
cd backend
composer install
cp .env.example .env            # then set DB_*, APP_URL, FRONTEND_URL
php artisan key:generate
php artisan migrate
php artisan storage:link
php artisan app:create-admin "Administrator" admin@example.com   # prompts for a strong password
composer dev                    # serve + queue:listen + pail (logs)

# 2. Scheduler (separate terminal): reminders, SLA sweep, stale timers...
php artisan schedule:work

# 3. Frontend
cd ../frontend
npm install
cp .env.example .env.local      # VITE_API_URL=http://localhost:8000/api
npm run dev                     # http://localhost:5173
```

Defaults: API on `http://localhost:8000`, app on `http://localhost:5173`. `MAIL_MAILER=log` writes every email (invitations, password links, notifications) to `backend/storage/logs/laravel.log`, which is where you find the "set your password" link in development.

**The queue worker must be running** (`composer dev` starts one; otherwise run `php artisan queue:work`). Notifications and emails are queued; without a worker nobody receives anything.

### Creating an employee

1. Sign in as the admin and open **People → Employees → Create employee** (or `POST /api/auth/users` with `role: employee`).
2. The employee receives an invitation email containing the activity-monitoring notice (see [what is recorded](#what-is-recorded-about-an-employees-work)) and a link to set a password.
3. Admins (and agency owners, through a hold) then assign the employee work: an agency **holds** an employee, creates projects against that hold, and the employee sees those projects under **My work**.

## Employee guide

### Signing in

1. Open the app and sign in with your work email and password (the default login page is branded Digikon Solutions; your agency may have its own login page at `/a/<slug>/login`).
2. **First sign-in:** you must accept the *Work activity notice* before you can use the app. The acceptance is recorded with the time and the notice version. If Digikon changes the notice, you are asked again.
3. You land on **My work** (`/my-work`).

Forgot your password? Use **Forgot password** on the sign-in page. Signed in? Change it on **My profile**.

### The menu

| Page | URL | What it is for |
|---|---|---|
| Overview | `/my-work` | One feed of what needs you today, a weekly hours bar and deadlines. |
| Tickets | `/my-work/tickets` | Every ticket assigned to you, with filters. |
| Support queue | `/staff/tickets` | The support queue (see [Support queue](#support-queue)). |
| Projects | `/my-work/projects` | Projects assigned to you, with tickets, hours and time left. |
| Requests | `/my-work/requests` | Tickets waiting on you or on the client, with the reasons. |
| Week | `/my-work/week` | Planned hours per day. |
| Time | `/my-work/time` | Your timesheet: logged versus planned hours. |
| My feedback | `/my-feedback` | Feedback agency owners wrote about your work. |
| Profile | `/profile` | Change your name and password. |

Always visible in the header: the **timer pill** (your running timer), the **bell** (notifications), and the **Ask** button (preset questions about your own work).

### Overview (`/my-work`)

- **Planned this week** against your weekly budget (36 hours: 6 hours a day, Monday to Saturday).
- Counters you can click: *In progress*, *In review or waiting*, *Blocked*, *Overdue*.
- **Needs your attention:** tickets where the client asked for changes, or that you marked blocked.
- **Overdue or carried over:** past the due date, or planned days passed without you starting.
- **Today:** tickets planned for today.
- A side column with **Due in the next 7 days**, **My projects** (with Start and Mark done buttons) and **your queue** (the order your agency wants projects done in).

### Tickets and the workflow

A ticket is a slice of a project's hours, with its own dates planned automatically. Open one from any list: a side panel shows the facts, **work order**, schedule, hours, actions and comments; **Open full ticket** shows the whole page (timeline, files, time, schedule).

The statuses and who moves them:

| From | Action | To | Who | Comment needed |
|---|---|---|---|---|
| To do | **Start** | In progress | you | no |
| In progress | **Send to review** | In review | you | no (see work-order rule below) |
| In progress | **Mark blocked** | Blocked | you | yes, say why |
| Blocked | **Unblock** | In progress | you | no |
| In progress | **Ask client** | Waiting on client | you | yes, your question |
| Waiting on client | Reply | In progress | the client | yes |
| In review | Approve | Done | the client | no |
| In review | Request changes | Changes requested | the client | yes |
| Changes requested | **Start rework** | In progress | you | no |

Notes:

- **Only the client can approve.** You cannot move a ticket from In review to Done yourself.
- Blocked and waiting tickets **keep their scheduled hours**.
- You cannot change a ticket's title, hours, order or dates. Your agency sets the order, and the planner computes the dates.
- The buttons you see are exactly the actions the server allows for that ticket right now.

**Work order (GoHighLevel tickets).** When a client filled in a work order, you see the requirements, acceptance criteria, GoHighLevel targets (workflow, pipeline, page links and IDs), the inputs the client must supply, testing notes and a **checklist you can tick**. You write the **Delivery** section: what you did, links to what you delivered, how to use it, known limits. If a ticket has a work order, **Send to review needs Delivery "what was done" plus at least one link**; tickets without a work order are never held back. You may also set a blocked note. Ticking a checklist item never changes the ticket's status or hours. Internal notes written by admins are visible to you and never to the agency.

### Starting and finishing a project

On **Overview** and **Projects** each project has buttons:

- **Start project** is available when the schedule is confirmed and you do not already have another project in progress ("Finish your current project first").
- **Mark done** is available when no tickets remain open ("N open tickets to finish first").
- A project that has **no tickets** can be timed and logged directly (start a project timer or **Log time**).

Projects with tickets move to *in progress* when the first ticket starts and to *completed* when all tickets are done.

### Time tracking

- **Timer:** press **Start timer** on a ticket (or project). One timer runs at a time; starting another stops the first. The pill in the header shows the clock and a Stop button.
- **Where a timer can run:** tickets that are *in progress* or have *changes requested*.
- **It stops by itself** when the ticket moves to blocked, waiting on client, in review or done, when it is cancelled, when the project is cancelled, when your assignment ends or your account is deactivated, and after 12 hours (the hourly job closes it at exactly 12 hours and marks it *auto-stopped*).
- **Log time manually:** **Log time** on a ticket: 1 minute to 12 hours per entry, not in the future, at most 14 days back, at most 16 hours in total for one day.
- **Edit or delete** your own entry within 48 hours of creating it. After that only an administrator can (with a written reason).
- Each manual entry and each stopped timer adds one **public** "time logged" line to the ticket timeline; starting a timer adds nothing.
- Going over a ticket's estimate only shows an "Over estimate" flag; nothing is rescheduled automatically.
- **Time page:** the week's logged versus planned hours per day, per ticket and per project, with arrows to move between weeks.

### Asking for more hours

If a ticket needs more time than estimated, open it and use **Hours**: request extra hours (0.25 to 180) with a reason, one open request per ticket. You can withdraw it. The agency's owner and clients approve or decline; approving adds the hours and re-plans, and fails if the project has no hours left. You are notified of the answer.

### Week planner and your queue

- **Week** shows planned hours per day. Your agency decides the order of your projects (**your queue**); dates follow from that order. A reorder or an urgent request can move your dates; you see the new schedule and a "rescheduled" line with a plain-English reason on affected tickets.
- Agencies can raise an **urgent (rush) request** to put a project in front of your queue, right behind work already in progress. It never interrupts the ticket you are working on.
- Scheduling rules: 6 hours a day, 36 a week, Monday to Saturday, skipping Sundays and configured non-working dates. Today's hours can only be booked before the cutoff hour.

### Requests (`/my-work/requests`)

A list of everything waiting: **changes requested** (your move), **blocked** (your note), **waiting on client** (their move), **in review** (their move), each with its reason.

### Support queue

`/staff/tickets` is Digikon's support desk (tickets with a reference such as `DG-1048`). What you can do there depends on your **capabilities**, which an admin grants: `triage`, `builder`, `qa`, `delivery_manager`, `finance`. An employee with **no** capability only sees their own work. Support tickets follow a separate lifecycle with SLA clocks (response and resolution targets in business time, paused while waiting for the agency), a QA step (on critical tickets the reviewer cannot be the builder), time entries and approvals. Agencies never see internal notes, SLA state, time, cost or QA notes.

### My feedback

Agency owners can write feedback about your work. You can read what is shared with you and **reply once** to each item. Admins can read and remove feedback.

### Notifications and reminders

The bell shows an unread badge and the latest items; **View all** opens `/notifications` with an unread filter. Click one to mark it read and jump to it. Preferences are at **Notification settings** (`/settings/notifications`).

You are told when, for example, a ticket is created for you, the client comments, changes are requested, an hours request is answered, or your tickets are rescheduled (see the notification matrix in `backend/README.md` for the full list). Internal comments reach only admins and the assigned employee. You are never notified about your own action.

**Work reminders** (in-app) are sent for open projects and for *to do* / *in progress* tickets: on the start date, 3 days and 1 day before the due date, on the due date, and then once a day while overdue. Each reminder is sent once.

### What is recorded about an employee's work

This is the part to read carefully. The notice you accept at first sign-in, the invitation email and `backend/config/monitoring.php` all list the same categories, and **nothing outside those categories is collected**. The current text is the source of truth; in short:

| Recorded | Details |
|---|---|
| Sign-ins and sign-outs | When you sign in and out, with IP address and browser name. |
| Work sessions and active time | Start and end of a session and how long the app was open and in use. The app sends a heartbeat about once a minute **while the tab is visible**; it carries only an "idle" yes/no. The server measures the time itself. A session ends at sign-out or after 10 minutes without a heartbeat. |
| Idle periods | That the open app saw no mouse, keyboard, scroll or touch for 5 minutes. Only a yes or no: never which key or where you clicked. |
| Ticket updates | Ticket status changes, and *that* you commented (never the comment text). |
| Project status changes | Changes caused by your ticket updates. |
| Browser tab history (**only if you install the extension**) | While a ticket or project is in progress: tab opened, closed, switched or navigated, with the page address **without anything after `?` or `#`**, title and time spent, linked to that ticket. Nothing from private windows or outside working time. |
| Work snapshots (**only if enabled and you install the extension**) | A small picture of the browser tab in front, taken at random times during working hours while work is in progress, deleted after a set number of days. Off by default (`SNAPSHOTS_ENABLED`). |

**Never collected:** keystrokes or anything you type, page content, passwords, form inputs, comment text, camera, microphone or location, and (unless snapshots are on) screenshots or screen recordings.

**Who can see it:** Digikon administrators, and the **owner of the agency you are currently assigned to**, only for the time you work for that agency and only what was recorded after you accepted the sharing version of the notice. The owner never sees your IP address or browser name. **You cannot see these dashboards in your own account**, and nobody (not even an admin) can edit the data. Records are kept for 365 days by default and then deleted.

**Browser extension:** install it from `extension/` (see `extension/README.md`), enter your Digikon API address in its settings, sign in to Digikon in the same browser profile, and accept the notice. The toolbar popup shows when recording is on and for which ticket; there is no off switch. With `REQUIRE_EXTENSION_FOR_WORK=true` in the API `.env`, an employee can start work only while the extension is connected, and the web app says so when it is not. It never records private windows and sends nothing until you have accepted the notice.

### Profile and password

`/profile` lets you change your **name** (the email, role and agency are changed by an administrator) and your **password** (current password, then a new one: at least 12 characters with upper case, lower case, a number and a symbol; changing it signs out your other devices and keeps this one). Password changes are limited to 5 attempts a minute.

### Ask (assistant)

The **Ask** button answers preset questions about your own work (for example what is due, what is overdue, hours this week). Answers are read straight from the database when you ask; no language model is involved, and you can only ask the employee questions.

## Administrators and agencies, briefly

- **Admin:** dashboard of projects, tickets, employees and agencies; creates employees and agency owners; manages agencies, plans and contracts; ends assignments; quotes urgent requests; sees reports, work history, timeline reviews and employee activity and performance (admin-only); manages support settings and staff capabilities.
- **Agency owner / client:** hold employees, create projects and tickets (with a GoHighLevel project brief and per-ticket work orders), order the employee queue, approve or request changes, answer hours requests, raise urgent requests, see reports, and (owner only) see the work history of the employees their agency holds. The owner can brand the workspace and gets a per-agency sign-in page.
- Tenant isolation is enforced on the server for every request: an agency never sees another agency's data.

## Background jobs

Run `php artisan schedule:work` locally (or the cron entry `* * * * * php artisan schedule:run` in production) and keep a queue worker running.

| Command | When | Does |
|---|---|---|
| `time:stop-stale-timers` | hourly | closes timers past 12 hours |
| `activity:maintain` | every 5 minutes | closes dead work sessions, prunes old activity |
| `app:send-work-reminders` | every 30 minutes | project and ticket start/deadline reminders |
| `tickets:sla-sweep` | every minute | support SLA warnings, escalations, auto-close |
| `tickets:run-recurring` | daily 06:00 | creates scheduled support tickets |
| `rush:expire-quotes`, `assignments:expire-temporary` | every 5 minutes | expires urgent-request quotes and temporary assignments |
| `timeline:remind` | hourly | timeline review reminders |
| `snapshots:prune` | daily 03:30 | deletes expired work snapshots |

## Configuration reference

Backend `.env` (see `backend/.env.example`):

| Key | Purpose |
|---|---|
| `APP_URL`, `FRONTEND_URL` | Where the API and the SPA live. `FRONTEND_URL` is the base of every emailed link (invitations, password resets). |
| `APP_TIMEZONE` | The application timezone for "today" and scheduling (example: `Asia/Karachi`). |
| `DB_*` | Database connection. |
| `SESSION_DRIVER=database`, `QUEUE_CONNECTION=database` | Sessions and queue in the database. |
| `MAIL_*` | Mail. `MAIL_MAILER=log` in development. |
| `ACTIVITY_IDLE_AFTER_MINUTES`, `ACTIVITY_SESSION_TIMEOUT_MINUTES`, `ACTIVITY_WORKDAY_START`, `ACTIVITY_RETENTION_DAYS` | Employee activity tracking (see `config/activity.php`). |
| `SNAPSHOTS_ENABLED` | Turns work snapshots on (default off). Changing it changes the notice version. |
| `TICKET_ID_PREFIX`, `SUPPORT_TIMEZONE` | Support ticket references and the support clock. |
| `ATTACHMENTS_*`, `TIME_AGENCY_SEES_ENTRIES` | Upload limits and time visibility. |

Hour and date rules: `config/scheduling.php` (6 h/day, 36 h/week, Monday to Saturday, non-working dates), `config/time.php` (timer and entry limits), `config/monitoring.php` (the notice text and categories), `config/support.php` (SLA targets and windows).

Frontend `.env.local`: `VITE_API_URL=http://localhost:8000/api` and `VITE_AUTH_MODE=api`.

## API cheat sheet for employee features

All routes are under `/api`, need the session cookie and, for writes, the `X-XSRF-TOKEN` header (call `GET /api/auth/csrf-cookie` first). The full tables are in `backend/README.md`.

| Method | Path | What |
|---|---|---|
| POST | `/auth/login`, `/auth/logout` | Sign in and out |
| GET | `/auth/me` | Current user (includes whether the notice must be accepted) |
| PATCH / PUT | `/auth/profile`, `/auth/password` | Change name, change password |
| GET | `/work-items/mine`, `/work-items/mine/tickets` | Your projects and tickets (with the calendar and capacity) |
| GET | `/work-items/mine/queue` | Your project queue (read only) |
| GET | `/tickets/key/{key}` | One ticket with its work order |
| POST | `/tickets/{ticket}/transitions` | Run a workflow action `{action, comment?}` |
| PATCH | `/tickets/{ticket}/status` | Advance a ticket (start, review, done where allowed) |
| POST | `/tickets/{ticket}/comments` | Comment (internal notes allowed for employees) |
| POST | `/tickets/{ticket}/time/start`, `/time`; `/time/stop`; GET `/time/active`, `/time/week` | Timer, manual entries, timesheet |
| PATCH / DELETE | `/time/{entry}` | Edit or delete your entry (48 hours) |
| POST | `/tickets/{ticket}/hours-requests`; PATCH `/hours-requests/{id}/cancel` | Ask for more hours; withdraw |
| GET / POST / PUT | `/notifications`, `/notifications/unread-count`, `/notifications/{id}/read` (POST), `/notifications/read-all` (POST), `/notifications/preferences` (GET, PUT) | Bell and settings |
| GET / POST | `/employee/monitoring-policy`, `/employee/monitoring-policy/accept` | Read and accept the notice |
| POST | `/employee/heartbeat` | Silent app heartbeat (`{idle}` only) |
| POST | `/browser-history/sync`; GET `/browser-history/snapshots/me` | Extension upload; your own snapshots |
| GET / POST | `/feedback`, `/feedback/{id}/reply` | Read your feedback; reply once |
| GET / POST | `/assistant/questions`, `/assistant/ask` | Ask |

## Testing

```bash
# Backend (PHPUnit, in-memory SQLite)
cd backend && php artisan test

# Frontend lint, unit tests, production build
cd frontend && npm run lint && npm test && npm run build

# Browser end-to-end (real servers on ports 8100/5273 and an isolated SQLite database)
cd frontend && npx playwright install chromium && npm run test:e2e

# Extension
cd extension && npm test
```

The end-to-end harness writes `backend/.env.e2e`, uses `backend/database/e2e.sqlite`, refuses to run against any other database, seeds one user per role through the real invite flows, and takes a few minutes because it waits out the real password-link throttle. Details are in `frontend/README.md`.

## Security and privacy notes

- Every endpoint derives the agency and user from the session, never from request input. Another agency's resources answer 404.
- Passwords are hashed; a signed-in password change signs out other devices. Emailed links use `FRONTEND_URL` only.
- Uploads go to a private disk under random names, are content-sniffed and are served only through authorised routes with `nosniff` and forced download.
- Briefs and tickets must not hold passwords or API keys; the forms warn when text looks like a secret.
- Employee monitoring is limited to the categories in `config/monitoring.php`, is read-only for everyone, is never shown to the employee being monitored, and is deleted after the retention period.

## Troubleshooting

| Problem | Likely cause and fix |
|---|---|
| No emails or notifications arrive | The queue worker is not running: `php artisan queue:work`. In development read `backend/storage/logs/laravel.log`. |
| Reminders and timers never fire | The scheduler is not running: `php artisan schedule:work`. |
| Password link points to `localhost` in production | Set `FRONTEND_URL` in the production `.env` and clear config cache (`php artisan config:clear`). |
| Login or API calls fail with 419 or CORS errors | `FRONTEND_URL` and `VITE_API_URL` must match the real origins; use the same host name (`localhost`) for both. |
| Employee is stuck on the notice screen | They must accept the *Work activity notice*; it appears again whenever the notice version changes. |
| "Start project" is disabled | The schedule is not confirmed yet, or another of your projects is in progress. |
| "Send to review" is refused | The ticket has a work order and the Delivery section needs "what was done" plus at least one link. |
| Uploaded logos or files return 404 | Run `php artisan storage:link` and check the file limits in `php.ini`. |
| MySQL (XAMPP) will not start | A corrupt system table or a port conflict; check `xampp/mysql/data/mysql_error.log`. |
