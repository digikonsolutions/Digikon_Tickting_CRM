# Team management: reviewer, teams, skills, leave and scorecard

Added to Team tasks to cover the gaps against the PRD's team management sections.

| What | Where | Rules |
|---|---|---|
| Reviewer and acceptance criteria | Task panel and New task | A department lead or the admin names the reviewer (a department member or an admin, never an assignee). With a reviewer, only they or a lead mark the task done. Criteria are written by a lead or the task's creator. |
| Teams inside a department | Department > People | The department lead (the PRD's "department manager") or the admin makes teams. A team lead assigns their own people, reviews their work when no reviewer is named, and sees their load. |
| Needed skills and warnings | Task panel and New task | Warns about a skill missing from the employee profile, an over-planned week and days off. It never refuses. Planned work in other departments counts only if the person asking leads them. |
| Leave in capacity | People, Workload, Employees, person page, Home | Weekly hours less the share of working days in the next 7 days that are holidays or approved leave. |
| Manager scorecard | Analytics | Admin sees every department, a lead their own. Last 30 or 90 days. No single score. |

## Changed privacy rule

Before, only the administrator saw anything from attendance. Now department leads and team leads see **how many days** a person is off in the next 7 days (holidays included), never the kind of leave or the reason.

## Not covered

Skill proficiency levels in the warning, review stages beyond one reviewer, client sign-off, and the scorecard's client milestone, escalation and feedback measures.

## Going live

Three migrations (`2027_01_27` to `2027_01_29`). No new settings.
