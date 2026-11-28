# Thumb attendance on phones: proposed approach (not built yet)

Waiting for a decision on the rules in the last section.

## What it needs

- **No native app, no extra hardware, no paid service.** It uses passkeys (WebAuthn) in the phone's normal browser.
- One free, open-source PHP library to verify them on the server (proposed: `web-auth/webauthn-lib`, MIT licence).
- **HTTPS on a real domain name** for use on phones. A bare IP address or plain `http` will not work. The app and API should sit on the same site (for example `app.example.com` and `api.example.com`).

## How it works

1. **Set up a phone (once).** The employee opens Attendance on the phone, re-enters their password and confirms with the phone's unlock. The server stores only a public key. The phone stays "waiting" until an admin approves it.
2. **Check in or out.** The server issues a random one-time challenge tied to that person and that action, valid for 2 minutes. The phone asks for the fingerprint and signs it. The server checks the signature, the website address, that the person was verified, and that the phone is approved, then stamps its own time.
3. **Replay protection.** A challenge works once. A copied, expired or wrong-action answer is refused.
4. **Lost or changed phone.** The employee can report it lost, which switches it off at once. A replacement always needs admin approval. Old phones stay in the history.
5. **Admin control.** Waiting, active and revoked phones; approve and revoke; each punch shows "phone verified" or "not verified"; every change is logged. The mode is set per policy group: off, flag, or required.
6. **Phones without fingerprint.** A phone with a PIN or pattern passes the same check. A phone with no screen lock, or an unsupported browser, falls back to password re-entry and is marked for review.

## Limits

- **The server never sees a fingerprint and cannot know whose finger was used.** The phone may accept a fingerprint, face or PIN, and a website cannot insist on the finger. Anyone who can unlock that phone passes, including a colleague whose finger was added to it.
- **"One phone only" cannot be fully enforced.** Passkeys on iPhone and Android are usually synced through the Apple or Google account, and a computer can use a phone's passkey by scanning a code. The server can see that a passkey is synced, but refusing synced ones would refuse most phones.
- **It does not prove location.** Combine it with the network rule for office staff.
- Recognising each person's own finger would need a fingerprint scanner at the office. That is a different project.
- The project notes (`docs/attendance-module.md`, `attendance-roadmap.md`) currently say "no biometrics". They and the staff notice would be updated to say that the fingerprint stays on the phone.
- Automated tests can use a simulated authenticator. Behaviour on real Android and iPhone handsets has to be checked on your HTTPS address.

## Decisions needed (proposed default first)

| Question | Proposed | Alternative |
|---|---|---|
| Which punches need the phone check? | Check-in and check-out | Breaks too |
| How strict at the start? | "Flag" per group, "required" later | Required immediately |
| New phones | Admin approves; one active phone each | First phone approved automatically |
| Check-in from a laptop in "required" mode | Refused | Allowed, marked for review |
| No screen lock or unsupported phone | Password again, marked for review | Only an admin can record it |

Separately: bugs B1 and B2 in the [inspection report](attendance-audit-report.md) concern the existing browser-device rules. The phone check will be built so they do not apply to it, but they stay open unless you ask for them to be fixed.
