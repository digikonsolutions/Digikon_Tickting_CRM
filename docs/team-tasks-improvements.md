# Team tasks: review, improvements and UI/UX plan

Written 3 December 2026. Based on reading the code and running the tests (82 backend, 15 frontend, all passing). Not yet looked at in a browser, so every screen remark below comes from the code and needs a look on screen before it is built.

Companion to `team-tasks-plan.md`, which describes what was built.

## 1. Where it stands

| Area | State |
|---|---|
| Access | Admin and Employee only; everyone else gets "not found". Team lead is a flag on a space membership. Membership is checked on every request. |
| Dashboard | One page (`/team`) for everyone. It shows more for a team lead (own spaces) and the admin (all spaces). There is no separate admin dashboard. |
| Space | List, Board, Calendar and Timeline views, filters, task panel, templates, own statuses and fields, rules. |
| Agency separation | No leak found: agency monitoring queries drop records with a task, plan hours ignore task time, usual hours join by ticket. One gap in proof, see 2.1. |

## 2. Improvements (behaviour and safety)

### 2.1 One more guard test (small)
Start a task timer, then assert the agency activity feed gets no new rows. The activity feed (`AgencyMonitoring::activity`) has no task filter. Nothing writes task time into it today, but nothing stops a later change doing so.

### 2.2 Admin overview (medium)
The admin has no page that answers "is anything wrong right now". Add a summary strip at the top of `/team`, for the admin and for leads (their own spaces):

- Open tasks, Blocked, Overdue, Timing now, Due today.
- Each number opens the space list already filtered (blocked, overdue).
- A "Blocked tasks" and "Overdue tasks" list below it, oldest first, with who and which space.

### 2.3 The admin who is not an employee (small)
The admin gets no "Logged today / this week" cards (only employees do), and "My tasks" fills with everything assigned to them. Show an admin who has no tasks of their own the team view straight away, and hide an empty "My tasks".

### 2.4 Status mismatch between screens (small, a real inconsistency)
On a space page the status box offers the space's own steps (`StatusSelect`). On the dashboard "My tasks" it offers only the five fixed statuses and sends only `status`. A task sitting on an own step therefore shows the wrong choice there, and changing it drops the step. Use the same status box on both.

### 2.5 Lead hand-over and gaps (small)
- A space with no team lead shows "No team lead yet" but nobody is told. Tell the admin once when a space has had no lead for 7 days, or when its only lead is removed or deactivated.
- When a lead is removed from a space, show the admin how many tasks were waiting for their review.

### 2.6 Review and approval (medium, optional)
A task set to "In review" notifies the leads, but there is no queue. Add "Waiting for my review" for leads: tasks in In review in their spaces, with Approve (to Done) and Send back (to In progress, with a note).

### 2.7 Going live (checks, not code)
- The scheduler must be running, or repeating tasks and the daily summary do nothing.
- Employees accept the new monitoring notice before task time is recorded.

## 3. UI and UX plan

Principles: one main action per row, plain words, the most urgent thing first, the same control looks and works the same everywhere, usable on a phone and by keyboard.

### 3.1 Dashboard (`/team`)
Today it is a long stack of up to seven cards. Change the order and the weight:

1. **Summary strip** (lead and admin): five numbers, each a link. Employees get a smaller strip: my overdue, due today, timing now.
2. **Needs attention** (lead and admin): blocked and overdue tasks, then "waiting for my review".
3. **My tasks** with quick add on the same card, not a card of its own.
4. **Team** (lead and admin): Working now and Workload side by side on a wide screen, stacked on a phone.
5. **Progress by list**.
6. **Hours** last, collapsed by default for an employee.

Also: show the spaces as small cards or chips at the top (name, open count, "you lead this"), so the way into a space is not only the "Spaces" button.

### 3.2 Space page
- The header carries five buttons (Export, Set up, New list, Members, view toggles). Group the rarely used ones (Export, Set up, Members) in one "More" menu; keep "New list" and the view toggle visible.
- Eight filters in one row. Show List, Assigned and Status; put the rest behind "More filters" with a count badge when any is set, and a "Clear filters" link.
- Add a saved quick filter row: Mine, Overdue, Blocked, Due this week.
- Keep the filter state in the address so a link shares it (the open task and view already are).
- The task row packs title, kind, repeat, subtasks, checklist, tags, waits and blocked reason into one cell. Keep the title and blocked reason; show the rest as small chips that wrap, in a fixed order.
- Show who leads the space as a badge next to the name, not in a line of names.

### 3.3 Task panel
- Put the fields people change most (status, assignee, due date, priority) at the top as one row of controls; put kind, estimate, repeat and custom fields under "Details".
- Tabs or sections for Subtasks, Checklist, Comments, Files, Time, History, with counts, so the panel does not scroll for ever.
- On a phone the panel opens full screen with a back button; the address keeps `?task=` so the browser back button closes it.

### 3.4 Spaces page
- Show the lead's name on the card (already there) and a warning badge when a space has no lead.
- For the admin, show the number of blocked and overdue tasks per space on the card.

### 3.5 Words and navigation
- The admin sidebar section "Team" and the employee section "My work" both contain "Team tasks". Rename the admin entry to "Team tasks" under "Work" and check it is not confused with the employee page at `/my-work/team`.
- Empty states say what to do next and who can do it (already good); keep that.

### 3.6 Phone and keyboard
- Board columns scroll sideways on a phone with a snap, and each card keeps the status box (dragging is not the only way).
- Every row action reachable by Tab; Enter opens the task; Esc closes the panel.

## 4. Order of work

| Step | What | Size |
|---|---|---|
| 1 | 2.4 status box mismatch, 2.1 guard test | Small |
| 2 | 3.1 dashboard: summary strip, needs-attention, spaces chips | Medium |
| 3 | 2.3 admin without own tasks | Small |
| 4 | 3.2 space page: More menu, fewer filters, quick filters | Medium |
| 5 | 3.3 task panel: top controls and sections | Medium |
| 6 | 2.5 lead gaps, 3.4 spaces page | Small |
| 7 | 2.6 review queue | Medium, optional |
| 8 | 3.6 phone and keyboard pass, then a check in the browser as admin, lead and employee | Small |

Each step is built, tested and committed on its own, as in the first plan.

## 5. Questions for you
1. Should the admin get a real "Team overview" as the first screen, or only the summary strip on the shared dashboard?
2. Is a review queue (2.6) wanted, or is the notification to the leads enough?
3. Should an empty space with no lead warn the admin by notification, or only by badge?

## 6. Not checked
- Nothing was seen in a browser.
- The task panel, board, calendar and timeline code were not read in full; points in 3.3 and 3.6 are from the file sizes and the space page.
