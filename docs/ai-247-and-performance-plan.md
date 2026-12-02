# 24/7 support chain, an admin bot, and AI-assisted employee performance reviews

A proposal, written after reading what already exists. **Nothing here is built or approved.** No real AI call was made.

## 0. What already exists that this builds on

| Part | State today |
|---|---|
| Client → owner: the **away desk** (rules; owner's away hours; urgent alert) and the owner's **suggested reply** (AI, one press) | built |
| Owner → our team: **support tickets and requests** (SLA clocks, assignment suggestions, "critical incident goes straight to a manager", support hours) | built |
| **Admin bot**: five preset questions only. No typed chat, no AI | built, small |
| **Employee feedback**: agency owners rate employees; admins can add *company* feedback (month, goals, shared or private); the employee can reply | built; the table already says scores and tags are kept structured "so they can be analysed later" |
| Signals for performance: **attendance** (late, absent, leave, corrections), **time entries**, **ticket reviews** (approved vs changes requested), ticket due dates, estimates vs hours logged, activity events, utilisation reports | built, not combined into a score |
| **Salary and invoices** module | built (a bonus line is not yet a concept) |

## 1. The 24/7 chain (client → agency owner → our team)

**Principle.** Three desks, one chain. Each desk has a bot that answers what plain rules and the person's own data can answer,
collects the details a human needs, and then hands over with a short summary. Nobody is left waiting without knowing what
happens next. A client never sees our team: they only ever see their agency; the agency only ever sees "Support".

```
Client ──► Desk bot ──► Agency owner ──► Support bot ──► Our team (on call)
 (asks)   (answers or    (replies,        (answers or      (replies, fixes,
           takes message) or escalates)   takes ticket)    decides)
```

**How the two connect (the new part).**
1. **"Ask support about this"** button on a client's desk conversation. It builds a support ticket for the owner to check:
   a short summary, what the client asked, what the bot already answered, and the urgency. The client's name and wording stay
   inside the agency's ticket; passwords and keys are removed. The owner presses Send.
2. **One handover state** on every conversation and ticket: *bot answered → waiting for owner → waiting for support → answered*.
   The client's desk then says honestly where it stands ("your agency has asked for help; no answer yet"), with no promised time.
3. **Timers that escalate by priority**, not by mood. Urgent and nobody acknowledged in 15 minutes → the next person on call.
   These reuse the existing SLA clocks. The wording to the agency stays "Support".
4. **On-call rota** for our team (who is first, who is next, hours). Alerts today are in-app and email. WhatsApp or SMS would
   need a paid provider: not included unless you decide so.

**What the AI handles at each desk, and what stays human**

| Desk | The bot handles (no AI unless noted) | AI helps (one press or one call) | Always a person |
|---|---|---|---|
| Client | status of their own work, how-to, taking a message, marking urgent | understand free wording, any language | decisions, prices, dates, fixes |
| Owner | the Ask panel, guided creation, support-ticket intake with the right questions | draft the ticket from a sentence, suggest a reply to a client | approving work, spending, replying |
| Our team | routing, priority, duplicates, "who should take this", SLA warnings | summarise a long thread, suggest a reply in the agency's voice, suggest a quote band | answering, approving, deciding |

## 2. Making AI more attractive for agencies

Reactive AI ("press a button") is used rarely. These make it part of the day. Most are cheap or free to run.

1. **A morning brief with one-tap actions**: "3 things need you: reply to Carl (urgent), approve ticket NW-12, 2 hours short on the Dentist site" with Open and Suggest a reply buttons.
2. **Paste an email, get the work**: paste a client's email or message and get a filled ticket (or several). The strongest "wow" for the least effort.
3. **"Write the update for my client"**: from a project's real progress, a short client-friendly status the owner reviews and sends. Weekly or monthly.
4. **Ask buttons where the question arises**: on each page, three suggested questions that page can answer. No typing needed.
5. **A value card**: "This month AI drafted 14 tickets (11 used), suggested 9 replies (6 sent). About 3.5 hours saved." The assumptions are shown, so it is believable, not marketing.
6. **Plans with AI included**: an AI-uses allowance per contract plan, with an add-on pack. This is also how credits are paid for.
7. **Trust by design**: always show what will be sent, always review before anything goes out, one-click undo for anything created.

Suggested first three: **2, 3 and 5**.

## 3. The admin bot

**Today:** five preset questions, no chat. **Proposed**, in this order, each read-only or suggest-only first:

1. **Typed Ask for admins** (rules first, AI only on a button), over the whole platform: "which agencies are at risk?", "who is on call?", "which tickets are about to breach their time?", "which employees are unassigned?", "what is waiting for me?".
2. **Support copilot**: summarise a ticket thread, suggest a reply (in the "Support" voice), suggest the owner of a ticket (exists as rules), flag duplicates.
3. **Rush-request quote helper**: suggests a price band from past quotes and the work's size. The admin sets the price.
4. **Agency health**: a plain list of agencies with signals (contract ending, hours nearly used, unanswered requests, many overdue projects, falling activity), with the reason for each.
5. **Month-end helper**: attendance exceptions, unapproved corrections, unpaid or unissued invoices, as a checklist.

**Guardrails for all of it:** it cannot approve, assign, pay, delete or send to an agency by itself; every AI suggestion that is used is logged (who, when, what); private notes and salary figures are never sent to the AI unless a feature needs them and says so.

## 4. Employee performance: score, AI feedback, human review, bonus advice

**The rule that keeps it fair: numbers are computed by rules; AI only writes about them; a human decides.**

### 4.1 The score (rules, transparent)

| Part | From | Notes |
|---|---|---|
| Reliability | attendance: on time, absences, corrections | approved leave and holidays are never counted against anyone |
| Delivery | tickets and projects finished by their date | counts only work due in the period |
| Quality | first-time approval vs "changes requested" in ticket reviews | rework rate |
| Estimating | hours estimated vs hours logged | rewards honest estimates, not speed |
| Activity | hours worked vs hours expected | **only the activity the monitoring notice already tells employees about**; never screenshots, browser history or messages |
| Client feedback | agency ratings and "would work again" | private notes are excluded |

Each part shows a 0–100 figure, **how many data points it rests on**, and a **confidence** label. With too little data the score says
"not enough data" rather than a number. Weights live in a config file that management sets. Trend over the last three months is shown.

### 4.2 The AI's job (one call per employee per month, under a cent)

Input: the numbers and trend, plus short agency feedback excerpts with private notes and names removed.
Output (checked against a fixed shape): *strengths, concerns, suggestions, questions for the review conversation*, each pointing to the number it comes from.
The AI never produces the score, never recommends pay, and every figure in its text is checked against the input before it is shown.

### 4.3 The review flow

```
Month ends → scorecard computed → AI draft (marked "AI draft") → reviewer edits, accepts or rejects each point
   → admin adds company feedback (existing: month, goals, shared or private) → published to the employee
   → employee can reply (existing) → bonus advice is a separate, later step
```

### 4.4 Bonus advice

- A **written bonus policy** in config (for example: score at or above X for two months in a row, no unexcused absences, enough data). The system labels each employee **Eligible / Needs a look / Not eligible** and lists the reasons it used.
- A suggested amount comes only from the policy's fixed tiers (set by you); no AI-invented figures.
- An admin approves or declines. Only an approval creates a bonus line for payroll, with an audit trail (who, when, which policy version).
- The AI may *explain* the label in plain words. It does not decide it.

### 4.5 Fairness, privacy and risk (needs your decision before building)

- Exclude approved leave, medical leave, holidays and the first weeks of a new joiner. Compare like with like (ticket size) where possible.
- Show the employee their own scorecard, reasons and a way to reply or dispute. No automatic consequence from any score.
- Never send salary, health or leave *reasons*, or protected personal details, to the AI.
- Update the monitoring notice and check local labour and data-protection rules before the first real use: scoring people is more sensitive than anything built so far.

### 4.6 Data to add (sketch)

`employee_performance_periods` (employee, month, parts, score, confidence, data counts) ·
`employee_review_drafts` (month, AI draft, edited text, status, reviewer, published time) ·
`bonus_recommendations` (month, policy version, label, reasons, suggested amount in minor units, decision, decided by).
The published admin feedback reuses the existing company feedback.

### 4.7 Phases

1. **Scorecard only (no AI):** the computed parts, confidence, an admin page. You can judge whether the numbers are sensible.
2. **AI draft and review screen** (fake writer first, then one approved real run on made-up data).
3. **Bonus policy and approval**, then the payroll line.
4. **Employee view and dispute.**
5. **Calibration** after about three months of real data.

## 5. Suggested order and decisions

**Order:** (a) "Ask support about this" and the handover state, (b) admin typed Ask and support copilot, (c) the first three attractiveness items, (d) the performance scorecard (phase 1), (e) the rest.

**Decisions needed from you**
1. Is the admin bot read-only and suggest-only at first? (I recommend yes.)
2. On-call alerts: in-app and email only, or add WhatsApp or SMS (paid provider)?
3. Performance: who sets the weights and the bonus tiers, and can employees see their own scorecard?
4. Is a legal or HR check done before the first real performance run?

## 6. Limits of this proposal

- Written from reading the code; none of it is tested. The performance parts depend on how clean your attendance and time data really is, which only a phase-1 scorecard on real data can show.
- AI cost is small (a monthly call per employee, a few calls per day per desk), but credits are still limited; every real run needs your OK.
