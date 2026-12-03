# Plan: Team tasks, a separate module for the internal team

Status: Stages A (spaces, team leads, lists, tasks, subtasks, history, notifications), B (time on tasks, dashboards), C (snapshots and activity on tasks), D (board, comments, files, checklists, tags) E (calendar, recurring tasks, daily summary, export) and F (timeline, waiting links, own statuses and fields, rules, templates) built. Written 3 December 2026; team lead role, employee parity and snapshots added the same day.

Choices made while building Stage A: the three starting spaces and the kinds of work are created by the migration; leads create and rename lists, only the admin archives or restores them; a person removed from a space comes off its tasks.

Choices made while building Stage B: only an employee assigned to a task logs time on it (admin accounts cannot); a task with logged time cannot be deleted; finishing, unassigning or archiving stops the running timer; in workload an estimate shared by several people is split between them; the hours CSV download is for the admin.

Choices made while building Stage C: a running task timer comes before a ticket left in progress; a record keeps its task mark even if the time or task is later removed, so it never reaches an agency; the admin opens records from a task or a person page into the browser history screen, and each opening is written to the audit log (as is each picture); the monitoring notice changed, so its version went up (7.x, or 8.x with presence checking) and employees accept it again before anything more is recorded.

Choices made while building Stage D: everyone who can open a space comments, adds files and works the checklist on its tasks; a person removes their own comments and files, a team lead or the admin any; a mention is written as @ and the full name, and reaches members of the space and admins; tags belong to one space and disappear when no task carries them; a checklist does not change progress, which still follows subtasks and status; the board shows all five statuses, and a card moves by dragging or with its status box; files follow the existing upload types and sizes, without zip archives, and at most 50 per task.

Choices made while building Stage E: a team lead or the admin sets a task to repeat (every working day, week, two weeks or month), it needs a due date, and subtasks repeat with their task; the next one is made when the task is finished or the morning after its due date, with the same people, tags, checklist and subtasks, not started and without time, comments or files; missed dates are skipped; deleting the newest task of a series ends it, and an archived list or space makes nothing until restored. The daily summary is one notice in the app (no email) at the morning summary time on working days, for assignees about their own tasks and for leads about their teams. The calendar shows a month of tasks (not subtasks) on their due dates. The task export (CSV, per space) is for the team lead and the admin.

Choices made while building Stage F: the team lead or the admin sets up a space; an own status is a named step inside one of the five statuses, so counting and progress do not change; fields are text, number, date or choice; a task cannot be finished while a task it waits for is open, and circles are refused; a template keeps wording, kind, priority, estimate, tags, checklist and subtasks, never people or dates; rules react to a task being created or changing status, and what a rule does never sets off another rule; at most 20 of each per space.

Going live: the server scheduler must be running, or nothing repeats and no summary is sent.

## 1. Goal

One place where Digikon's own team plans, assigns and tracks work, in the style of ClickUp, kept apart from agency projects and tickets. The work can be of any kind (web, ads, design, content, operations); nothing in it is specific to GoHighLevel.

| | Agency side | Team tasks (new) |
|---|---|---|
| Who uses it | Agency owners and their people | Digikon's own team (Admin and Employee) |
| What it holds | Projects and tickets for any service they order | Any work the team plans and tracks |
| Who sees it | The agency sees its own work | Agencies and their clients never see any of it |
| Plan hours | Counted as today | Never counted |

## 2. Words

| Word | Meaning | Example |
|---|---|---|
| Space | A department or area, with its own members | Web, Ads, Company |
| List | A project or stream of work inside a space | Company website |
| Task | One piece of work | Fix the checkout page |
| Subtask | A smaller step of a task, one level only | Test on a phone |

## 3. A task

| Field | Rule |
|---|---|
| Title | Required, up to 160 characters |
| Description | Optional |
| Kind of work | Optional label the admin can edit: Web, Ads, Design, Content, Operations, Other |
| Assignees | None, one or several; only members of the space |
| Status | To do, In progress, In review, Blocked, Done. New tasks start at To do |
| Priority | Low, Normal, High, Urgent. Normal if not chosen |
| Start date, due date | Optional; due is never before start |
| Estimate | Optional, in hours |
| Progress | From subtasks done; without subtasks, from the status |
| Blocked reason | Required when the status is Blocked |
| History | Who changed what and when, kept automatically |

No GoHighLevel fields, briefs or service questions appear on a task. A task moved to Done stops any timer running on it. A task with open subtasks can be finished, after a warning.

## 4. Team members and roles

**An internal team member is the same Employee as an agency employee.** Everything they have today stays the same: sign-in, check-in and attendance, leave and requests, timer and timesheet, browser extension, work snapshots, performance, pay and documents, announcements, feedback and private reports. One person can hold agency work and team tasks at once, with one account, one timer and one week.

**Team lead** is a role the admin gives a person for one or more spaces. The person keeps their normal employee account, so nothing about their own work changes; they also get the team lead dashboard for those spaces.

| Action | Admin | Team lead of the space | Employee in the space | Others |
|---|---|---|---|---|
| Create or archive a space; choose members and leads | Yes | No | No | No |
| See the space and its tasks | All | Yes | Yes | No |
| Create lists | Yes | Yes | No | No |
| Create and edit tasks | Yes | Yes | Yes | No |
| Assign tasks to others | Yes | Yes | Only to themselves | No |
| Change status | Yes | Yes | Tasks assigned to them or created by them | No |
| Delete a task with no time on it | Yes | Yes | Only their own creation | No |
| See members' progress and hours on the space's tasks | Yes | Yes | Own only | No |
| See snapshots and browser activity | Yes | No | No | No |
| Log time on a task | If an employee and assigned | If assigned | If assigned | No |

A team lead cannot see snapshots, browser activity, pay, documents, private reports, attendance records, other spaces or any agency work through this role. Agency and client accounts get "not found" on every Team tasks address.

## 5. Dashboards and screens

Team tasks is a separate area with its own menu entry. The current employee home stays as it is. What it shows depends on the person.

| Part | Employee | Team lead | Admin |
|---|---|---|---|
| Running timer, own hours today and this week | Yes | Yes | If an employee |
| My tasks: Overdue, Today, This week, Later, No date | Yes | Yes | Yes |
| Quick add | Yes | Yes | Yes |
| Who is working on what now | No | Own spaces | All |
| Progress per list: done, open, blocked, overdue | Own lists, counts only | Own spaces | All |
| Hours per person and per list, by day, week or month, against estimates | Own | Own spaces | All, with export |
| Workload: open tasks and estimated hours per person | No | Own spaces | All |
| Snapshots and activity per person | No | No | All |

| Screen | Contents |
|---|---|
| Dashboard (`/team`) | The parts above |
| List | Table of tasks with filters for status, assignee, priority, kind and due date; add a task in place |
| Task | Side panel: all fields, subtasks, time, progress, history; later comments, files, checklist |
| Person (lead, admin) | One member's tasks and hours for a chosen day or week; snapshots for the admin only |
| Spaces (admin) | Create spaces, choose members and leads |
| Board, Calendar (later stages) | Columns by status; tasks on due dates |

Ease rules: one main action per row; starting a timer or changing a status takes one click; plain words; works on a phone and with the keyboard.

## 6. Hours

Hours tracking stays as it is.

- The same single timer: starting one on a task stops any other.
- The same manual entry limits, 24 hour edit window, check-in rule and admin corrections.
- Task time appears in the same weekly timesheet and attendance totals.
- Task time never uses a client's plan hours, and a plan ending never stops a task timer.

## 7. Snapshots and activity on team tasks

**Only the admin sees snapshots and browser activity.** Team leads and other employees never do.

The existing extension and rules are used: consent first, working hours for snapshots, the same retention, and every admin view is logged.

- Browser activity and snapshots are linked to a team task while its timer is running.
- Agencies never see records linked to a team task, even from their own dedicated employee.
- No new viewer is added. Before this goes live, check that the monitoring notice's description of when recording happens also covers team tasks.

## 8. Notifications

| When | Who is told |
|---|---|
| Assigned to a task | The new assignee |
| Task set to Blocked | The task's creator and the space's leads |
| Task moved to In review | The space's leads |
| Mentioned in a comment (later stage) | The person mentioned |
| Due today or overdue | The assignees and leads, once a day in one summary |

Nobody is notified about their own action.

## 9. How it is built

- New tables: `team_spaces`, `team_space_members` (with a lead flag), `team_lists`, `team_tasks`, `team_task_assignees`, `team_task_events`. Tickets and projects are not reused.
- `time_entries`, browser history and snapshots each get one new optional column, `team_task_id`, so there stays a single timer, timesheet and extension.
- Plan hours already ignore time that has no project and no ticket; a test will guard this.
- Agency monitoring queries must exclude team task records; a test will guard this too.
- Server routes under `/api/team`, for admin and employee only. Membership and lead status are checked on every request. Snapshot and activity routes stay admin only.
- The unused "Team lead" login role in the code stays unused: lead is a setting on the space membership.

## 10. Stages

Each stage is built, tested and committed on its own. Nothing is pushed or deployed without approval.

### Stage A: Spaces, roles and tasks
1. Tables and access rules, with tests for all four columns of section 4.
2. Spaces, members and team leads.
3. Lists, tasks, subtasks, history, list view and task panel.
4. Assigned, Blocked and In review notifications.

Done when: an admin creates a space with a lead and two employees, the lead gives them tasks, and a non-member and an agency account cannot open it.

### Stage B: Time and dashboards
1. Timer and manual time on a task, in the same timesheet.
2. Employee dashboard with My tasks and quick add.
3. Lead and admin dashboards: working now, progress, hours against estimates, workload.

Done when: a task is timed and finished, its hours show for the employee, lead and admin, and no agency's plan changes.

### Stage C: Snapshots and activity
1. Link activity and snapshots to the running task.
2. Admin view of them per person and per task, with view logging.
3. Check the monitoring notice wording.

Done when: the admin sees snapshots for task time, and a team lead and an agency owner see none of it.

### Stage D: Working together
Board view, comments with mentions, files, checklists, tags.

### Stage E: Planning
Calendar view, recurring tasks, daily due and overdue summary, export.

### Stage F: Only if wanted
Timeline (Gantt) view, dependencies, custom statuses and fields, automations, templates.

## 11. Not included

- Anything agencies or clients can see.
- Chat, documents or whiteboards.
- Importing from ClickUp.
- Pay or cost calculations.

## 12. Effect on the earlier plan

- Replaces Phase 4 (internal company work) in `service-lines-plan.md`.
- Covers several people on one internal task. Phase 5 is only needed if agency projects need that too.
- Replaces Phase 3 for internal work. Leads for agency support queues are still separate and not planned here.

## 13. Rules

- Interface in English; the word is "Employee".
- Existing projects, tickets and plans keep working as they do now.
- Tested on the local database first.

## 14. Decisions to confirm

| Question | Default if you agree |
|---|---|
| Is team lead a role per space on a normal employee account? | Yes |
| May an employee assign tasks to others? | No, only to themselves |
| May a team lead approve leave or correct time? | No, that stays with the admin |
| Should a team lead also assign agency support tickets? | Not in this plan |
| Which spaces to start with? | Web, Ads, Company |
