# Thumb check-in: complete plan

Date: 30 November 2026. Status: **built, not committed or deployed, not yet tried on a real phone.** The phone-browser
version was approved on 30 November. Section 16 says what was built and how to switch it on.
Tasks are T301-T306 in the [production plan](attendance-production-plan.md). This is the phone-browser option (passkeys).
Section 7 of the [self-service plan](employee-self-service-plan.md) describes a separate phone app; it stays a later
option (section 13).

## 1. Goal and limits

An employee checks in and out by touching the sensor on their own approved phone. The server proves that the approved
phone answered and stamps its own time.

| It stops | It does not stop |
|---|---|
| Someone checking in with only a colleague's password | A colleague who holds the phone and knows its PIN, or has a finger saved on it |
| A copied request, or someone else's script without the passkey | The employee lending their unlocked phone |
| Reusing an old confirmation | A passkey synced to another device on the same Apple or Google account |
| | A technical employee enrolling a software passkey and scripting their own punches: without attestation the server cannot tell it from a phone. Admin approval and flags are the only checks |
| | Checking in from anywhere: it does not prove location (combine with the network rule) |

- The server never receives a fingerprint and cannot know whose finger was used.
- A web page can demand "unlock this device" but not "use a thumb": face, PIN or pattern also pass.
- Recognising each person's own finger needs an office scanner. That is a different project.

## 2. What it needs

| Need | Detail |
|---|---|
| Library | `web-auth/webauthn-lib` 5.3 (MIT, PHP 8.2 or later). Packagist listed 5.3.17 on 30 November. This computer has PHP 8.2.12 with `openssl`. Check that it installs beside Laravel 11 in T301 |
| Key types | ES256 and RS256 only (`sodium` is not enabled here, so no Ed25519) |
| Browser code | A small helper of our own around `navigator.credentials`; no extra JavaScript library |
| Local building | `http://localhost` works for development. An IP address, or plain `http` on a network address, does not |
| Real phones | HTTPS on a real domain, app and API on the same site (T201, T202) |
| Domain | `technicalsupport.digikonsolution.com`, with the API on `technicalsupportapi.digikonsolution.com`. Passkeys belong to the app's address; changing it means everyone enrols again |
| Settings | `ATTENDANCE_PASSKEY_RP_ID=technicalsupport.digikonsolution.com` (the full host, so other subdomains cannot use the passkeys); allowed origin `https://technicalsupport.digikonsolution.com`. Local development uses `localhost` |

**Live site, checked from outside on 30 November (not signed in):** it opens over HTTPS, the browser offers passkeys,
and app and API are on the same site. The published build is dated 27 November: basic attendance answers, while month
close and salary addresses return "not found", so later work is not deployed. Server settings, backups and the database
were not checked.

## 3. Rules

| Topic | Rule |
|---|---|
| Which actions | Check-in and check-out. Breaks only if the group's "checked actions" include them (existing setting) |
| Modes per group | Same four as network and device rules: Off, Flag, Ask for a reason, Block ("required") |
| Master switch | The existing access-rules switch also turns the phone rule off, for emergencies |
| Phones per person | One approved phone. A new one waits for an administrator; approving it revokes the old one |
| Enrolment | On the phone, after re-entering the password. Approve in person or on a video call |
| Lost phone | The employee reports it and it stops at once. The replacement needs approval |
| No suitable phone | An administrator marks the person **exempt**, with a reason. Their punches are accepted and shown for review |
| Laptop | Accepted only if confirmed with the approved phone (the browser shows a QR code to scan) |
| Corrections and admin edits | Unchanged; no phone check |

Two changes from the earlier suggestion, to approve in section 12:

1. **No password fallback.** If a password could replace the phone, "required" would stop nothing. The per-person
   exemption replaces it.
2. **Laptop with phone confirmation is allowed**, not refused: the approved phone still does the check. A website
   cannot reliably refuse a synced passkey used on the person's own computer; such punches record how they were made,
   as reported by the browser.

## 4. Journeys

**Set up (once)**
1. Attendance, "My phone", "Set up this phone". Enter the password.
2. The phone asks for the fingerprint, face or PIN and creates the passkey.
3. Status "Waiting for approval". Administrators are notified.
4. The administrator checks it is that person and approves. The employee is notified.

**Check in or out**
1. Press Check in.
2. The page gets a one-time challenge and the phone asks for the unlock.
3. The server verifies the answer and saves the punch with its own time, marked "Phone verified".

**When something goes wrong**

| Situation | Off or Flag | Ask for a reason | Block |
|---|---|---|---|
| No approved phone, not exempt | Accepted; Flag marks it | Reason, then accepted and marked | Refused: "Set up your phone, or ask an administrator" |
| Employee cancels the unlock | Offer "Try again" or continue unverified | Offer "Try again" or give a reason | Offer "Try again" only |
| Old, reused or wrong signature | Refused as a confirmation; punch treated as unverified | Same | Refused |
| Connection lost | Kept as "unsent" (existing); sending it asks for the unlock again | Same | Same |
| Retry of a punch already saved | Shows current status; nothing doubled | Same | Same |
| End-of-day note or reason asked | One unlock is enough: the challenge is used up only when the punch is saved | Same | Same |
| Phone broken today | Admin grants a temporary exemption (with end date) or records the time | Same | Same |

## 5. Data

| Table | Change |
|---|---|
| `attendance_phones` (new) | user, credential id (unique), public key record, label, backup-eligible and synced flags, signature counter, approved by and at, revoked by, at and why, last used |
| `attendance_challenges` (new) | user, purpose (set-up or punch), action, random 32-byte challenge, expires after 2 minutes, used at |
| `attendance_phone_exemptions` (new) | user, reason, granted by, ends on (optional), ended at |
| `attendance_policy_groups` | add `phone_mode` (default `off`) |
| `attendance_events` | add `verification` (`verified`, `unverified`, `exempt`) , phone, how it was made |

Use `dateTime` for required time columns (MariaDB adds "on update" to the first required timestamp). History is kept when
a person is deactivated. Old challenges are deleted daily by the scheduler.

## 6. Server

| Who | Address | Does |
|---|---|---|
| Employee | `GET /api/attendance/phones` | Own phones and status |
| Employee | `POST /api/attendance/phones/options` | Password check, then set-up options |
| Employee | `POST /api/attendance/phones` | Verify and save the new phone as waiting |
| Employee | `POST /api/attendance/phones/{id}/lost` | Switch it off |
| Employee | `POST /api/attendance/punch-challenge` | One-time challenge for one action |
| Employee | existing check-in, check-out, break | Accept an optional `phone` answer |
| Admin | `GET /api/admin/attendance/phones` | Waiting, approved, revoked |
| Admin | `POST .../phones/{id}/approve` and `/revoke` | Decide |
| Admin | `POST` and `DELETE .../phone-exemptions` | Grant and end |
| Admin | existing group settings | Phone rule |

- New `PhoneVerifier` service. `AccessGuard` treats the phone as a third rule beside network and device, so refusals,
  reasons, the review queue and blocked-try logging work as they do now.
- The challenge is locked and marked used in the same database transaction as the punch.
- Checked on every answer: challenge (right person and action, unexpired, unused), website address, domain, "user
  verified" flag, signature, phone approved and not revoked, counter not going backwards when the phone uses one.
- Set-up asks for the built-in authenticator, user verification required, no attestation, and excludes phones already
  registered.
- Rate limits on set-up, challenges and password checks. Every approval, revocation, exemption and rule change goes to
  the access change log.

## 7. Screens

| Screen | Content |
|---|---|
| Attendance today and Home | The same buttons; a line saying "Phone check on" and the result |
| My phone (employee) | Set up, status, last used, "I lost this phone", what is stored |
| Sign-out prompt | "Check out and sign out" runs the same phone check |
| Access, Phones (admin) | Waiting list first, approve, revoke, exemptions |
| Access, Groups (admin) | Phone rule. Choosing Block lists members with no approved phone or exemption and asks to confirm |
| Review queue and employee day | "Phone verified", "Not verified" or "Exempt" |

All punch buttons already go through one function (`usePunch`), so the phone step is added there once. Screens must work
at phone width, and say plainly when a browser cannot do the check.

## 8. Security and privacy

- Stored: public key, credential id, phone label and times. No fingerprint, face, PIN or location.
- The employee is notified whenever a phone is added, approved or revoked, so a stolen password is noticed.
- Update the monitoring notice (everyone accepts it again), "My data", and the "no biometrics" wording in
  `attendance-module.md` and `attendance-roadmap.md`: the check happens on the phone.
- Second sign-in step for administrators (T206) matters more: an administrator can approve phones.
- Ask a qualified adviser whether your staff's local law needs consent for this, and always offer the exemption.

## 9. Tests

| Kind | Cases |
|---|---|
| Server (simulated authenticator built with real keys) | Set-up and punch succeed; reused, expired, other person's and other action's challenges; wrong address; no user verification; bad signature; waiting and revoked phones; each mode; exemption and its end date; repeated punch; note asked then completed; employee cannot see or approve others' phones; agency users get nothing |
| Screens | Set-up, cancel, unsupported browser, each mode's message, lost phone, admin approval and lockout warning |
| By hand on this computer | Windows Hello or the browser's virtual authenticator on `localhost` |
| By hand on real devices (needs HTTPS) | At least one Android and one iPhone: set-up, check-in, QR code from a laptop, cancel, no screen lock, new phone |

## 10. Work plan

| ID | Task | Days | Needs | Done when |
|---|---|---|---|---|
| T301 | Library, tables, challenges | 0.5-1 | Decisions; approval to add the library and run migrations | Reused or expired challenges refused |
| T302 | Set-up, approval, lost phone, exemptions | 1-1.5 | T301 | Unapproved or revoked phone refused |
| T303 | Verified punch and the four modes | 1-1.5 | T302 | Block refuses unverified punches |
| T304 | Employee and admin screens | 1-1.5 | T303 | Works at phone width |
| T305 | Tests, then real Android and iPhone | 0.5-1 | T304; real phones need T201 | Passes on both |
| T306 | Documents, notice, short guide | 0.5 | T303 | Notice matches behaviour |
| | **Total** | **4.5-7** | | |

Not counted: the server and HTTPS (T201, 1-2 days; T202, 0.5-1 day).

## 11. Rollout

| Stage | Phone rule | Move on when |
|---|---|---|
| 1. Build and test on this computer | Off | All tests pass |
| 2. Live with HTTPS; one team enrols | Off | Everyone in the team approved or exempt |
| 3. Pilot, at least one week | Flag | Failures understood and fixed; at least 95 of 100 punches verified |
| 4. Pilot team required | Block | One week without anyone wrongly refused |
| 5. Other teams | Stages 2 to 4 | Same checks |

**Back out:** set the group to Off, or use the master switch. Records and enrolled phones stay.

## 12. Decisions needed

| # | Question | Suggested |
|---|---|---|
| 1 | Which actions? | Check-in and check-out |
| 2 | Starting strictness? | Flag, then Block per group |
| 3 | New phones | Administrator approves; one per person |
| 4 | No suitable phone | Per-person exemption, no password fallback |
| 5 | Laptop | Allowed only with phone confirmation by QR code |
| 6 | Which domain? | **Answered:** `technicalsupport.digikonsolution.com`. Confirm it will not be renamed before people enrol |
| 7 | Who approves phones? | Administrators |

Employees may use personal phones: decide with HR whether that is required or voluntary.

## 13. If the limits are too weak

A phone app can demand biometrics only, keep the key on one phone and cancel it when a new fingerprint is added. It
still cannot say whose finger it is. Estimate: about 15-23 days (E201-E206), plus distribution costs. The server rules,
tables and admin screens above can be reused for the most part.

## 14. Is it production-ready?

**The design is a reasonable one; the system is not ready.** Nothing here is built or tried on a real device. Passkeys
are a web standard, but they prove "an approved passkey was unlocked", not "this person's thumb". Published guidance on
NIST SP 800-63B-4 (read through secondary sources) allows synced passkeys at its middle assurance level, not the
highest.

Needed before relying on it: the exposed secrets changed (T001), the second sign-in step for administrators who approve
phones (T206), backups and alerts (T204, T205), the real-device tests (T305), a load and security check (T401, T403)
and the pilot (T404).

## 15. Alternatives

| Option | Proves | Cost and effort | Fits |
|---|---|---|---|
| This plan: passkeys in the phone browser | Approved passkey unlocked | 4.5-7 days; no per-person fee | Remote and office staff |
| Office fingerprint or face terminal sending punches to our server | The enrolled person, at that office | Hardware, plus integration (not estimated in detail). We would hold biometric records, so check the legal duties | Office staff |
| Commercial time clock (for example Jibble, Connecteam, Deputy) with face match, location or kiosk | Depends on product and plan | Per-person monthly fee on most paid plans; connect it to salary, or move attendance to it | Quick start; data held by the vendor |
| Own phone app (section 13) | Biometric unlock on one phone | About 15-23 days | Remote staff needing stricter control |

Vendor features and prices differ between sources: confirm them with the vendor.

## 16. What was built, and how to switch it on

Built as sections 3 to 7 describe, with these differences:

- The monitoring notice is **unchanged**, so nobody is asked to accept it again. What is stored is explained on the
  set-up screen and counted in "My data". Update the notice too if your adviser asks for it.
- Old challenges are removed when a person asks for a new one, so no scheduled job is needed.
- Admin approval, revocation and exemptions are under Attendance, Access, **Phones**. The phone rule is set per group.

Checked: automated tests with real signatures from a simulated phone, and one run in a desktop browser with a simulated
phone (set-up, approval, cancel, retry, verified check-in). **Not checked:** Android, iPhone, the laptop QR code.

**To switch on (live site)**

1. Back up the database. Deploy the code, run `composer install --no-dev` and `php artisan migrate --force`
   (migration `2026_12_27` adds the phone tables).
2. Check that `FRONTEND_URL` is `https://technicalsupport.digikonsolution.com`. The passkey address and allowed origin
   follow it; `ATTENDANCE_PASSKEY_RP_ID` and `ATTENDANCE_PASSKEY_ORIGINS` override them.
3. Staff set up their phones with the rule **Off**. Approve each one under Access, Phones.
4. Set the phone rule to **Flag** in every group. After at least a day (a week is better), choose **Block** group by
   group; the screen names anyone who would be stopped.
5. Emergency: set the rule to Off, or turn all access rules off.

To try set-up on a computer in development, set `ATTENDANCE_PASSKEY_PHONES_ONLY=false`.

## Sources and what is unconfirmed

- [web-auth/webauthn-lib on Packagist](https://packagist.org/packages/web-auth/webauthn-lib) (version and requirements
  also read with `composer show`).
- [User verification, web.dev](https://web.dev/articles/webauthn-user-verification).
- [Choosing a relying party ID](https://mojoauth.com/blog/webauthn-rp-id-passkey-decision) (a vendor article).
- [NIST SP 800-63-4](https://pages.nist.gov/800-63-4/) (primary text not read) and
  [a summary on synced passkeys](https://www.corbado.com/blog/nist-passkeys).
- Time clock comparisons: [Connecteam](https://connecteam.com/time-attendance-apps/),
  [pebb.io](https://pebb.io/articles/staff-attendance-apps) (vendor or comparison pages).
- [ZKTeco terminal push and cloud sync guide](https://www.ajabenterprises.com/blog/advanced-biometric-attendance-systems)
  (third party; check the maker's protocol document).
- Not confirmed from primary documents, so test on real devices in T305: PIN or pattern passing the check, the QR code
  flow from a laptop, passkey syncing on each phone, and behaviour on iPhone after the challenge request.
