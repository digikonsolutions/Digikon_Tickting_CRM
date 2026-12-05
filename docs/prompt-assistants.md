# Prompt assistants: new employee and department tasks

Both only prepare. The person checks and confirms, and the ordinary screens' endpoints do the writing.

## Switches
`AI_BOT_ENABLED=true` in `backend/.env`, on top of `AI_ENABLED`, `AI_DRIVER` and `AI_STAFF_ENABLED`. One press is one use of
the person's staff limit (admin 50 a day, employee 20) and counts against the installation's daily limit and budget.
With `AI_DRIVER=fake` (local only) nothing is sent and nothing is spent, but only fixed wordings are understood.

## Admin: Create employee (`/admin/employees/new`)
"Describe the new employee", then **Prepare the form**, **Use these details**, check the tabs, **Create employee**.

- Sent: the description, with email addresses and phone numbers replaced by placeholders.
- Refused before anything is sent: passwords or keys, CNIC, bank / IBAN, pay. Type those on the form.
- This is a check by patterns, so it can miss an unusual wording. The box tells the admin to leave such details out.
- Not filled: documents, address, education, experience, certifications, reporting-line team lead, pay and bank details.
- The reply is not stored in `ai_usages`.

## Department lead and admin: Team tasks
**Ask the assistant** on a department page (`/team/spaces/{id}`) or on `/team` (with a department choice).

- Can: create a list; create a task (people, dates, priority, estimate, description, checklist); change a task (title,
  add or take off people, dates, priority, estimate, status); approve or send back a review; comment; add checklist items.
- Cannot: delete, archive, move to another department, members and leads, sprints, goals, set up.
- Sent: the instruction, the department's name, list names, member names and up to 60 task titles with status, dates,
  priority, estimate and people. No emails, descriptions, comments, files or time.
- Steps run one by one after **Confirm**; each says Done or why not. There is no undo for a finished step.

## Code
`backend/app/Services/Ai/` (`PromptHelper`, `EmployeeAssistant`, `TeamAssistant`, `*PromptWriter`),
`frontend/src/features/admin/employee/EmployeeAssistant.jsx`, `frontend/src/features/team/components/TeamAssistant.jsx`.
Tests: `backend/tests/Feature/PromptAssistantTest.php` and the two `*ssistant.test.jsx` files.
