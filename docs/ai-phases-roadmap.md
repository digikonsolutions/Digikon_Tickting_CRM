# AI roadmap: every phase in one place

Written 2026-12-02. Covers the agency AI layer, the 24/7 support chain, the admin bot, making AI more attractive, and
AI-assisted employee performance reviews. Details and reasons are in [ai-layer-plan.md](ai-layer-plan.md) and
[ai-247-and-performance-plan.md](ai-247-and-performance-plan.md). This file is the single list of phases.

**Wave 1 status (2026-12-02): done.**
- **1.13** real run on 10 made-up client conversations, about US$0.002 in all: 9 of 10 pass the rules check on the first run; after tightening the instructions about timing words, 9 of 10 again (the one left is a mild Roman Urdu "jaldi" about how fast the check will be, which is not a promise). No price, date or fix was promised; the injection attempt was refused. Read the replies yourself in `backend/storage/app/ai-reply-samples.md`.
- **2.1** "Ask support about this" and the handover state: built and tested.
- **2.2** the guided support form already existed; the "may already be reported" check is now matched on subject and description together, in the owner's own view only.
- **4.1** "time saved" in the owner's results card, with its assumptions shown: built and tested.

**Wave 2 status (2026-12-02): built and tested with the fake AI.**
- **2.3** critical tickets nobody takes or answers: the backup on call is told after 15 real minutes, everyone after 30 (settings in `config/support.php`); the agency sees nothing of it.
- **2.4** on-call rota: admin page `/admin/on-call` (who is first, who is backup, shifts); with nobody on shift the managers are told, as before.
- **2.5** agencies see an honest one-line status on a support ticket (no promised time, nothing about the rota).
- **3.1** admins can type questions in Ask (rules only, never AI): on call, critical tickets nobody picked up, tickets near their time, tickets with no owner, agencies that need attention, plus the five existing ones.
- **4.2** paste a client's email and get ticket drafts to look at (off unless `AI_EMAIL_ENABLED=true`; no real run yet).

**Wave 3 status (2026-12-02): built and tested with the fake AI; no real run yet.**
- **Fix** paste-an-email now says what it left out (a "Not turned into tickets" list), so nothing is dropped silently.
- **3.2** support copilot on the staff ticket page: Summarise and Suggest a reply, public messages only, never internal notes (off unless `AI_COPILOT_ENABLED=true`).
- **3.3** pricing guide in the rush-quote form: the middle half of past prices per hour for the same kind of request, the share accepted, and what that comes to; the admin still sets the price.
- **3.4** admin page `/admin/agency-health`: agencies with reasons, serious first.
- **4.3** "Write the update for my client" on the project page, from ticket titles, statuses and hours only (off unless `AI_UPDATE_ENABLED=true`).
- **Not done:** 4.4 morning brief (needs your call on what the one-tap actions should be) and 5.1 performance scorecard (needs your decisions on weights, whether employees see it, and a legal or HR check first).

**Final wave status (2026-12-02): the rest of the roadmap, built with these decisions.** You asked me to decide; here is what I chose and why.

| Open item | Decision | Why |
|---|---|---|
| 5.1 Scorecard | **Built**, off unless `PERFORMANCE_REVIEWS_ENABLED=true`; weights and thresholds in `config/performance.php` | Scoring people is sensitive: it must be switched on deliberately |
| Who sets weights and tiers | **Management, in `config/performance.php`**; I set sensible defaults (reliability 25, delivery 25, quality 20, estimating 10, hours 10, ratings 10) | One visible place, with a policy version recorded on every advice |
| Do employees see it? | **Yes: the published review (your admin feedback) is theirs to read and reply to**, through the existing feedback screen. The raw scorecard is not shown to them | Transparency without handing out numbers that are only a starting point |
| Legal or HR check | **A precondition for switching it on**, not a build step. Also update the monitoring notice | I cannot do that for you |
| 5.2 AI draft | **Built**: numbers only go to the AI (no names, no agency text, no private notes); any item with a number that is not in the scorecard, or that mentions pay, is dropped; a person must review, save and publish | The AI writes about the numbers, never decides |
| 5.3 Bonus advice | **Built**: eligible, needs a look or not eligible, with reasons, from a written policy; amounts only from tiers you set (none by default); an administrator approves or declines; **no payroll line is created** | Advice, never a payment |
| 5.5 Calibration | **Built** into the list page: average, lowest, highest and confidence counts | To judge whether the weights treat people fairly |
| 4.4 Morning brief | **Built** as "Start here" on the Today card: the first three things waiting on you, one tap each | Uses what already exists, no AI, no cost |
| 4.5 Ask chips per page | **Built**: three questions that suit the page | Free (rules) |
| 4.6 AI uses in plans | **Built**: an administrator sets an agency's own number of AI uses a day (empty = the general limit) | Lets AI uses be a plan feature; the price list is yours |
| 3.5 Month-end helper | **Built** as an admin Ask answer: a checklist for last month | Counts only |
| 1.15 AI triage of desk messages | **Not built**: the suggested reply already answers well in Urdu and Spanish, and rules decide who is told | Revisit with real desk data |
| 1.16 Prompt caching | **Not built**: the prompts are small, and saving needs a measured run | Do not add complexity for a guess |
| 1.14 weights tuning, 1.17 auto-assign | **Not built**: no real decisions to learn from yet | Needs data first |
| 2.6 WhatsApp or SMS | **Not built**: needs a paid provider | You said no new paid services |

**How to read each phase:** *Uses AI* says whether real Claude is involved. *Real run* says whether a real API run is
wanted, which always needs your OK first and has a printed cost cap. *Size*: S = about a day, M = a few days, L = a week or more.

**Rules for every phase**
- Built and tested with the fake AI first. Nothing reaches the real API until you say so.
- Off by default behind its own switch; the owner's "AI helpers" switch also applies.
- White-label: agencies never see "admin", the platform, other agencies or the shared pool (the leak test must cover each new screen and endpoint).
- AI never approves, assigns, pays, deletes or sends to a client by itself. A person presses the button.
- Passwords and keys are never sent. Private notes and salary figures are not sent unless a feature says so.
- Each phase ends with: backend tests, frontend tests, lint, build, and a commit.

---

## Track 1. Agency AI layer

| Phase | What | Status |
|---|---|---|
| 1.1 | Agency's own usual hours from finished tickets | **Done** |
| 1.2 | Look-ahead in Today (projects that may miss their date) | **Done** |
| 1.3 | "May already be asked" warning | **Done** |
| 1.4 | Owner's results card (suggestions taken, drafts kept) | **Done** |
| 1.5 | Fair share of the AI allowance (per client, owner reserve) | **Done** |
| 1.6 | Trim smart-fill input | **Done** |
| 1.7 | Assistant and AI helpers in the white-label leak test | **Done** |
| 1.8 | Owner's AI helpers switch and what is sent | **Done** |
| 1.9 | Suggested reply on the away desk (button, draft only) | **Done** (on locally; no real run yet) |
| 1.10 | Weekly digest and split-ticket nudge | **Done** |
| 1.11 | Rules bot improved, saved sentence set, change requests refused without AI | **Done** |
| 1.12 | Full project cannot be picked on the ticket form | **Done** |
| **1.13** | **Real-run check of the finished features** | Open |
| 1.14 | Tune the suggestion weights from real decisions | Blocked (needs about 30 decisions per agency) |
| 1.15 | AI triage of away-desk messages in any language | Open, only if clients write in Urdu or Roman Urdu |
| 1.16 | Prompt caching | Open, only if a measured run shows it saves cost |
| 1.17 | Automatic assignment, off by default, with undo | Blocked until 1.14 shows the first suggestion is right about 80% of the time |

**1.13 Real-run check** (S). One approved run on made-up data: suggested reply (about 10 sentences), the new chat sentences,
smart fill. *Uses AI:* yes. *Real run:* yes, under about US$0.02. *Done when:* a short report says what passed, and what failed is fixed or listed.

**1.15 Away-desk triage** (M). If rules do not understand a client message, one cheap call sorts it (urgent, complaint,
request, question) in the client's language. Rules still decide who is told. *Uses AI:* yes, only on "no rule matched".

---

## Track 2. The 24/7 chain: client, then owner, then our team

| Phase | What | Uses AI | Size |
|---|---|---|---|
| 2.1 | **"Ask support about this"** on a client conversation, plus one handover state (bot answered, waiting for owner, waiting for support, answered) | no | M |
| 2.2 | **Support intake bot for owners**: guided questions by problem type (page, account, since when, urgency), duplicate check, then a ready support ticket | no (AI draft later) | M |
| 2.3 | **Escalation timers by priority**: urgent and unacknowledged in 15 minutes goes to the next person on call; the agency only sees "Support" | no | M |
| 2.4 | **On-call rota** for our team (who is first, next, hours) and in-app plus email alerts | no | M |
| 2.5 | **Honest status text** to clients and owners at every step ("your agency has asked for help; no answer yet"), no promised times | no | S |
| 2.6 | Optional **WhatsApp or SMS** alerts | no | M, needs a paid provider |

**2.1 details.** The ticket is built from the conversation: summary, the client's question, what the bot already answered,
urgency. Secrets are removed. The owner checks it and presses Send. The client never sees our team.
**Done when:** a test follows one message from the client desk to a support ticket and back to an answer, and the leak test passes.

**Depends on:** 2.3 needs 2.1; 2.4 and 2.3 can be built together.

---

## Track 3. The admin bot

| Phase | What | Uses AI | Size |
|---|---|---|---|
| 3.1 | **Typed Ask for admins** (rules first), whole platform, read only: at-risk agencies, who is on call, tickets near their time limit, unassigned employees, what waits for me | no (button for AI later) | M |
| 3.2 | **Support copilot**: summarise a long ticket thread, suggest a reply in the "Support" voice, flag duplicates | yes, one press | M |
| 3.3 | **Rush-request quote helper**: suggests a price band from past quotes and size; the admin sets the price | no (rules from history) | S |
| 3.4 | **Agency health list**: contract ending, hours nearly used, unanswered requests, many overdue projects, falling activity, each with its reason | no | M |
| 3.5 | **Month-end helper**: attendance exceptions, unapproved corrections, unissued invoices, as a checklist | no | S |

**Guardrails:** read-only or suggest-only; every used AI suggestion is logged (who, when, what); private notes and salary figures are not sent.
**Depends on:** 3.2 is much better after 2.1 and 2.2 exist (richer tickets to summarise).

---

## Track 4. Making AI more attractive for agencies

| Phase | What | Uses AI | Size |
|---|---|---|---|
| 4.1 | **Value card**: "this month AI drafted 14 tickets (11 used), suggested 9 replies (6 sent), about 3.5 hours saved", with its assumptions shown | no | S |
| 4.2 | **Paste an email, get the work**: a client's email becomes a filled ticket (or several) to check | yes, one press | M |
| 4.3 | **"Write the update for my client"**: a client-friendly status from a project's real progress; the owner reviews and sends | yes, one press | M |
| 4.4 | **Morning brief with one-tap actions** (open, suggest a reply) | no | M |
| 4.5 | **Ask buttons on each page** with three questions that page can answer | no | S |
| 4.6 | **AI uses included in contract plans**, with an add-on pack | no | M |

**Suggested order:** 4.1, then 4.2, then 4.3.

---

## Track 5. Employee performance, AI feedback and bonus advice

Rule: numbers are computed by rules, AI only writes about them, a person decides.

| Phase | What | Uses AI | Size |
|---|---|---|---|
| 5.1 | **Scorecard, no AI**: reliability, delivery, quality, estimating, activity (only what the monitoring notice covers), client feedback; each with data counts and a confidence label; "not enough data" instead of a shaky number; admin page | no | L |
| 5.2 | **AI draft and review screen**: one call per employee per month writes strengths, concerns, suggestions and review questions, each tied to a number; a person edits, accepts or rejects each point; then the admin adds company feedback (existing) and publishes | yes, monthly | L |
| 5.3 | **Bonus policy and approval**: written policy in config, label Eligible, Needs a look or Not eligible with reasons, amount only from your fixed tiers, an admin approves, then a bonus line for payroll with an audit trail | no (AI may only explain) | L |
| 5.4 | **Employee view and dispute**: the employee sees their scorecard and reasons and can reply or dispute | no | M |
| 5.5 | **Calibration** after about three months of real data: adjust weights, check for unfair patterns | no | M |

**Before 5.1:** decide who sets the weights and tiers, whether employees see their own scorecard, and do a legal or HR check
and update the monitoring notice. Approved leave, medical leave, holidays and new joiners are excluded from scoring.
**Data to add:** `employee_performance_periods`, `employee_review_drafts`, `bonus_recommendations` (sketch in the other plan).
**Done when (5.1):** the scorecard for a few real employees matches what you would expect, or the differences are understood.

---

## Suggested order (waves)

| Wave | Phases | Why now |
|---|---|---|
| **1** | 1.13, 2.1, 2.2, 4.1 | proves the new AI work, then connects owner and our team, and shows value |
| **2** | 2.3, 2.4, 2.5, 3.1, 4.2 | makes the chain truly 24/7 and gives admins their own bot |
| **3** | 3.2, 3.3, 3.4, 4.3, 4.4, 5.1 | support copilot and the first scorecard on real data |
| **4** | 5.2, 5.3, 3.5, 4.5, 4.6 | AI feedback, bonus advice, plans |
| **5** | 5.4, 5.5, 1.14, 1.15, 1.16, 1.17, 2.6 | after real data exists |

## Cost note

Everything marked "yes" for AI is one small call per press or per person per month, roughly US$0.0003 to US$0.002 each at today's
model prices. The limits are the daily call counts and the US$ budget in `config/ai.php`, not the price of one call.

## Decisions needed

1. Start Wave 1? (1.13 needs your OK for one small real run.)
2. Admin bot: read-only and suggest-only at first? (recommended)
3. On-call alerts: in-app and email only, or add WhatsApp or SMS (paid)?
4. Performance: who sets the weights and bonus tiers, and can employees see their own scorecard?
5. Is a legal or HR check done before phase 5.1?
