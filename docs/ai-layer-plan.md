# Agency AI layer: how it works today and how to make it smarter

Written 2026-12-02 after reading the code. **No real Claude call was made** while writing this (the only database reads
were local usage counts). Nothing in the plan runs against the real API until you approve that step.

## 1. What exists now

Rules come first. AI is a second layer that is allowed to *read and fill in*, never to *change*.

| Part | Where | Uses AI? |
|---|---|---|
| Who should take this ticket (project and employee scoring) | `TicketSuggestions`, `config/ticket_suggestions.php` | No |
| Who on staff should take a support ticket | `Support/AssigneeSuggestions` | No |
| Score keeping (suggestion taken, draft changed) | `SuggestionOutcomes`, `php artisan suggestions:report` | No |
| Today box / daily summary for owner and client | `DailySummary` | No |
| Ask panel: preset questions, ticket lookup, how-to | `Assistant/*`, `Chat` | No |
| Away desk (client messages while the owner is away) | `AwayDesk/*` | No |
| Ticket draft helper ("help me fill this") | `Ai/TicketDrafts` + `ClaudeTicketWriter` | One call per press, saved for 30 days |
| "Ask Claude to understand this" | `Ai/ClaudeQuestionMatcher` | One call per press |
| AI chat and smart fill | `Ai/Conversation`, `ConversationTools`, `FormFill` | One use per typed message, up to 3 requests |

Safety already in place (good, keep it):

- Switches stack: `AI_ENABLED`, `AI_DRIVER`, `AI_AGENCY_IDS`, `AI_CHAT_ENABLED`. Off by default.
- `AiBudget::reserve` writes the highest likely cost *before* the call, under a lock, so two people cannot both take the last
  place. Daily limit 50 for the install and 50 per agency, plus a dollar cap.
- Passwords and keys are scanned out of typed text, form values and history, and out of looked-up results.
- The model has four tools only: `look_up`, `find_ticket`, `how_to`, `fill_form`. None changes anything. The person
  checks the form and presses the button.
- Every tool runs as the signed-in person, so agency scoping is the same as the normal screens.
- Fake driver for tests (nothing is sent). A real run is only `php artisan ai:try-tickets --run`.
- Retries are off, answers are length-capped, errors fall back to the rules.

What real use shows so far (local database): 22 real calls, about **US$0.007** in total (20 test tickets, 1 draft on a
real account). A call costs roughly $0.0003 to $0.0013. So with the US$8 credit, **money is not the limit; the 50-a-day
call limit is.** The score table `suggestion_outcomes` has **0 rows** here, so the rules have not yet been judged on real use.

## 2. Gaps found (most useful first)

1. **The rules never learn.** Scoring weights are fixed numbers. Outcomes are recorded but nobody reads them yet, and
   there are no rows on this database. Automatic assignment must not come before this evidence.
2. **Hour estimates use one global table** (`ticket_suggestions.usual_hours`). The agency's own finished tickets (estimate
   vs hours really logged) are the best source and are not used. This is free to fix, with no AI.
3. **Nothing looks ahead.** The summary tells you what is late *now*. It does not say "this project will miss its date",
   "contract hours run out on 20 Dec" or "this client has been waiting 3 days" before it happens. The planner and time-log
   data to do this already exist.
4. **One shared allowance.** The agency's 50 calls a day are shared by the owner and every client. One client can use up the
   owner's AI for the day.
5. **Smart-fill input is not trimmed.** `TalkController` allows 30 form values of 10,000 characters each, and `Conversation`
   sends the whole JSON. The cost estimate covers it, so it is safe for the budget, but it is slow and wasteful. Cap each
   value (about 500 characters) before sending.
6. **No prompt caching.** The instructions and the four tool definitions are sent again on every request and every round.
   They are probably under the model's minimum cacheable size, so measure first; do not assume a saving.
7. **The away desk understands only English word lists** (`config/away_desk.php`). A client who writes in another language
   or in Roman Urdu is taken as a plain message. It also gives the owner no suggested reply.
8. **No duplicate warning.** When a ticket is typed, nobody checks whether an open ticket already says the same thing. A
   word-match rule can do this for free.
9. **No feedback or report on the chat.** There is no thumbs up/down, and nothing shows the owner (or you) calls, fallbacks
   to rules, and how often a filled form was sent unchanged. Drafts have this; chat does not.
10. **Consent is an environment setting.** `AI_AGENCY_IDS` is set by you in `.env`. There is no owner-visible switch or
    plain statement of what is sent to the AI company, and no per-agency off switch for the owner.
11. **Not covered by the white-label leak test.** Chat replies, filled forms and desk messages should be checked for words like
    ClientHub, admin and shared, the way the other agency endpoints are.
12. **Housekeeping:** the chat, away desk and related files are still uncommitted in the working tree. One bad command
    could lose a lot of work. The real-conversation score (13 of 20 first, then 20 of 20 after the fixes) is not stored as a
    repeatable test set.

## 3. The plan

Each step is small, can be turned off, and says whether it touches the real API.

### Phase A. Make the rules smarter (no AI, no cost, no real API)

| # | Step | Result |
|---|---|---|
| A1 | **Agency's own hours**: per agency and work type, median of (hours logged ÷ hours estimated) over finished tickets, shown as "Usually 3 h for this agency" beside the estimate. Falls back to the global table under 5 finished tickets | Better estimates; the draft helper gets better numbers for free |
| A2 | **Look-ahead in the Today box**: "may miss its date" (remaining hours vs scheduled hours before the due date), "contract hours run out around {date}" (month pace), "waiting on client for N days, nudge them" | Problems seen days earlier |
| A3 | **Possible duplicate** warning on the ticket and project forms (open tickets sharing most telling words) | Fewer double tickets |
| A4 | **Outcome report** for owners and for you: how often the first suggested project was taken, how often drafts were sent unchanged, which parts get edited | Evidence for tuning and for deciding on auto-assign |
| A5 | **Tune the weights** from A4 once there are about 30 decisions per agency (change numbers in config only) | Suggestions that match how this agency works |

### Phase B. Make the AI cheaper, safer and fairer (small code, tests use the fake driver)

| # | Step |
|---|---|
| B1 | Per-person daily cap inside the agency allowance, and a few calls kept back for the owner |
| B2 | Trim smart-fill form values and history before sending; drop empty fields |
| B3 | Prompt caching, only if a measured test shows the prompt is large enough (needs one approved real run) |
| B4 | Owner switch "AI helper on/off" for the agency, with a plain list of what is sent. `AI_AGENCY_IDS` stays as your master switch |
| B5 | Add the assistant, chat and desk endpoints to the leak test and the front-end copy guard |

### Phase C. New helpers that save the owner time (all review-first; fake driver in tests)

| # | Step | Uses real AI? |
|---|---|---|
| C1 | **Suggested reply** to a client message on the away desk. The owner reads, edits and sends; nothing goes out by itself | One call per press, Haiku |
| C2 | **Smarter desk intake**: rules stay first; if rules do not understand, one cheap classification call (urgent / complaint / request / question, any language). Rules still decide what is sent to whom | Only on "no rule matched" |
| C3 | **Plain-language weekly digest** for the owner, written from the A2 facts (the numbers come from the database; AI only words them). Off by default | One call a week per agency |
| C4 | **Ticket split / scope hint**: "this looks like 3 jobs" when a draft estimate is large | Part of the existing draft call |

### Phase D. Only after the evidence (not approved, shown for order)

- Trial period: the bot suggests, the owner decides, outcomes are recorded (A4). If the first choice is accepted around 80%
  or more over 30 or more decisions, offer **automatic assignment as an owner setting, off by default**, with undo.
- Chat actions that create things directly (still with a confirm step), other dashboards, outside channels.

### Phase E. Quality gate

- Keep the 20 + 6 made-up sentences and the 20 made-up tickets as a saved test set with expected answers.
- A real run is only done when you say so, with a cost cap printed first (about $0.01 per full set at current prices).
- Do not switch a feature on for more agencies until its test set passes and `suggestions:report` looks sane.

## 4. Order I suggest

1. **A1 and A2** (biggest gain, free, no real API).
2. **B1, B2, B5** (fixes the fairness, waste and leak-test gaps).
3. **A3 and A4**, then **B4**.
4. **C1** (suggested desk reply), then **C2**.
5. Wait for real decisions before A5 and Phase D.

## 5. Decisions I need from you

1. Start with A1 + A2 + B1 + B2 + B5? (No real API; I would use the fake driver and a test copy of the database.)
2. Should the owner get their own AI on/off switch (B4), or do you keep control only through `.env`?
3. Is a Roman Urdu / Urdu desk message something your clients really send? (It decides how much C2 matters.)
4. May I commit the finished-but-uncommitted chat and away desk work in separate commits before starting? It is not pushed.

## 6. Known limits

- This plan comes from reading the code. I did not run the test suite or try the chat, so I cannot say it all passes today.
- Real Claude results so far are on made-up data plus one real draft; the chat has not yet had your own real try.
- No payment, no auto-assign and no actions by the bot on its own are part of this plan before Phase D.
