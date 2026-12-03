# Work computer verification

Employees can only check in and start work from a registered laptop or PC, confirmed with the computer own unlock
(Windows Hello, Touch ID or its PIN). It works like the phone check, with the same passkey mechanism.

How it works
- The employee registers the computer on the computer itself (Attendance, My work computer). A phone or tablet is refused.
- An administrator approves it (Admin, Attendance, Access, Phones). With "Computers per person" at 1, a newly approved computer replaces the old one.
- A check-in confirmed by that computer starts a work session tied to that browser. Starting a ticket, project or timer needs the session. Check-out, removing the computer or switching it off ends the session. A session also ends after 14 hours (ATTENDANCE_COMPUTER_SESSION_HOURS).
- "Verify this computer" on the Attendance page starts a session without a new check-in.

Rules per group (Work computer rule): Off, Flag (allowed but shown for review), Reason, Block (refused).
Strict profile: switch Flag on for a day, sort out the people listed under "No approved work computer yet", then choose Block. Block is refused until a day in Flag has passed, and warns before locking out people without an approved computer. An administrator can excuse someone for a time (Excused from: The work computer rule).
