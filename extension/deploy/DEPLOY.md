# Deploying the Digikon extension to employees

Employees do **not** use "Load unpacked" and never type the API address: the production build carries it.

| Employee computers | How they get it | Can the person remove it? |
| --- | --- | --- |
| Their own | They open the store link and press "Add to Chrome" (steps 1, 2a, 4) | Yes |
| Managed by the company | Company policy installs and pins it by itself (steps 1, 2, 3, 4) | No |

## 0. One-time decisions

| Question | Answer to use |
| --- | --- |
| Where does the extension come from? | **Chrome Web Store, unlisted** (works on any computer with the policy), or **self-hosted** `update.xml` (only on managed / domain-joined computers: Chrome refuses off-store installs otherwise on Windows). |
| Which browsers? | Chrome and Edge (both Chromium). Not Firefox or Safari. Tell employees to work in Chrome or Edge. |
| Which sites may be photographed? | **Any website** (the default), in working hours. To narrow it, set `SNAPSHOT_DOMAINS` here and `SNAPSHOTS_ALLOWED_DOMAINS` on the server, and use `SNAPSHOTS_BLOCKED_DOMAINS` for sites that must never be photographed. |

## 1. Build the production extension

```powershell
cd extension
$env:API_BASE        = 'https://api.digikon.example.com/api'
$env:SNAPSHOT_DOMAINS = '*'        # any website; or a comma list to limit it
# Self-hosted only (skip both lines for the Web Store):
$env:KEY_FILE    = 'C:\secure\digikon-extension-key.pem'
$env:UPDATE_BASE = 'https://updates.digikon.example.com/extension'
node deploy/build.mjs
```

`dist/` now holds the production extension. Its manifest allows your API host and the websites snapshots may be taken on (any website by default), with
no localhost. Keep the private key out of git and safe: losing it changes the extension id.

The address is written into the build, so **employees type nothing**. For staff on their own computers, publish the zip as
an Unlisted store item and send them the link: they press "Add to Chrome", sign in to Digikon as themselves and accept
the notice. Force install (step 3) is only possible on computers the company manages.

## 2a. Chrome Web Store (recommended)

1. Zip the **contents** of `dist/` (`manifest.json` at the top of the zip).
2. Upload it at the Chrome Web Store developer dashboard as **Unlisted** (or Private to your Google Workspace domain).
   The store gives the extension an id (32 letters a to p). Use that id below.
3. For each new version: bump `version` in `manifest.json`, rebuild, upload. Browsers update by themselves.

## 2b. Self-hosted

1. Pack `dist/` into a `.crx` with the same key:
   `chrome.exe --pack-extension="<full path>\dist" --pack-extension-key="<key.pem>"`
2. Host `digikon-extension.crx` and `dist/update.xml` at `UPDATE_BASE` over https.
3. The id was printed by the build. Use it below.

## 3. Push the policy to employee computers

Windows, one computer (administrator PowerShell):

```powershell
.\deploy\install-policy.ps1 -ExtensionId <id> -ApiBase https://api.digikon.example.com/api
# self-hosted: add  -UpdateUrl https://updates.digikon.example.com/extension/update.xml
```

Many computers: set the same values with Group Policy or your MDM (Intune and others):
- `ExtensionInstallForcelist` = `<id>;<update url>` (Web Store url is `https://clients2.google.com/service/update2/crx`)
- the extension's managed configuration = `dist/policy/managed-config.json` (`{"apiBase": "..."}`)
- or the single `ExtensionSettings` policy using `dist/policy/extension-settings.json` (also pins the icon).

macOS and Linux use the same policies as JSON files (Chrome: `/etc/opt/chrome/policies/managed/` on Linux,
a configuration profile on macOS).

Restart the browser, then open `chrome://policy` and check the extension is listed.

## 4. Check it works (do this once with one real employee)

1. The employee signs in to Digikon in Chrome and accepts the work activity notice.
2. The toolbar icon shows **REC** while a ticket is in progress.
3. Open the extension popup: it says "Recording for ..." and nothing asks for an address.
4. Admin, Browser history shows the tabs. If snapshots are switched on, a picture appears 5 to 15 minutes into working hours,
   on whatever site is in front (the icon shows **CAM** for a moment). A ticket does not have to be in progress.

## Making it a condition for work

Do this **after** employees can install the extension, or nobody will be able to start work. In the API `.env`:

```
REQUIRE_EXTENSION_FOR_WORK=true
EXTENSION_INSTALL_URL=https://chromewebstore.google.com/detail/<id>
```

Then run `php artisan config:cache` (if you cache configuration). From then on an employee can start a ticket, a project
or a timer only with the notice accepted and the extension connected (it checked in within the last 3 minutes; it needs
version 1.3.0 or later). Attendance check-in and out, stopping a timer and adding time by hand are not blocked. The
notice version changes, so every employee accepts it again. Starting work then needs Chrome or Edge on a computer.

This checks that the extension of that **account** is running somewhere, not that the work happens on that computer, and
a technical person could imitate the check-in. Only a company force-install stops it being removed or imitated casually.

## If it does not work

While signed in as an employee, open `<API address>/browser-history/status` in the same browser:

| What you see | Meaning |
| --- | --- |
| Page not found (404) | Wrong address: the API address ends in `/api` |
| A web page instead of data | That address is the website, not the API |
| Server error (500) | The server or its database updates (`php artisan migrate --force`) |
| `Unauthenticated` | Not signed in on that domain: check `SESSION_DOMAIN` and that app and API share a parent domain |
| Not authorized (403) | The account is not an employee |
| `"tracking_allowed": false` | The work activity notice is not accepted |
| `"recording": false` | No ticket, project or team task is in progress |
| The app still says "Connect the browser extension" | Extension older than 1.3.0, or signed in to a different account in that browser |
| `"snapshots": null` | Snapshots are off, or it is outside `SNAPSHOTS_HOURS_*` in `SNAPSHOTS_TIMEZONE` (default Asia/Karachi) |

## 5. Switching snapshots on (server)

Snapshots are **off** until you set this in the API `.env`:

```
SNAPSHOTS_ENABLED=true
SNAPSHOTS_DISK=s3          # a private bucket, not the web server's disk
SNAPSHOTS_ALLOWED_DOMAINS=            # empty = any website
SNAPSHOTS_BLOCKED_DOMAINS=            # never photographed, e.g. a bank or password manager
SNAPSHOTS_HOURS_START=10:00
SNAPSHOTS_HOURS_END=17:00
SNAPSHOTS_DAYS=1,2,3,4,5,6            # 1 = Monday
SNAPSHOTS_MIN_MINUTES=5
SNAPSHOTS_MAX_MINUTES=15
SNAPSHOTS_RETENTION_DAYS=30
```

Turning it on moves the employee notice to version 3.0, which now lists snapshots. Every employee must accept it again
before the first picture is taken. Run the scheduler so `snapshots:prune` deletes old pictures.

## Known points to verify before launch

- Pictures show whatever is on the page (email, chats, personal accounts). The notice tells employees this, but get a legal
  review of consent and local rules, and consider a block list for banking and password-manager sites.
- The extension asks for the `<all_urls>` permission (needed to photograph any site). A Chrome Web Store listing with it
  needs a clear justification; a company force-install is not affected.
- Cookies: the extension signs in with the employee's own Digikon session. Test one login on the production domains
  (the API and the app should share a parent domain, with `SESSION_DOMAIN` set).