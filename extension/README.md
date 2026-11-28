# Digikon Tab History (Chrome extension)

Reports browser tab activity of **employees** to Digikon so it can be reviewed, read-only: administrators in
**Admin → Browser history**, and the owner of the agency an employee is assigned to in **Work history** (only for that
assignment, and only what was recorded after the employee accepted notice version 4.0 or later).
It is separate from the React app and uses Manifest V3.

Nothing is recorded or sent until the signed-in employee has accepted the work activity notice (version 2.0 or
later) that lists *Browser tab history*. The same text is in the invite email and the consent screen.

## Install (unpacked)

1. Open `chrome://extensions`, switch on **Developer mode**.
2. **Load unpacked** and choose this `extension/` folder.
3. Open the extension's **Settings** (toolbar icon → Settings) and enter your Digikon API address, e.g.
   `https://digikon.example.com/api` (or `http://localhost:8000/api` for development). Chrome then asks to
   allow access to that one address.
4. Sign in to Digikon in the same browser profile and accept the notice. The popup then shows
   *Tracking and syncing*.

## What it records

| Event | When |
| --- | --- |
| `tab_opened` | A tab loads its first web page |
| `navigated` | The tab moves to another page (also single-page apps); carries the time spent on the previous page |
| `tab_activated` | The person switches to a different tab or window |
| `tab_closed` | A tab closes; carries the time spent on its last page |

Each record has: a random id (so re-sending never duplicates), a per-tab session id, the page address **without
anything after `?` or `#`**, the page title, an https favicon address, the time, and a duration when measurable.
Time only counts while the tab is in front **and** its browser window has focus.

Never recorded: page content, typed text, form fields, passwords, private (incognito) windows
(`"incognito": "not_allowed"`), and non-web pages (`chrome://`, `file://`, extension pages).

## Permissions

| Permission | Why |
| --- | --- |
| `tabs` | Read each tab's address and title (no content scripts, no page access) |
| `webNavigation` | Detect page changes, including single-page apps |
| `storage` | Keep the unsent queue and settings so a restart loses nothing |
| `alarms` | Sync once a minute while the browser is open |
| `cookies` | Read Digikon's CSRF cookie to send a signed request. The extension uses your existing Digikon sign-in; it stores no password or token |
| optional host access | Granted at run time for the **one** Digikon address you enter |

## When it records

Only while the employee has a ticket in progress (or a project without tickets that they started). The extension checks in every 30 seconds; the server answers whether to record and for which ticket, and the toolbar icon shows **REC** while recording. The server also links every record to the ticket that was in progress at that moment (from the ticket's status history, not from anything the extension sends) and drops records from outside working time, so pressing **Send to review**, **Mark blocked** or finishing the work stops it. The extension popup says when recording is on and for which ticket. Where the extension is required, the web app warns an employee who has not connected it.

For development, http://localhost and http://127.0.0.1 are host permissions in the manifest, so a local API works right after loading the extension; production addresses (https) are still requested at run time for the one address entered in Settings.

## Behaviour

- **No off switch:** it records whenever the server asks it to. The server can require it for starting work (`REQUIRE_EXTENSION_FOR_WORK=true`); it counts as connected while it checks in.
- **Offline:** records wait in a local queue (max 5,000) and are sent when the connection returns, in batches of 200.
- **No duplicates:** each record has a client-generated id and the server ignores ids it already has, so
  re-sending a batch (lost response, restart) is safe.
- **Restarts:** tab state is kept in `chrome.storage.local`. After a browser restart tabs get new ids, so tracking
  starts again from the open tabs without reporting them as newly opened.
- **Signed out / notice not accepted / notice replaced by a new version:** the queue is discarded, not sent.

## Tests

```bash
cd extension
npm test
```
