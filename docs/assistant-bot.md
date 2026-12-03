# The assistant ("Ask" button): what it is

For agency owners and agency clients. Employees get a typed "Work assistant" that answers about their own tickets by
rules only (no AI, free, read-only). Other roles only get preset questions.

## Promise

- Always on, day and night. The people behind it are not: it says when they are away and keeps what you send.
- It creates nothing until you press the button on the summary.
- It has no rights of its own: it uses the same requests, checks and permissions as the normal screens.
- It works by rules. It uses AI only when you press **Ask Claude to understand this**, or, where the **AI chat** is
  switched on, for what you type.

## AI chat and smart fill (off by default)

Switch: `AI_CHAT_ENABLED=true` in `backend/.env`, on top of the other AI switches (`AI_ENABLED`, `AI_DRIVER`,
`AI_AGENCY_IDS`).

| Part | How it works |
|---|---|
| Smart fill | Pick what to create (or just say it), write one sentence, and the summary comes filled in. One request |
| Conversation | Free wording, follow-ups and changes ("make it urgent"). It looks up your own work through fixed functions |
| Free anyway | Greetings, a ticket ID alone, preset questions, picked options and "Ask me step by step" |
| When it cannot | Limit reached, budget used or an error: the rules answer and forms are asked step by step |

- Tools the model has: look up a preset question, find a ticket, read a how-to, fill a form. None changes anything.
- Sent to the AI company: what is typed, up to 8 earlier lines, the open form's answers, and the details looked up for a
  question (ticket titles, names, dates). Project and employee names are matched here, so smart fill does not send lists.
- Text that looks like a password or key is not sent. A looked-up result holding one is shown to the person only.
- One typed message is one use of the daily limit, with at most 3 requests behind it.

## AI conversation for our own staff (off by default)

Administrators and employees belong to no agency, so the agency switches do not reach them. They have their own:
`AI_STAFF_ENABLED=true` in `backend/.env`, on top of `AI_ENABLED`, `AI_DRIVER` and `AI_CHAT_ENABLED`.

- **Read-only.** Tools: look up one of the person's own preset questions, find a ticket, read a how-to. No form is ever
  filled and nothing is created or changed.
- **Scoped to the role.** An employee's model can only look up employee questions, and an employee's tickets only (the
  same checks as the screens). An administrator gets the administrator questions (platform figures, agencies, tickets).
  The model is told not to discuss other people's work, pay, performance or monitoring.
- **Limits.** One typed message is one use. Each person has a daily limit of their own (`AI_EMPLOYEE_DAILY_LIMIT`, 20,
  and `AI_ADMIN_DAILY_LIMIT`, 50). Everything also counts against the installation's daily limit and budget.
- **Free anyway.** Greetings, a ticket ID alone, a preset question typed word for word, and a request to change
  something (refused by the rules).
- **Sent to the AI company.** What is typed, up to 8 earlier lines, and the details looked up for it (the person's own
  tickets, or the platform figures for an administrator). Text that looks like a password or key is not sent.
- **When it cannot.** Limit reached, budget used or an error: the rules answer.

## What it does

| It can | Owner | Client | Uses AI |
|---|---|---|---|
| Answer questions about your work (today, overdue, blocked, projects, team, contract) | yes | own work only | no |
| Show a ticket by its ID | yes | own work only | no |
| Answer how-to questions (tickets, projects, support, hours, priorities, passwords) | yes | yes | no |
| Create a project ticket | yes | yes | no |
| Start a project request | yes | yes | no |
| Send a support ticket to the support team | yes | yes | no |
| Ask for more hours, an employee, a renewal or an upgrade | yes | no | no |
| Work out a message the rules did not understand (picks an answer or a flow) | yes | yes | one use per press |
| Show which client messages are waiting, and which projects may miss their date | yes | no | no |
| Refuse a request to change something ("delete the ticket") at once, without using the AI | yes | yes | no |
| Turn a pasted client email into ticket drafts to look at | yes | yes | one use per press, off unless `AI_EMAIL_ENABLED=true` |
| Suggest a reply to a client's away-desk message (a draft the owner reads, changes and sends) | yes | no | one use per press, off unless `AI_REPLY_ENABLED=true` |

The owner's own switch for all AI helpers is on the dashboard ("AI helpers"). Turning it off stops ticket drafts, chat,
smart fill and suggested replies for the owner and the clients of that agency. The weekly digest, the "may already be
asked" warning, the split hint and the usual-hours line use no AI and are not affected.

## What it never does

- Change, assign, approve or delete work.
- Decide prices, hours, dates or contracts.
- Show another agency's work, or (to a client) another client's.
- Keep or send text that looks like a password or key where it checks for one.

## Who answers when the assistant cannot

| Person | Goes to | When they are away |
|---|---|---|
| Client | Their agency, in **Messages** (the away desk) | The away desk takes the message and alerts for urgent ones |
| Agency owner | The support team, as a support ticket or a request | Saved; the assistant says when support is back. A critical incident goes straight to a manager |

## The saved chat test set

`backend/resources/chat-eval/cases.php` lists what people of each role type and what a good assistant does with it
(admin, employee, owner, client). Add a case whenever a message goes wrong; the thumbs-down rows in the admin chat log
(`/admin/assistant-log`) are the best source.

| Check | Cost | How |
|---|---|---|
| Rules: each message is routed to the right question, how-to, form or refusal | free, runs with the test suite | `php artisan test --filter=ChatEvalTest` |
| AI: the messages the rules do not settle go to Claude; each answer is checked (right tool, no create or change, own-role answers only, short, no secret) and written out to read | spends credit, capped | `php artisan ai:eval-chat --run --cap=0.20` (without `--run` it only runs the free rules half) |

The AI run uses made-up people inside a transaction that is rolled back, so no real data is sent. It counts against the
installation's daily call limit and the budget. The answers are saved to `backend/storage/app/ai-chat-eval.md`.

## Where to change it

| What | File |
|---|---|
| Flows offered, how-to answers, the "never does" words | `backend/config/assistant_bot.php` |
| Wording understood for questions | `backend/config/chatbot.php` |
| Away desk replies | `backend/config/away_desk.php` |
| Support hours | `backend/config/support.php` |
| The questions each flow asks | `frontend/src/features/assistant/flows.js` |
| AI switches, limits and budget | `backend/config/ai.php` and `backend/.env` |

## Not built

Actions by the assistant on its own, attachments in the chat, email or WhatsApp, voice.
