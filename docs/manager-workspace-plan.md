# Manager workspace and daily 6 hours: plan

Status: phases 1 to 3 built on 2026-12-05 (committed, not deployed). Phases 4 and 5 built on 2026-12-05 (committed, not deployed). Written 2026-12-05.

Sources: the voice note of 2026-12-04, and the team management parts of the "Agency Operations Intelligence Platform" PRD.

This plan covers client delivery (agencies, projects, tickets). The internal department area is a separate plan: `team-management-plan.md`.

## 1. What we want

- The admin creates managers. Each manager looks after some agencies (for example four). Each agency has its own employee.
- Every employee has a 6 hour day. A manager gives each employee tickets from that agency's projects.
- If one employee has 3 free hours and another agency's employee is already full, the manager can pass some of that second agency's work to the free employee.
- The manager sees, per employee: what was given today, what was worked, and what is left.
- The admin sees the same per manager: which agencies, which employees, and whether each day was filled.

## 2. What Digikon already has (checked in the code)

| Need | Today |
|---|---|
| Manager linked to agencies | `agency_profiles.account_manager_id`. Only an admin or `team_lead` account can be chosen, and the admin's "create user" form cannot create a `team_lead`. |
| 6 hour day, Monday to Saturday | `config/scheduling.php`. |
| Hours booked per person per day | `work_item_allocations`. The scheduler already stops a day going over 6 hours and counts bookings from all agencies. |
| Tickets given per day | `ticket_allocations`, planned inside the project's booked days. |
| Hours actually worked | `time_entries`. |
| Extra permissions per staff member | `staff_capabilities`, with an admin screen for it. |
| Agency sees only its own work | `AgencyMonitoring` hides records tied to another agency's projects and tickets. |

## 3. What is missing

1. **No manager screen.** Nothing shows a manager's agencies, people and day together.
2. **One employee belongs to one agency.** `employee_assignments.active_employee_id` is unique, and a ticket is worked by its project's employee. Lending hours is therefore impossible today.
3. **Leave and holidays do not reduce free hours.** The project scheduler does not read approved leave or attendance holidays.
4. **After 12:00, today cannot be booked** (`today_cutoff_hour`). A manager who notices 3 free hours in the afternoon cannot fill them.

## 4. Decisions

| Question | Decision | Why |
|---|---|---|
| Who is a manager? | An employee with a new permission, "Agency manager". Admins count too. A manager keeps doing their own project work, shown apart from the team. | No new account type. The existing "delivery manager" permission also opens the support tools, so it should not be reused. |
| Manager's reach | Only agencies where they are the account manager. | The document says one manager cannot see another's team. |
| How is work lent? | One ticket at a time, to a named helper, on chosen days. The helper does not join the agency. | Keeps the one-employee-per-agency rule that billing, rush requests and monitoring rely on. |
| What fills the 6 hours? | Show assigned and worked side by side. | The note mentions both. Attendance alone is never counted as work. |
| Automatic assignment | None. The system suggests, the manager chooses. | Required by the document. |
| Judging managers | Several figures with context, no single score. | Required by the document. |

## 5. The numbers, defined once

For one employee on one day:

| Figure | Meaning |
|---|---|
| **Day** | 6 hours. 0 on a holiday, a Sunday or full-day leave; reduced for part-day leave. |
| **Booked** | Project hours scheduled for that date, plus hours lent to this person. |
| **Given** | The part of booked time that has a ticket, so the person knows what to do. |
| **Worked** | Time logged on that date. |
| **Free** | Day minus booked. Can be lent to another agency's work. |
| **Without a ticket** | Booked minus given. The manager should add tickets for the same agency. |

Free and "without a ticket" are different problems with different fixes, so the screens keep them apart.

Example from the voice note: Sara (agency A) is booked 3 hours, so 3 are free. Bilal (agency B) is full and agency B has another 3 hour ticket. The manager lends that ticket to Sara. Sara's day becomes 6, and Bilal's project is freed of those 3 hours.

## 6. Screens

**Manager: "My day"** (`/manager`)

- Date picker, today by default.
- Totals: hours available, booked, free, without a ticket, worked.
- One row per person: name, agency, a 6 hour bar, given, worked, free, and a label (Full, Has room, No tickets, On leave).
- Open a row: that day's tickets, running timer, blocked and overdue tickets.
- Actions: add a ticket for this agency; lend a ticket from another of my agencies.
- "Needs you": people with free hours, tickets that do not fit, tickets in review, blocked tickets.

**Admin: "Managers"** (`/admin/managers`)

- One row per manager: agencies, employees, hours available, booked, worked, free, and how many people have a short day.
- Open a manager: the same rows the manager sees.
- A separate line for agencies with no manager, with a button to set one.
- Week view: each person by day, so short days that repeat are visible.

**Employee:** the day list also shows lent tickets, marked with the agency name and who lent them. The employee gets a notification.

## 7. Rules for lending

- Only between agencies of the same manager. Anything wider is done by the admin.
- Only a ticket that has not been started, moved whole in the first version.
- The helper needs enough free hours on the chosen days; leave and holidays count.
- A manager may book a helper for today after 12:00, with a short reason.
- The helper sees that ticket and what is needed to do it, not the agency's other tickets, people or billing.
- The helper can log time, comment, attach files and send the ticket to review. The review steps stay as they are.
- Taking it back returns the ticket to the original project if it still fits; otherwise the manager is told why.
- Every lend and take-back is recorded: who, when, hours before and after, reason.
- The helper's time and snapshots on the lent ticket must never appear to the helper's own agency. Add a test for this.
- The borrowing agency does not see the helper's snapshots or browsing in the first version.

## 8. Data and API

New:

- `staff_capabilities`: add `agency_manager`.
- Account manager choice: also accept staff who hold `agency_manager`.
- Table `ticket_loans`: ticket, helper, date, hours, lent by, reason, ended at.
- `GET /manager/day`, `GET /manager/week`, `GET /manager/helpers?ticket=` (who has room).
- `POST /manager/tickets/{ticket}/loan`, `DELETE /manager/loans/{loan}`.
- `GET /admin/managers/day`, `GET /admin/managers/{id}/day`.

Changed:

- One service works out Day, Booked, Given, Worked and Free, and every screen uses it.
- `WorkItemScheduler`: count loans as booked; skip leave and holidays.
- `TicketPlanner`: leave lent tickets out of the original project's day plan.
- `TicketAccess` and time logging: let the helper act on the lent ticket only.
- Past days must keep their hours after a project is completed (today's availability query leaves completed work out).

## 9. Build order

| Phase | What | Size | Done when |
|---|---|---|---|
| 1. Foundations | Manager permission, choose managers for agencies, leave and holidays reduce free hours | Small | A manager owns agencies; a person on leave shows 0 free |
| 2. See the day | The numbers service, manager "My day", admin "Managers", week view. Read only | Medium | The admin can answer "did every manager fill 6 hours?" |
| 3. Fill the day | Manager adds and orders tickets for their own agencies | Medium | "Without a ticket" can be cleared from the manager screen |
| 4. Lend hours | `ticket_loans`, helper access, notifications, history, privacy tests | Large | The voice note example works end to end |
| 5. Follow up | Midday and end-of-day reminders to managers, weekly report, manager figures (on time, overdue, rework, balance) | Medium | Short days are noticed without anyone checking by hand |

Phases 1 and 2 give most of what the voice note asks to see. Ship them first and use them for a week before building lending.

Existing projects keep their current admin timeline review. Letting managers confirm dates themselves is a later choice.

## 10. From the document, not in this plan

Separate department manager, account manager and team lead roles; skill matching; planning for a possible new client; client profitability; AI suggestions; selling the platform to other agencies as separate tenants. Revisit after phase 5.

The document also says not to use covert screenshots or hidden monitoring. Check that the snapshot notice and consent say plainly what is recorded.

## 11. Answers from the owner (2026-12-05)

1. Managers are employees. They do their own project work as well, like any team lead in a company. A manager is never counted inside their own team; their day is shown separately to them and to the admin.
2. Everyone's day is 6 hours.
3. A manager may see salaries. Built as: monthly salary only, only for the people in the manager's own agencies, shown on request, every look recorded in the audit log (`viewed_team_salary`). No bank, identity or other record details.

## 12. Helping another agency (owner asked for the best option; applies from phase 4)

- **Own work first.** Only free, unbooked hours can be lent. If agency A books its employee again, that booking wins and the manager is told the loan must move.
- **Charging.** The hours belong to agency B's project and come out of B's project hours. Agency A is charged nothing and loses nothing.
- **What B sees.** The helper's name on that ticket and its comments, marked as support from Digikon. No snapshots, browsing or activity of the helper.
- **What A sees.** Nothing about agency B. A's own view of its employee stays limited to A's work.

## 13. What was built (phases 1 and 2)

- Permission `agency_manager`; employees who hold it can be chosen as an agency's account manager.
- Company holidays and approved leave now take hours away in the project scheduler, the queue planner and the admin day planner. Agencies see only "unavailable", never why. Days already saved before a leave approval stay until someone changes them, and show as "Booked past their day" (as does a day pushed over by a lent ticket).
- `App\Services\Manager\ManagerDay`; `GET /manager/day|week|salaries`, `GET /admin/managers/day`, `GET /admin/managers/{id}/day|week`.
- Screens `/manager` (employee menu "Managed team") and `/admin/managers`. Read only.
- Not built yet: notifications and lending tickets.

## 14. What was built (phase 3)

- A manager adds tickets to the open projects of their own agencies and moves them up or down, from "Add or order tickets" on a person's row. `GET /manager/projects?employee=`, `POST /manager/projects/{project}/tickets`, `PATCH /manager/projects/{project}/tickets/reorder`.
- The tickets are planned and reviewed like an agency's own: they stay inside the project's hours, and the admin confirms them before work starts. A manager cannot reopen a completed project or add project hours.
- A new ticket takes the earliest booked time without a ticket. If earlier days were never covered, those fill first, so the form says how many hours reach the chosen day.
- "Needs you" on the day view: booked beyond the day, blocked, overdue, booked without a ticket, free, in review.
- The agency sees a manager as "{agency} Support": on the ticket, its history, the timeline, ticket day changes and the review notice. The admin sees the name.

## 15. What was built (phase 4)

- In "Add or order tickets", an unstarted ticket has "Lend to someone free". The manager picks a start day, a person from their own team (the list shows who has room in the next 14 days, and on which days) and a reason. "Take back" returns it while nothing has been started or timed. `GET /manager/tickets/{ticket}/helpers`, `POST /manager/tickets/{ticket}/loan`, `DELETE /manager/loans/{loan}`.
- The ticket stays in its project. The days it needs move, inside the project's hours, from the project's employee to the helper (`work_item_allocations.is_lent`, `tickets.helper_id`, table `ticket_loans`). Project totals, plan hours and reports add up as before; the helper's day counts those hours as booked.
- The helper starts, times, comments on, delivers and sends the ticket for review. To do that they also see the project brief shown on the ticket page, but no other ticket and no project page. The project's employee can still read and comment.
- While a ticket is lent its hours cannot be edited and no extra hours can be asked for. Cancelling it, or deactivating the helper, returns its hours to the project's employee.
- The borrowing agency sees the helper as "Name ({agency} Support)". Tests cover that neither agency sees the helper's browsing or snapshots from the lent ticket.
- Both people get a notification with the manager's name and the reason.
- Own work first (section 12): while nobody has started the lent ticket, the helper's own agency can book those hours, and sees them as free. Within five minutes the manager is told the loan needs moving, and the ticket shows it; "Lend to someone else" moves it in one step, or "Take back" returns it. Once started, the hours are held like any other booking. Nothing moves by itself.
- Needs `php artisan migrate` (`2027_01_26_100000_create_ticket_loans`).

## 16. What was built (phase 5)

- `php artisan manager:remind midday|end|week`, run by the scheduler at 12:30, 17:30 and Mondays 09:15 in the app timezone (`config/manager.php`, `MANAGER_MIDDAY_AT`, `MANAGER_END_OF_DAY_AT`, `MANAGER_WEEKLY_AT`). Sundays and company holidays send nothing, and neither does a day with nothing to say.
- Midday: who still has free hours, hours without a ticket, or bookings while away. End of day: the same, who logged no time, and hours worked of hours booked.
- Monday: each manager gets last week's figures; administrators get one line per manager.
- The notices use the "Work reminders" notification setting, so a manager can add email or turn them off.
- The week view shows "How the week went": short days, worked of booked, due tickets on time, overdue now, work sent back in review, tickets lent, and the most and least booked person. No overall score. The admin's "Managers" page has a week view with every manager side by side (`GET /admin/managers/week`).
- Hours and people are those the manager has now. Days before someone joined their agency are shown as "Not in the team yet" and are not counted as short, unless something was booked on them.
- Needs the server's scheduler to be running, like the other reminders.

