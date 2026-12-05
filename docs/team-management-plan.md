# Team Management: plan for a separate internal-team area

Status: proposal, nothing built yet. Written 2026-12-04.

## 1. Goal

Today "Team tasks" is one sidebar item inside the normal employee/admin app, with tabs on top (Overview, My work, Departments, Hours, People). The internal team needs its own product area: its own shell, its own sidebar, a dashboard, an employees directory, department pages, task views and reports, with task assignment and planning that work like ClickUp. Agencies and their clients never see it, as now.

Principles:
- **Extend, do not rebuild.** The API, tables and permission rules under `/api/team` already work (departments, lists, tasks, subtasks, statuses, custom fields, automations, templates, repeats, tags, kinds, waits-for, checklist, comments, files, trash, timers). The work is mostly a new front end shell, a few new tables and a handful of new endpoints.
- **One shell, real sidebar.** No more tabs inside one page. Each area is its own route and its own page.
- **Same login, same session.** No new account type. People reach the area from the main app and can go back to it.

## 2. What exists today (verified in the code)

- Frontend: `features/team` with pages Dashboard, Spaces (now "Departments"), Space (department), Person; the whole area is one link in `SIDEBAR_ITEMS` in `auth/RouteGuards.jsx` and renders inside `AppLayout`.
- Backend: routes under `Route::middleware(['web','auth','team'])->prefix('team')`; the `team` middleware admits only admin and employee (anyone else gets 404). Standing per department comes from `TeamAccess::standing`: admin, lead, member or none. A "team lead" is a flag on `team_space_members`, not a login role.
- `ROLES` already contains `team_lead` and `qa`, but both land on `/profile` and have no workspace. They are unused for team work. Recommendation below: leave them alone.
- Data model: spaces (shown to people as departments), members, lists, tasks (one level of subtasks), statuses, fields, automations, templates, kinds, tags, task waits, checklist, comments, files, history events, soft-deleted tasks (30 days).
- Precedent for a sub-area with its own layout: the attendance pages (`AdminAttendanceLayout`, `AttendanceLayout`). The new area follows the same pattern but with its own full shell.

## 3. Target structure

Entry: one item in the main sidebar, "Team Management", for people who may use it. It opens the new shell at `/team`. The shell has a "Back to main app" link and keeps the notification bell, timer pill and assistant.

Own sidebar:

| Section | Route | What it is |
|---|---|---|
| Home | `/team` | The dashboard: what needs a decision or attention today; KPIs; review queue; blocked and overdue; working now; progress by list. For members: their day. |
| My tasks | `/team/my-tasks` | Everything assigned to me, grouped by due date, with quick add and timer. Later also an inbox (mentions, assignments, due soon). |
| Departments | `/team/departments` | Cards for the departments I belong to; admin creates and manages them. |
| Department page | `/team/departments/:id` | Header with people and status counts. Its own sub-navigation: Lists, Board, Calendar, Timeline, Workload, Members, Settings (steps, fields, rules, templates, trash). |
| Employees | `/team/employees` | Directory of internal people: filter by department, role in team, availability; profile page per person (see 5). |
| Tasks | `/team/tasks` | Every task I may see, across departments, with filters, saved views and bulk edit. |
| Reviews | `/team/reviews` | Tasks waiting for my approval (leads and admin). |
| Hours | `/team/hours` | Timesheets by person, department and list; CSV. |
| Reports | `/team/reports` | Throughput, overdue trend, cycle time, workload by person (leads and admin). |
| Settings | `/team/settings` | Admin: kinds of work, default statuses, templates library, who may use the area. |

Old URLs (`/team/spaces/:id`, `/team/people/:id`, `/team/my-work`) redirect to the new ones so links in notifications and the timer pill keep working.

## 4. ClickUp parity: where we stand

| ClickUp concept | Here | Phase |
|---|---|---|
| Workspace > Space > Folder > List > Task > Subtask | Department > List > Task > Subtask. No folders. | 2 (folders) |
| Task IDs (e.g. WEB-42) | Missing (numeric id only) | 2 |
| Multiple assignees, due and start dates, priority, estimate | Have | , |
| Watchers / followers | Missing | 4 |
| Custom statuses per space | Have (steps inside five base statuses) | , |
| Custom fields | Have (text, number, date, choice) | 5 (add people, checkbox, URL) |
| Tags, task types ("kinds") | Have | , |
| Checklists, comments with @mentions, attachments, history | Have | , |
| Time tracking, estimates | Have (employee only) | , |
| Dependencies ("waits for") | Have, no visual | 5 (arrows on timeline, auto-shift) |
| Recurring tasks, templates, automations | Have | 5 (more triggers and actions) |
| Views: List, Board, Calendar, Timeline | Have | 2 |
| Views: Table, Workload, saved views | Missing | 2 (Workload), 4 (saved views, Table) |
| Bulk edit, multi-select, drag to reorder | Missing | 4 |
| Inbox / notifications centre | Partial (global bell) | 1 |
| Dashboards with widgets, goals | Missing | 5 |
| Forms to create tasks, Docs, Whiteboards, Chat | Missing, out of scope for now | later |

## 5. Employees page

Superseded by section 10, which covers the directory and the profile at the scale of 1000 people. The source of truth stays the existing `users` and `employee_profiles` tables; there is no second people table.

## 6. Roles and permissions

Keep the single `employee` login role. Add a team-level role instead of new global roles:
- Per department: `lead`, `member`, plus a new `viewer` (read only, for people from other teams).
- Per workspace: admin only for now. Optional later: a "Team manager" flag for a non-admin who can create departments.
- Who may open the area at all: today every employee. Proposal: an explicit "Team Management access" switch per employee, on by default for existing employees, so that a future non-team employee (for example an agency-attached builder) can be kept out.
- `team_lead` and `qa` global roles: leave unused. Mapping them would create two ways to be a lead.

## 7. Backend changes

Existing endpoints keep working. New or changed:
- `GET /team/home` (a lighter version of today's `/team/dashboard`, split so each page loads only what it shows).
- `GET /team/employees`, `GET /team/employees/{id}`, membership bulk update.
- `GET /team/tasks` (cross-department list with filters, search, pagination), `PATCH /team/tasks/bulk`.
- `GET /team/inbox` and read state (assigned to you, mentioned, due soon, handed over).
- Saved views: `team_saved_views` (user, scope, filters json, sort, columns).
- Task numbers: `team_spaces.key` (short code) and `team_tasks.number`; unique per department.
- Folders: `team_folders` between department and list (nullable, so existing lists keep working).
- Watchers: `team_task_watchers`.
- Reports: aggregate queries behind `GET /team/reports/*`, cached.
- Access switch: `users.team_access` boolean (or a row in an existing settings table) checked by the `team` middleware.


## 8. Built for scale: 1000 employees, 50 departments

Design target: 1000 people, 50 departments, about 20,000 live tasks, 100+ people using it at once. Today's code is built for a small team and would not hold:

| Today | Problem at scale |
|---|---|
| `GET /team` loads every department with all its members | 50 departments x 20 members, every page view |
| `GET /team/people` returns everyone, unpaginated | a 1000-row dropdown in every dialog |
| `GET /team/spaces/{id}` loads every task of the department (`->get()`, no limit) | one busy department can be thousands of tasks |
| Dashboard computes workload for every person on each load | slow and unreadable at 1000 rows |

Rules for all new work:
- Every list is server-side: search, filter, sort and pagination (50 rows a page, or infinite scroll with a cursor). No endpoint returns "everyone" or "all tasks".
- People pickers are searchable and load as you type (type-ahead, 20 results), grouped "In this department" and "Everyone".
- Counts (open, overdue, blocked per department and per person) come from aggregate queries, cached for a minute and refreshed on change, not computed from loaded rows.
- Indexes on (department, status, due date), (assignee, status), (list, position); lists of rows are virtualised in the browser.
- A demo data seeder (`team:demo-seed`: 1000 users, 50 departments, 20k tasks) so every screen is designed and tested against realistic volume, not three rows.

## 9. Sidebar that stays readable with 50 departments

The department list lives in the sidebar and is part of the plan from phase 1:

- A **Departments** group that expands and collapses, remembered per person.
- Inside it, in this order: **Pinned** (the person's favourites), **Recent** (last five opened), then **All departments** grouped by a new optional **division** (for example Delivery, Growth, Support). A division folds away. A department with no division sits under "Other".
- A search box at the top of the group ("Find a department", also Ctrl+K) that filters the tree as you type and jumps to any department, list, task or person.
- Each department expands to its lists, loaded only when opened. Each row shows a small count (overdue first, else open) and a dot for unread activity.
- A new department appears in the sidebar at once under its division, for the people in it and for admins. Admins can see all 50; members see only their own, so a member's sidebar stays short.
- Pin, order and fold state is stored per person (`team_space_user`: pinned, sort, collapsed), so it follows them across devices.
- "Show all departments" opens the Departments directory page: a table with search, division filter, lead, members, open and overdue counts.

## 10. Employees: a proper directory and profile

An **Employees** page of its own (`/team/employees`), a server-side table, not cards:

- Columns (the person can choose them): name and photo, job title, discipline, departments (first two as chips, "+3"), role in each department, open tasks, overdue, workload against weekly capacity, availability today (in, on leave, off), timezone, status (active or deactivated). Click a row to open a side peek; click the name for the full page.
- Filters: department, role (admin, department lead, member, viewer), discipline, availability, workload band (free, balanced, overloaded), "no department yet", deactivated. Filters can be saved as named views. Search by name, email or skill.
- Bulk actions on selected rows: add to or remove from a department, change role in a department, hand over open tasks, export CSV.
- Role is always visible: a coloured badge on every person (admin, lead, member, viewer) wherever their name appears with a department.

**Employee page** (`/team/employees/:id`), tabs: Overview (summary, departments with role and since-when, current load), Departments and roles (edit membership and role per department), Tasks (open, overdue, recently done; filterable), Workload (a week and month view of estimated hours against capacity and approved leave), Hours (timesheets), Activity, and for admins only a Profile tab linking to the HR record.

Names that clash and how to settle them:
- The HR profile already has a field called `department` with a fixed list (ghl, web, ads, software, design, qa, other). The new team departments are free-form, created by the admin, and a person can be in several. Plan: in the interface the HR field is renamed **Discipline** (one per person, from HR), and **Department** means the team department only. Discipline can be used to suggest departments, never to grant access.
- per-person fields (capacity `weekly_capacity_hours` and reports-to `team_lead_id` already exist in `employee_profiles`): `weekly_capacity_hours` (default 40) and optional `reports_to` (manager). Everything else already exists in the employee profile.

## 11. Assigning work when there are many people

- The assignee picker is a search box. Results show the person, their role in the department, open task count, and availability ("6 open, on leave Thursday"), so the choice is informed without opening another page.
- Sort and filter: "In this department", "Least loaded", "Available today".
- Assign several people, bulk assign selected tasks, "assign to me", "unassigned" queue per department (what no one has picked up).
- A default assignee per list and an automation "assign round robin among these people".
- Warnings before an assignment: person is overloaded, on leave, or not in the department. Not a hard stop for leads and admins.
- Cross-department help: a **viewer** or **guest** from another department can be added to one task without joining the whole department.

## 12. Making it look and read professionally

The current screens read as generic because every area is a stack of similar cards and full-width tables. The redesign works from a small design kit applied to every page, designed before it is built:

1. **Page template.** Fixed pattern: breadcrumb, title with one-line description, primary action at the right, toolbar (search, filters, view switch, column picker), then content. The same on every page, so people learn it once.
2. **Tables first.** Lists of people, departments and tasks are dense tables with sticky headers, resizable and choosable columns, row hover, selection checkboxes and a density toggle (comfortable or compact). Cards are for summaries only.
3. **Progressive disclosure.** Show the five facts a person needs; put the rest in a right-hand side panel (peek) opened from a row, so context is never lost.
4. **Status and priority language.** One colour and icon set for statuses, priorities and roles, with accessible contrast (WCAG AA), used identically in tables, boards and badges.
5. **Avatars and role badges everywhere** a person appears.
6. **Real empty, loading and error states** (skeletons, not spinners; empty states that say what to do next).
7. **Speed tools.** Ctrl+K command palette (jump to anything), keyboard shortcuts (C new task, / search), inline editing of status, assignee and due date in the table.
8. **Responsive.** Sidebar collapses to icons, tables turn into stacked rows on phones.
9. **Process.** Wireframes for the six key screens first (Home, Department page, Employees table, Employee page, Task panel, Sidebar) and a review with you before any build; then build against the seeded 1000/50/20k data and check each screen in the browser at desktop and phone width.

## 13. Phases (revised)

Each phase ships on its own behind the same sidebar link, with backend and frontend tests and a browser check.

0. **Design and scale foundation (M).** Wireframes and the design kit (tokens, page template, table, badges, side panel); the demo seeder; pagination and search contracts for the existing list endpoints; indexes. No visible change yet. Acceptance: you approve the wireframes; the seeded data loads every existing page in under a second.
1. **Shell, sidebar and navigation (M).** New `TeamLayout` with the sidebar (Pinned, Recent, divisions, search, lazy lists), header, back link and Ctrl+K; routes moved to the new paths with redirects; current pages mounted unchanged inside. Includes divisions and per-person pin and fold state. Acceptance: a new department shows up in the sidebar immediately; 50 departments stay usable; old links still work.
2. **Home, My tasks, Departments (M).** Home dashboard; My tasks with inbox groundwork; Departments directory; the department page as routed sub-pages (Lists, Board, Calendar, Timeline, Workload, Members, Settings); folders and task IDs.
3. **Employees (L).** The directory table with filters, saved views, columns and bulk actions; the employee page with its tabs; discipline rename; capacity; availability from attendance; membership and role editing.
4. **Assigning and tasks everywhere (L).** Type-ahead assignee picker with workload and availability; global Tasks page; saved views; Table view; multi-select and bulk edit; watchers; inbox with read state.
5. **Reviews, Hours, Reports (M).** Split from today's dashboard; reports with trends; export.
6. **ClickUp parity extras (L).** Dependency lines and auto-shift, more field types and automations (including round robin), goals and dashboard widgets, forms.
7. **Hardening (S).** Access switch, viewer and guest roles, audit of every route against the `team` middleware, load test on the seeded data, removal of old redirects.

## 14. Risks

- Scope: phases 3, 4 and 6 are large. Ship 0 to 3 first and reassess.
- Designing against three rows hides every scale problem; the seeder in phase 0 is not optional.
- The department page is already heavy (about 330 lines). Splitting it into routed sub-pages is the main refactor; do it in phase 2.
- Notification and email links point at old URLs: keep redirects for at least one release.
- The access switch and role checks must be enforced on the API, not only hidden in the sidebar.
- Renaming the HR "department" to "Discipline" touches the admin employee screens and their tests.

## 15. Questions to settle before phase 0

1. Name shown in the main sidebar and shell: "Team Management", "Team HQ", something else?
2. Should every current employee get access, or only people you switch on?
3. Divisions (grouping of departments in the sidebar): do you want them from the start? Suggested names?
4. Is a read-only **viewer** role needed now?
5. Weekly capacity: one default (40 h) for everyone, or set per person?
6. Should admins also get a link inside the main admin app, or only the new area?
7. OK to rename the HR "department" field to "Discipline" in the interface?

## 16. Phase 0 measurements (1000 people, 50 departments, 20,000 tasks)

Seeded with `php artisan team:demo-seed` into a throwaway database. Times are one request as the administrator.

| Endpoint | Before | After indexes | Verdict |
|---|---|---|---|
| `GET /team` (departments) | 378 ms, 149 KB | same | Acceptable, but ships every member of every department. Needs counts only. |
| `GET /team/people` | 84 ms, 48 KB | 62 ms with `?q=&limit=` | Fixed by the new search contract. |
| `GET /team/spaces/{id}` (busiest) | 2231 ms, 299 KB | 441 ms | Loads every task of the department; needs pagination in Phase 1. |
| `GET /team/people/{id}` | 11.4 s | 10.8 s | Not an index problem: it loads every task of every shared department into PHP. Must be rewritten as SQL aggregates. |
| `GET /team/dashboard` | did not finish in 200 s | not re-run | Same cause (`TeamDashboard::tasks()` hydrates all tasks with relations). Must be rewritten before the new Home page. |

Conclusion: indexes and the people search are in. The dashboard and person endpoints need a query rewrite (aggregates in SQL, limited lists) as the first task of Phase 1; the new Home and Employee pages depend on it.
