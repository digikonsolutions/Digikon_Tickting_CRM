# Team module: AI layer plan

Goal: wherever a person has to type in the Team area, they can instead say what they want in plain words, see what AI
is about to do, run it, and let AI repair whatever fails. It works like a workflow builder: **prompt → steps → run → fix**.

## 1. Rules that apply to every part

- **Nothing changes without a click.** AI only prepares steps. The person reads them, unticks any, and presses Run.
- **Same permissions as by hand.** Each step goes through the ordinary requests, so roles, validation, history and
  notifications apply. AI can never do more than the person could.
- **Little data sent.** Names, list names, task titles, status, dates, priority and estimates. Never emails,
  descriptions, comments, files or time logs. Text that looks like a password or key is refused.
- **Spending is capped.** The daily limit per person and the monthly budget already in place apply to every use.
- **No delete.** AI cannot delete, archive or change who is in a department.
- **Always works without AI.** Every form stays usable by hand.
- **One look.** Everything AI is marked with the same sparkle and violet highlight, so people know what it is.

## 2. Where AI appears

| Where people type today | AI help | Phase |
| --- | --- | --- |
| Creating and changing tasks, lists, reviews, comments, checklists | AI bar on every Team page | 1 |
| A step that fails (wrong person, bad date, missing list) | "Fix with AI" | 1 |
| Assign a task form (title, description, date, hours, priority, person) | "Fill with AI" from one sentence | 1 |
| Task details: description and checklist | "Write it for me" | 2 |
| Comments and "send back" reasons | "Draft a reply" | 2 |
| Employees, on their own tasks (progress note, blocked reason) | AI bar limited to their own work | 2 |
| New department: name, lists, steps, members | "Set up a department" from a description | 3 |
| Automation rules ("when a task is blocked, tell the lead") | Describe the rule, AI builds it, test it | 3 |
| Weekly report | "Summarise this week" for a lead | 4 |
| Overloaded people | "Balance the week": AI proposes moves, lead approves | 4 |

## 3. The workflow, as the person sees it

1. **Describe.** Type in the AI bar, or press an example.
2. **Review.** AI shows numbered, connected steps with the details of each. Questions appear when something is unclear.
3. **Run.** Steps run one by one; each shows Done or Failed with the reason.
4. **Fix.** One press sends the failed steps and their reasons back to AI, which prepares corrected steps to review.

## 4. Phases

- **Phase 1 (now):** AI bar on every Team page, step flow, Fix with AI, Fill with AI on Assign, newest tasks first.
- **Phase 2:** writing help inside a task; the assistant for employees.
- **Phase 3:** department set-up and automation rules from a description.
- **Phase 4:** weekly summary and workload balancing.

Each phase ships with tests that use the sample AI driver, so testing costs nothing.

## 5. Who sees it

Phase 1: the administrator and department leads, when AI is switched on (`AI_ENABLED`, `AI_STAFF_ENABLED`,
`AI_BOT_ENABLED`). Employees who lead nothing see no change until phase 2.
