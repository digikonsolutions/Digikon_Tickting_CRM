# Employee self-service and thumb attendance: build plan

Date: 28 November 2026. Status: **built except the phone app.** E101, E501, E301, E302, E401, E402, E403, E601, E602 and
E603 are in the working copy, not committed and not deployed; E201-E206 (phone app) are set aside. Section 13 says how
the built version differs from this plan and what switches it on. E501 differs from section 6 in one way: instead of a
permission, the employee picks one administrator and only that person can read the report. It has no file attachments yet.
Sections 2 to 5 describe the system as it was before this work.
It mentions weaknesses in the current system, so share it only with the people who run it.

It builds on the [inspection report](attendance-audit-report.md) and the [production plan](attendance-production-plan.md).
If you approve the phone app, section 7 replaces the browser passkey milestone (M3, T301-T306) and the line "no native phone app".

## 1. Your requirements

| Requirement | Where |
|---|---|
| Attendance is marked by thumb from the phone, with our own app if useful | Section 7 |
| Browser use and attendance are compared, with notices and actions both ways | Section 8 |
| Employees can handle every need from their dashboard | Sections 3 and 4 |
| Employees can report to the admin privately; agencies and clients never see it | Section 6 |
| Employees see only work assigned to them and cannot assign it to others | Section 5 |
| Use free, open-source code where possible | Section 7.4 |

## 2. What an employee has today

Read from the code on `feat/profile-management`; not clicked through in the browser for this plan.

- **Menu:** Overview, Attendance, Week, Time, Tickets, Projects, Requests, Support queue, My feedback; plus profile and notifications.
- **Attendance:** check in and out, breaks, calendar, history, leave and balances, correction requests, own browsers.
- **Profile:** name, photo, password, notification choices.
- **Requests page:** only tickets waiting on someone. It is not a way to ask HR or an admin for anything.
- **Letters and documents:** admin screens only. Letter drafting is being built in the working folder (not committed).

## 3. "I am an employee. What do I need?"

| When | I need to | Today | Plan |
|---|---|---|---|
| Start of day | Check in with my thumb and see that it worked | Password and button only | Phone app |
| Start of day | See my tasks, shift, and anything I must answer | Tasks yes, the rest no | New Home |
| During work | Take breaks; say I am in a meeting or working outside the portal | Breaks only | Presence status |
| During work | See only my own tickets, ask for more hours or for help | Hours requests exist; shared queue is shown | Section 5 |
| Something went wrong | Correct a missed punch and follow the answer | Yes | Keep, show on Home |
| Something went wrong | Explain a flag before anything is decided | No | Explain and reply |
| Something went wrong | Report a broken laptop, internet, power or access problem | No | Request desk (IT) |
| Time off | Apply for leave, see balance, holidays, who is away | Leave and balance | Add holidays and team view |
| Time | Ask for shift change, work from home, overtime approval | No | Request desk |
| Money | See payslips; ask about salary; claim expenses or an advance | No | Pay and requests |
| Documents | Get my contract, appointment letter, experience or salary letter | No | My documents and requests |
| Personal data | Update address, emergency contact, bank details | No | Request with admin approval |
| Information | Read announcements and policies, and confirm I read them | No | Announcements |
| Growth | Read feedback, ask for a review, ask for training | Feedback only | Request desk |
| Problems with people | Tell the admin privately, even about a manager or client | No | Private report |
| Notices | Receive a notice, read the evidence, reply | No | Notices |
| Privacy | See what is tracked about me | One-time monitoring notice | "My data" page |
| Leaving | Resign, see handover and final documents | No | Request desk |

Some matters still need a conversation. The aim is that each one **starts** in the dashboard, has an owner, a status and a reply date.

## 4. New employee dashboard

| Menu | Contains |
|---|---|
| **Home** | Attendance and thumb status, today's tasks, things to answer (notices, flags, questions), my open requests, announcements |
| **My work** | My tickets, my support tickets, projects, week, time, waiting on others (today's "Requests" page) |
| **Attendance** | Today, calendar, history, leave, corrections, my phone |
| **Requests** | One "New request" button for everything below, with status and replies |
| **Pay and documents** | Payslips, contract and letters, policies |
| **Team** | Holidays, who is away, whom to contact |
| **Private report** | Section 6 |
| **Me** | Profile, emergency contact, feedback, notices, my data, notifications |

**Request types:** leave, attendance correction, shift change, work from home, overtime, IT or equipment, access, salary question, expense, advance, letter or certificate, personal-detail change, training, resignation, other.
Each request has: a form, one assigned admin, status (open, needs information, approved, refused, done), a conversation, files, and a reply target with reminders.

On a phone the app shows Home, Attendance, Requests and Notices.

## 5. Only my work, no assigning

**Found in the code today**

1. Every employee gets "Support queue" with All, Unassigned and Critical tabs. Selecting tickets shows "Assign to", even to people the server will refuse.
2. An employee without special rights sees tickets assigned to them **and** other tickets in their projects.
3. Any special right (triage, builder, QA, delivery manager, finance) opens the whole queue. Triage and delivery managers can assign tickets to anyone.
4. The support reports, workload and settings page addresses open for employees; the server limits the data.

**New rules (enforced by the server, not only hidden)**

| Rule | Detail |
|---|---|
| List | "My support tickets" shows only tickets where I am the owner, or the reviewer waiting to check it |
| No routing | No assign, reassign, bulk change, priority change, team change or convert |
| I can | Move my own ticket forward, reply, attach files, log time, ask for help |
| "Not mine" | A button sends it back to the admin with a reason |
| Dispatch | Assigning moves to the admin area. Special rights no longer open it for employees |
| Pages | Queue, reports, workload and settings become admin-only |

Project tickets already belong to the project's employee and stay in "My tickets".
**Before building:** list who holds special rights now, so no daily duty stops without a replacement.

## 6. Private report to the admin

- **Form:** category (harassment, manager or colleague, client behaviour, pay, workload, safety, other), description, files, and optionally "hide my name".
- **Who can read:** only admins given a new "private reports" permission, ideally one or two people. The employee picks the person, so a report can avoid the admin it is about.
- **Never visible to:** agency owners, agency clients, team leads or other employees. It does not appear in activity timelines, ticket history, search, the assistant, exports or email text.
- **Follow-up:** two-way messages and a status the employee can see. Alerts say only "There is a new private report".
- **Protection:** text and files stored encrypted; every opening is logged; browser history and work snapshots skip these pages.
- **Honest limit:** whoever controls the server or database could still reach the data. With "hide my name", screens hide the name but the system keeps the link so replies work. Say this on the form. A fully anonymous option (follow up with a secret code, no link kept) is a decision below.
- **Done when:** automated tests prove every other role is refused on every private-report address.

The same agency rule applies to attendance, presence flags, notices and employee requests.

## 7. Thumb attendance from the phone

### 7.1 One fact that shapes the design

A phone app **never receives the fingerprint**. Android and iPhone only confirm that the phone's owner passed the check and let the app use a secret key locked inside the phone. So no free code, in React Native or Python, can recognise each employee's finger on a normal phone. That needs an office scanner.

### 7.2 Options

| Option | For | Against |
|---|---|---|
| A. Web page with passkeys (current proposal) | Cheapest, no app store | PIN or face may pass; passkeys can sync to other devices |
| B. React Native app with passkeys | Own app, standard server checks | Same two weaknesses |
| **C. React Native app with a key locked to one phone (recommended)** | Can demand biometrics only; key stays on that phone; a newly added fingerprint can cancel it | More work; the app must be tested and updated |
| D. Python app (Kivy, BeeWare) | Python language | Needs custom native code for the phone's biometric lock. Not recommended |
| E. Office fingerprint scanner | Recognises each finger | Hardware cost; no use for remote staff |

Recommendation: **C**. The server stays Laravel. Python is not needed.
On iPhones with Face ID the check is the face; there is no thumb sensor.

### 7.3 How option C works

1. **Sign in once** in the app with the usual account (new app sign-in tokens, revocable).
2. **Enrol the phone:** the phone creates a key that only a biometric can unlock. The server stores the public half. An admin approves it. One active phone per person.
3. **Check in, out, break:** the server sends a one-time code (valid 2 minutes); the thumb unlocks the key; the phone signs the code; the server verifies it and stamps **its own time**.
4. **From the laptop:** pressing Check in in the browser creates a request; the phone shows "Confirm check-in from your laptop?"; the thumb confirms it. One record, not two.
5. **New fingerprint added, lost or new phone:** the old key stops, and the admin approves the new one.
6. **No smartphone, broken phone or no internet:** browser check-in marked "not verified", or a correction request.
7. **Prove it is our real app:** add the Android and Apple app-integrity checks. Without them a technical person could enrol a script that pretends to be a phone, so approval alone is not enough.

App screens: sign in, enrol, Home (check in, out, break), history, notices, requests.
No GPS, camera or face images are collected by us.

### 7.4 Free and open-source starting points

| Candidate | What it is | Use it? |
|---|---|---|
| [React Native](https://reactnative.dev) with [Expo](https://docs.expo.dev) | Free app framework | Yes, with our own few screens (a development build; the Expo Go preview app is not enough) |
| [expo-local-authentication](https://docs.expo.dev/versions/latest/sdk/local-authentication/) | Phone biometric prompt | Not alone: the server cannot verify its answer |
| [@sbaiahmed1/react-native-biometrics](https://github.com/sbaiahmed1/react-native-biometrics), [react-native-biometric](https://github.com/intellij-Shivam/react-native-biometric) | Successors to an older biometrics library | Trial first. Confirm licence, key signing, biometric-only, cancel-on-new-finger and recent updates; otherwise write a small native module |
| [react-native-passkey](https://github.com/f-23/react-native-passkey) | Passkeys in React Native | Only for option B |
| [Frappe HR](https://docs.frappe.io/hr/frappe-hr-mobile) | Full Python HR system with a phone web app | Good for ideas; adopting it means a second system. Licence to confirm |
| [Horilla](https://github.com/horilla/horilla-hr) | Django HR system (listed as LGPL) | Same; app and licence details unclear |

I did not find a ready open-source app that does thumb check-in against a server like ours and is worth cloning. Reuse libraries, not a whole product. No code was downloaded or tested for this plan.

**Costs:** the framework and libraries are free. Android can be installed from a file we share; publishing on Google Play has a one-time fee (about US$25). iPhone distribution needs Apple's developer programme (about US$99 a year). Check current prices. Hosting with HTTPS is required. Push notifications can use a free tier, with no personal details in the message.

## 8. Matching browser use with attendance

### 8.1 What the browser can honestly tell

Today the portal reports "active" about once a minute only while its tab is visible, and "idle" is judged from the mouse and keyboard **inside that page**. Someone working in GoHighLevel or another program looks away or idle. Signals can also be faked (report, B12).
So: extend the existing browser extension to send only "computer in use / idle" (no addresses), and treat every mismatch as a **question**, not proof.

### 8.2 Cases (times are defaults you can change)

| Case | First | If unresolved |
|---|---|---|
| Browser active, no check-in 15 minutes after shift start or after first activity | Banner and phone reminder: "Check in with your thumb" | At 30 minutes, flag |
| Checked in by thumb, no activity for 30 minutes, not on break or meeting | "Still working? Start a break or add a note" | At 60 minutes, flag |
| Check-in pressed in browser, not confirmed by thumb | Waiting request on the phone | Expires after 10 minutes; marked not verified |
| Checked out, but still active or a ticket timer runs | Ask: stop timer, or request overtime | Flag |
| Active but no check-out well after shift end | Check-out reminder | Day marked incomplete, no unproven hours |
| Working day, no check-in, no activity, no leave | Morning reminder | Marked absent; employee can explain |
| Active on an approved leave day or a holiday | Ask whether they are working, and offer to change the leave (check-in is blocked on leave today) | Flag |

### 8.3 Actions

1. **Reminder** to the employee.
2. **Flag** with the evidence (times only).
3. **Explanation** from the employee: meeting, other tool, internet or power failure, forgot.
4. **Admin decides:** accept, correct the record, or issue a **notice**.
5. Employee **reads, acknowledges and replies**. Everything is kept with who and when.

The system never issues a formal notice or cuts pay by itself. Run two weeks in "observe only", then reminders, then flags. Update the staff monitoring notice first.

## 9. Technical outline

| Part | Additions |
|---|---|
| Data | `mobile_devices`, `punch_challenges`, `presence_cases`, `presence_replies`, `notices`, `employee_requests`, `request_messages`, `private_reports`, `private_report_messages`, `announcements`, `acknowledgements` |
| API | App token sign-in; device enrol and approve; challenge and verified punch; presence ping; requests; notices; private reports |
| Jobs | Presence check every 5 minutes (needs the scheduler, T203); push and reminder queue |
| Security | Employee sees own rows only; one-time codes; rate limits; audit log (T106); agency-leak tests |
| App | New `mobile/` folder (React Native), using the same API |

## 10. Tasks and effort

Developer days for one person, tests included. Rough estimates.

| ID | Task | Days | Done when |
|---|---|---|---|
| E101 | Employee sees only own support tickets; routing moved to admin | 2-3 | Server refuses an employee assigning anything |
| E501 | Private reports, permission, encryption, leak tests | 3-5 | Only chosen admins can open them |
| E201 | App sign-in tokens | 1-2 | A revoked phone loses access |
| E202 | Phone keys, one-time codes, verified punches, admin approval | 3-4 | Replayed, expired or unapproved requests refused |
| E203 | App screens, laptop confirmation | 6-9 | Full day recorded from a real phone |
| E204 | App-integrity checks | 2-3 | A script cannot enrol |
| E205 | Push reminders | 1-2 | Reminder reaches a locked phone |
| E206 | Real-phone testing and distribution | 2-3 | Installed and passing on the chosen phones |
| E301 | Presence cases, extension ping, observe mode | 3-4 | Cases match a scripted day |
| E302 | Explanations, review, notices | 3-5 | Full loop with history |
| E401 | New Home and menu | 3-4 | Works at phone width |
| E402 | Request desk | 5-8 | Every type reaches an owner and closes |
| E403 | Announcements and policy acknowledgement | 2-3 | Admin sees who confirmed |
| E601 | Payslip upload, my documents and letters | 2-3 | Employee sees only their own |
| E602 | Holidays, who is away, contacts | 1-2 | No private data exposed |
| E603 | "My data" page and updated notice | 1 | Matches what is collected |
| | **This plan** | **40-61** | |

Needed from the production plan too: M0 (change the exposed secrets, automatic tests), M1 (correct records, including the two device bypasses), M2 (HTTPS and servers) and M4 (go-live): about 21-30 days.
**Total about 61-91 days, or 12-19 weeks for one developer.**

### Order

| Release | Contains | Why |
|---|---|---|
| 0 | T001 | Safety |
| 1 | E101, E501 | Your rules, no app needed |
| 2 | M1, M2 | Records and server must be sound first |
| 3 | E201-E206 pilot with one team, Android first | Learn on real phones |
| 4 | E301, E302 | Observe before acting |
| 5 | E401-E403, E601-E603, then M4 for all staff | Complete self-service |

## 11. Decisions needed

| # | Question | Suggested |
|---|---|---|
| 1 | Which thumb option? | C, with browser fallback marked "not verified" |
| 2 | Which phones? | Android first, iPhone after the pilot; Face ID accepted |
| 3 | Is a phone PIN acceptable? | No in the app; use the fallback |
| 4 | Who issues notices? | Admin only, after the employee can explain |
| 5 | Block ticket timers until checked in? | No, remind only |
| 6 | Presence times (15, 30, 60 minutes)? | Start there, adjust after observing |
| 7 | Remove assigning from all employees, including those with special rights? | Yes, admin dispatches |
| 8 | Who reads private reports, and offer full anonymity? | Two named people; name hiding first |
| 9 | Company phones or personal phones, and who pays data? | Decide with HR |
| 10 | Payslips: upload files, or calculate salary? | Upload; calculation is a separate project |

## 12. Limits to accept

- A colleague whose own finger is saved on the phone before enrolment can pass. The admin should enrol in person or on a call.
- A thumb check does not prove location.
- Presence signals are hints. Expect false alarms at the start.
- Employees without a suitable phone need the fallback.
- Monitoring and disciplinary notices may have legal rules where your staff work. Ask a qualified adviser.

## 13. What was built, and how to switch it on

| ID | Built | Differs from the plan |
|---|---|---|
| E401 | Home shows things to answer, open requests and announcements; menu regrouped | The old overview stays below the new part; no separate phone menu |
| E402 | 13 request types, owner assigned automatically, replies, files, decisions, reply date with a daily reminder | Leave and attendance corrections stay on their own screens. Reply date is 2 working days for every type. An approved change (for example personal details) is applied by hand |
| E403 | Announcements and policies; administrators see who confirmed | A published text cannot be edited, only archived. No files |
| E601 | Payslip upload by month, share switch on each document, employee download (audited) | Letters made on the letters screen are not stored automatically: upload and share the signed copy |
| E602 | Holidays, who is away (names and dates only), administrator contacts | |
| E603 | "My data": the notice itself and how many records are stored | Counts only, no contents. Both are closed until the employee opens them. Company emails (attendance, requests, documents, announcements, notices, private reports) always use the Digikon name |
| E101 (rest) | "Not mine" returns a support ticket to the administrators with an internal reason | |
| Presence status | "In a meeting" or "working outside the app" for 15 minutes to 4 hours, while checked in; pauses the unused-computer question; shown on the Team page without the note | |
| E501 (files) | Up to 3 files per message, content and name encrypted, renamed for the reader when the name is hidden | A file can still name its writer inside |
| E301 | Four cases: active without check-in, checked in but computer unused, working after check-out, working on a day off | Browser confirmation by phone is left out. Absence reminders stay as they were. Personal computer use after work is ignored |
| E302 | Explanations, admin decisions, notices with confirmation and replies | A notice on a case waits for the explanation or 48 hours |

**To switch on**

1. Back up the database, then `php artisan migrate --force` (migrations `2026_12_21` to `2026_12_23`).
2. Run the scheduler (reply reminders and presence checks need it).
3. Presence stays off until `PRESENCE_MODE=observe` (then `remind`, then `flag`). It needs extension version 1.3.0, and
   the notice changes so every employee accepts it again.
4. Get a legal check of the notice, presence checking and disciplinary notices before using them.

## 14. Salary report, start date and company feedback (30 November 2026)

- **Attendance starts with the person:** the joining date on their profile, otherwise their first day of attendance.
  Earlier days are not counted as absent. Months are calendar months.
- **Salary** comes from the monthly salary on the employee's Letters tab. Daily rate = salary / the working days of the
  whole month (holidays are paid working days). Deducted: days before the start or after leaving, absences, half days,
  unpaid leave. Not deducted: lateness, paid leave, days without a check-out (listed for correction). Approved extra
  hours are shown, not paid. Income tax and other statutory deductions are **not** calculated.
- The employee sees the running month as an estimate. Closing a month (Attendance, Month close) issues the invoices;
  reopening voids them and closing again issues a new revision. Invoices are stored encrypted.
- **Held for review:** someone with absences and not one check-in in the month gets no invoice when it closes. The
  administrator sees them under the month and either issues it as calculated, or reopens the month and adds the
  attendance. A month fully covered by approved leave is not held. The employee sees "Invoice on hold".
- **Not started:** someone with a salary but no joining date and no check-in is named under the month. Add the joining
  date, then issue the missing invoices.
- **Audit:** each invoice issued, each held invoice released and each look at a month's invoices is written to
  `audit_logs`. Every salary change is kept in `salary_changes` (old and new amount encrypted) and shown on the Letters
  tab; changes made before migration `2026_12_28` were not recorded. A cancelled invoice downloads marked **VOID**.
- **Company feedback:** administrators rate six areas, write comments and goals for a month, keep a private note, and
  choose whether the employee sees it. Scores and tags are structured for a later AI analysis. Agencies never see it.
- Needs migrations `2026_12_25`, `2026_12_26` and `2026_12_28`.
