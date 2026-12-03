# Plan: Team tasks, a separate module for the internal team

Status: defined, nothing built. Written 3 December 2026.

## 1. Goal

One place where Digikon's own team plans, assigns and tracks work, in the style of ClickUp, kept apart from agency projects and tickets.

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
| Assignees | None, one or several; only members of the space |
| Status | To do, In progress, In review, Blocked, Done. New tasks start at To do |
| Priority | Low, Normal, High, Urgent. Normal if not chosen |
| Start date, due date | Optional; due is never before start |
| Estimate | Optional, in hours |
| Blocked reason | Required when the status is Blocked |
| History | Who changed what and when, kept automatically |

A task moved to Done stops any timer running on it. A task with open subtasks can be finished, after a warning.

## 4. Who can do what

| Action | Admin | Employee who is a member | Other employee |
|---|---|---|---|
| Create, rename, archive a space; choose members | Yes | No | No |
| See the space and its tasks | Yes | Yes | No |
| Create a list | Yes | Yes | No |
| Create, edit, assign, move tasks | Yes | Yes | No |
| Log time on a task | Only if an employee | When assigned to it | No |
| Delete a task | Yes | Only one they created, with no time on it | No |
| Archive a list | Yes | No | No |

Archiving hides; nothing with logged time is ever erased. No new login role. Agency and client accounts get "not found" on every Team tasks address.

## 5. Screens

| Screen | Contents |
|---|---|
| Dashboard (`/team`) | Running timer, hours today and this week, quick add, My tasks grouped Overdue / Today / This week / Later / No date, your lists with open counts, newly assigned to you |
| List (`/team/lists/…`) | Table of tasks with filters for status, assignee, priority and due date; add a task in place |
| Task | Opens as a side panel: all fields, subtasks, time, history; later comments, files, checklist |
| Spaces (admin) | Create spaces, choose members |
| Board (Stage B) | One column per status, drag or use a menu |
| Calendar (Stage C) | Tasks on their due dates |
| Team view (Stage C, admin) | Who is working on what now, overdue tasks, workload per person |

Navigation: a "Team tasks" entry for admins and employees. The current employee home stays as it is.

Ease rules: one main action per row; starting a timer or changing a status takes one click; plain words; works on a phone and with the keyboard.

## 6. Hours

Hours tracking stays as it is.

- The same single timer: starting one on a task stops any other.
- The same manual entry limits, 24 hour edit window, check-in rule and admin corrections.
- Task time appears in the same weekly timesheet and attendance totals.
- Task time never uses a client's plan hours, and a plan ending never stops a task timer.

## 7. Notifications

| When | Who is told |
|---|---|
| Assigned to a task | The new assignee |
| Mentioned in a comment (Stage B) | The person mentioned |
| Task set to Blocked | The task's creator |
| Due today or overdue | The assignees, once a day in one summary |

Nobody is notified about their own action.

## 8. How it is built

- New tables: `team_spaces`, `team_space_members`, `team_lists`, `team_tasks`, `team_task_assignees`, `team_task_events`. Tickets and projects are not reused.
- `time_entries` gets one new optional column, `team_task_id`, so there stays a single timer and a single timesheet.
- Plan hours already ignore time that has no project and no ticket; a test will guard this.
- Server routes under `/api/team`, for admin and employee only. Space membership is checked on every request.
- Screens under `frontend/src/features/team`.

## 9. Stages

Each stage is built, tested and committed on its own. Nothing is pushed or deployed without approval.

### Stage A: Tasks, assigning and time

1. Tables, access rules and their tests.
2. Spaces and members (admin).
3. Lists and tasks with all fields in section 3, subtasks, history.
4. List view with filters, and the task panel.
5. Timer and manual time on a task; timesheet shows it.
6. Dashboard with My tasks and quick add.
7. Assigned and Blocked notifications.

Done when:
- an admin creates a space and a list and gives a task to two employees;
- both see it on their dashboard, time it and move it to Done;
- the time is in their week and in no agency's plan;
- a non-member and an agency account cannot open it.

### Stage B: Working together

1. Board view.
2. Comments with mentions.
3. Files, using the same safety checks as other uploads.
4. Checklists and tags.

Done when: a task can be discussed, given files and moved on the board.

### Stage C: Planning and overview

1. Calendar view.
2. Admin Team view: working now, overdue, workload.
3. Progress per list.
4. Recurring tasks.
5. Daily due and overdue summary.

Done when: the admin can see on one screen who is overloaded and what is late.

### Stage D: Only if wanted

Timeline (Gantt) view, dependencies, custom statuses and fields, automations, list templates, a link from a task to an agency ticket.

## 10. Not included

- Anything agencies or clients can see.
- Chat, documents or whiteboards.
- Importing from ClickUp.
- Pay or cost calculations.

## 11. Effect on the earlier plan

- Replaces Phase 4 (internal company work) in `service-lines-plan.md`. No pretend agency account is needed.
- Covers several people on one internal task. Phase 5 is only needed if agency projects need that too.
- Phase 3 (team leads) can later become a lead per space.

## 12. Rules

- Interface in English; the word is "Employee".
- Existing projects, tickets and plans keep working as they do now.
- Tested on the local database first.

## 13. Decisions to confirm

| Question | Default if you agree |
|---|---|
| Can employees create tasks, or only the admin? | Employees can, in their spaces |
| Can an employee log time on a task not assigned to them? | No; they assign themselves first |
| Do agency tickets also appear in Team tasks? | No, they stay separate at first |
| Must a task have an estimate? | No |
| Which spaces to start with? | Web, Ads, Company |
