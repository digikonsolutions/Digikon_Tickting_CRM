# Testing the browser extension before it is published

Written 30 November 2026. Extension version 1.3.0, Chrome or Edge only.

| Test | Where it runs | When you can do it |
|---|---|---|
| A. This computer | Your local app (`localhost`) | Now |
| B. An employee's computer | The live site | After the new code is deployed ([go-live steps](go-live-steps.md)) |

An employee's computer cannot use the app on your computer: the extension accepts plain `http` only for `localhost`.

## A. Test on this computer

The local setting `REQUIRE_EXTENSION_FOR_WORK=true` is on. The work activity notice changed, so every local employee has
to accept it again.

1. Open `chrome://extensions` and switch on **Developer mode**.
2. **Load unpacked** and choose `D:\client\extension`. If it is already there, press its reload arrow. It must show 1.3.0.
3. Open the extension's **Settings**, enter `http://localhost:8000/api`, save, and allow access.
4. In the same browser profile, sign in at `http://localhost:5173` as the test employee and accept the notice.
5. Click the extension icon. "Not recording: no ticket or project is in progress." means it is connected.
6. Check in on the Attendance page, then start a ticket or timer. **It starts**, and the icon shows **REC**.
7. Stop the work. Switch the extension off in `chrome://extensions` and **wait four minutes**.
8. Reload the app and try to start work. **It is refused**: "Connect the Digikon browser extension first".
9. Switch the extension on, wait half a minute, press **Check again**, and start the work. **It starts**.

## B. Test on an employee's computer (live site)

**Before you start**
- The new code is on the live site.
- Keep `REQUIRE_EXTENSION_FOR_WORK` **off** on the live server for steps 1-6. Switching it on stops **every** employee
  without the extension from starting work.
- Tell the employee what it records (browser tabs while working and, if snapshots are on, small pictures of the tab in
  front during working hours). They accept the notice themselves.

**Package:** `D:\client\extension\digikon-extension-live.zip` already contains the live API address
(`https://technicalsupportapi.digikonsolution.com/api`). To rebuild it after a change:

```powershell
cd D:\client\extension
$env:API_BASE = 'https://technicalsupportapi.digikonsolution.com/api'
node deploy/build.mjs
Compress-Archive -Path dist\* -DestinationPath digikon-extension-live.zip -Force
```

**On the employee's computer**
1. Copy the zip over and **extract** it to a folder that will stay, for example `C:\Digikon-extension`. The browser runs
   it from that folder, so do not delete or move it.
2. Open `chrome://extensions` (Edge: `edge://extensions`), switch on **Developer mode**.
3. **Load unpacked** and choose the folder that contains `manifest.json`. No address needs typing.
4. In the same browser profile, sign in at `https://technicalsupport.digikonsolution.com` and accept the notice.
5. Click the extension icon. It should say it is not recording, or name the ticket it is recording.
6. Check in, start a ticket, and wait a minute. As administrator open **Browser history**: the tabs appear.

**Then test the requirement (outside working hours)**

7. On the server set `REQUIRE_EXTENSION_FOR_WORK=true` and run `php artisan config:cache`. The notice changes, so the
   employee accepts it again.
8. Repeat steps 6-9 of test A.
9. If other employees do not have the extension yet, set it back to `false` and run `php artisan config:cache`.

## If it does not connect

| The extension or app says | Do this |
|---|---|
| Sign in to Digikon in this browser | Sign in as the employee in the same browser profile |
| Paused: accept the work activity notice | Accept it in the app (sign out and in if it does not show) |
| Cannot reach the address | Check the internet connection, the address and its certificate |
| This account is not tracked | Use an employee account, not an administrator |
| Server answered with an error | Check the server and that database changes ran |
| The app still says "Connect the browser extension" | Check it is version 1.3.0 and the same account; wait half a minute and press Check again |

While signed in, opening the API address followed by `/browser-history/status` shows what the server answers.

## Limits of an unpublished extension
- The employee can switch it off or remove it, and the browser may warn about developer-mode extensions.
- Updates are manual: replace the folder's contents and press the reload arrow.
- For real use publish it as an unlisted store item, or force-install it on company computers
  (`extension/deploy/DEPLOY.md`).
