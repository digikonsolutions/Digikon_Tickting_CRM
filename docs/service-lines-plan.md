# Plan: Web development, Meta ads, Google ads and other services

Status: Phases 1, 2 and 6 (without automatic figures from Meta or Google) are built and tested, not deployed. Phases 3 and 5 are not built; Phase 4 was replaced by Team tasks. Written 2 December 2026. Section 4 describes the app before Phase 1.

## 1. Goal

The app handles GoHighLevel (GHL) work today. It should also handle Web development, Meta ads, Google ads and later other services, done by the internal team.

## 2. Two ways of working

| | GHL | Web, Meta ads, Google ads, others |
|---|---|---|
| Who does it | A dedicated employee held by the agency | The shared internal team |
| How work arrives | Projects and tickets | Tickets first; projects for larger builds |
| Who assigns | Follows the project's employee | Admin or the team lead of that service |
| Hours | Monthly plan pool | Same monthly pool (default, see section 7) |

## 3. Team and roles

No new login role. Everyone on the internal team is an **Employee** (the owner or operations manager is **Admin**). A person is described by a department and one or more permissions.

| Person | Login role | Department | Permission |
|---|---|---|---|
| Owner or operations manager | Admin | any | everything |
| Team lead (Web, Ads) | Employee | their line | Triage + Delivery manager |
| Web developer | Employee | Web | Builder |
| Meta ads or Google ads specialist | Employee | Ads (new) | Builder |
| Designer or copywriter | Employee | Design or Other | Builder |
| Tester | Employee | QA | QA |
| Accounts | Employee | Other | Finance |
| GHL dedicated employee | Employee | GHL | Builder, assigned to the agency |

The "Team lead" and "Quality assurance" login roles in the code are not used: the admin create-user form does not offer them and they cannot open the staff ticket screens.

## 4. What exists and what is missing

| Area | Today |
|---|---|
| Permissions | Saved by the server (admin only). No screen found to set them. |
| Departments | GHL, Web, Software, Design, QA, Other. No Ads. |
| Services and their questions | One list, all GHL (`backend/config/service_catalog.php`). The forms are drawn from it. |
| Support ticket services | GoHighLevel, AI, n8n / API, Website / Funnel, Other. |
| Tickets without a project | Admin can assign them. Time can be logged by hand in the support console only. The timer refuses them. |
| Team leads | Only admins assign by default. The one dispatch switch is for everyone, not per service. |
| Several people on one project | Not possible: a project has one employee and its tickets follow that person. |
| Internal company work | Staff cannot create tickets, and every project needs an agency. |
| Plan hours | Time on projects and project tickets uses the monthly pool. Time written in the support console does not. |

## 5. Phases

Each phase is built, tested and committed on its own. Nothing is pushed or deployed without approval.

### Phase 1: Team setup and new services

1. Admin screen to give each employee permissions.
2. Add the **Ads** department.
3. Give every service a line: GHL, Web development, Meta ads, Google ads, Other. Existing records stay GHL.
4. Project and ticket forms ask for the line first, then show only its services and questions.
5. The detailed GHL brief appears only on GHL work.
6. Add the new lines to support tickets.
7. Add request-an-employee roles: Web developer, Meta ads specialist, Google ads specialist.

Starting questions (to be edited by you):

| Service | Questions |
|---|---|
| Web development: new website | Type of site, number of pages, platform (WordPress, Shopify, custom, not sure), content provided or needed, domain and hosting, reference sites |
| Web development: changes or fixes | Site address, what is wrong or wanted, platform |
| Meta ads | Goal (leads, sales, messages, awareness), platforms, monthly ad budget, target audience and location, creatives provided or needed, landing page |
| Google ads | Campaign type (search, display, video, shopping, not sure), goal, monthly ad budget, locations, keywords or products, landing page, conversion tracking in place |

Done when: an agency can order each new service, and an admin can set up a specialist without touching the database.

### Phase 2: Shared team tickets

1. The timer works on tickets that have no project.
2. Admin assigns a ticket to any suitable team member; suggestions prefer the matching department.
3. The assigned person sees it in their own list and can start, log and finish it.
4. Time counts toward the agency's monthly pool, and stops when the plan ends.
5. Queue filter by service line.

Done when: a Meta ads ticket can go from request to finished, with time recorded, without any project.

How plan hours are counted: on a ticket without a project, timer time and hand-written time use the pool when the service is Web development, Meta ads or Google ads (`team_services` in `backend/config/support.php`) and the ticket is not marked non-billable or complimentary. Other support tickets keep working as before and do not use the pool.

### Phase 3: Team leads per service

1. Admin marks which line a person leads.
2. A lead sees and assigns only that line's tickets.
3. Other employees still see only their own.

Done when: the Web lead cannot see or assign Ads tickets, and the reverse.

Skip this phase while one admin can assign everything.

### Phase 4: Internal company work

Replaced on 3 December 2026 by a separate Team tasks module: see `team-tasks-plan.md`. The points below are the earlier idea.

1. Staff create tickets with no agency, for Digikon's own work.
2. Internal time never touches a client's plan and never appears to agencies or clients.
3. First step is a check of every screen and report that expects an agency.

Until then: create an agency account for Digikon itself.

### Phase 5: Several people on one project

1. Each project ticket can have its own assignee (for example designer and developer).
2. Update access rules, timers, scheduling, capacity and notifications to match.

This is the largest and riskiest change, so it comes after the simpler ones work.

### Phase 6: Ads extras

1. Recurring monthly tasks (checks, optimisation, report).
2. Monthly results report per client, figures typed in first.
3. Ad spend recorded separately from plan hours.
4. Ad account access by invitation only. Passwords are never stored.
5. Later, if wanted: pull figures from Meta and Google automatically.

Built with these choices: the admin and Ads department employees work with every ad account; the agency owner adds accounts, says when the invitation is sent, and sees a month only once it is published; spend and budget live on the ad account and never touch plan hours; anything that looks like a password is refused; monthly tasks (checks, optimisation, report) are made once per account as repeating Team tasks. Set `ADS_ACCESS_EMAIL` to the address agencies should invite.

## 6. Rules for every phase

- Interface in English; the word is "Employee".
- Text an agency can read never mentions the platform's internals or other agencies.
- Existing GHL projects, tickets and plans keep working as they do now.
- Tested on the local database first.

## 7. Decisions to confirm

| Question | Default if you agree |
|---|---|
| Do all services use the same monthly hour pool? | Yes, one pool |
| Can an agency order Web or Ads work without holding a dedicated employee? | Yes, through tickets done by the team |
| Which services now? | Web development, Meta ads, Google ads. SEO, social media and design later |
| Do you serve clients who are not agencies? | Give each its own account, set up like an agency |
| Do you need team leads now? | Not yet; one admin assigns |
