# Going live: step by step

Written 30 November 2026, updated 3 December 2026, for `https://technicalsupport.digikonsolution.com` (app) and
`https://technicalsupportapi.digikonsolution.com` (API). It mentions open security problems: share it only with the
people who run the system.

**Not checked:** the live server itself (type of hosting, folders, settings, database). Commands assume a Linux server
with a terminal. Replace anything in CAPITALS. Do the steps in order, outside working hours.

## 1. Before anything: change the exposed secrets
`client.zip`, whose file list included `backend/.env`, was pushed to the repository and is still in its history.

- [ ] Change the database password, the mail app password, the file-storage (Cloudinary or S3) keys and any other key
      that file held.
- [ ] Change the passwords of administrator accounts and of the test employee.
- [ ] Application key (`APP_KEY`): salary invoices, private reports and letter details are encrypted with it. If you
      change it, **put the old one in `APP_PREVIOUS_KEYS`** or that data can no longer be read. Everyone is signed out.

## 2. Publish the code (on your computer)
On 3 December the branch was 90 commits ahead of `origin/main` and one behind (the removal of `client.zip`). A trial
merge on 30 November showed no conflicts; it has not been repeated since, so check again when you merge.

```bash
git push origin feat/profile-management
# then merge into the branch your server deploys from (open a pull request to main, or merge locally)
```

## 3. Check the server
- [ ] PHP **8.2 or later** with `openssl`, `fileinfo`, `dom` and the database extension; Composer.
- [ ] HTTPS on both addresses.
- [ ] Node 20 or later on the machine that builds the app (your computer is fine).

## 4. Back up
```bash
mysqldump -u DB_USER -p --single-transaction DB_NAME > ~/backup-before-golive.sql
cp /PATH/backend/.env ~/env-before-golive
tar -czf ~/files-before-golive.tar.gz -C /PATH/backend/storage app
cd /PATH/backend && git rev-parse HEAD > ~/code-before-golive.txt
```
Copy the backups off the server. Check the database file is not empty.

## 5. See what the database is missing
```bash
php artisan migrate:status
```
Thirty-seven database changes are newer than `main` on the remote (`2026_12_14` to `2027_01_18`). Some may already be
on the live server. Several change existing data or settings, for example the working week becomes Monday to Saturday. If a
staging copy is possible, run this deployment there first.

## 6. Update the backend (on the server)
```bash
cd /PATH/backend
php artisan down
git pull
composer install --no-dev --optimize-autoloader
```
If `git pull` refuses because of cache files, run this and pull again (it discards only changes to tracked cache files):
```bash
git checkout -- storage/framework/cache
```
If you upload files instead of using git, upload everything except `.env`, `storage/`, `vendor/` and `node_modules/`,
then run Composer.

## 7. Check the live `.env`
Keep your current file and make sure of these:

| Setting | Value |
|---|---|
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_URL` | `https://technicalsupportapi.digikonsolution.com` |
| `FRONTEND_URL` | `https://technicalsupport.digikonsolution.com` (the phone check uses it) |
| `SESSION_SECURE_COOKIE` | `true` |
| `SESSION_DOMAIN` | leave as it is if sign-in works today |
| `QUEUE_CONNECTION` | `database` |
| `ATTENDANCE_TIMEZONE` | `Asia/Karachi` |
| `ATTENDANCE_PASSKEY_PHONES_ONLY` | **must not be there** |
| `PRESENCE_MODE` | `remind` (see step 13a) |
| `ERROR_ALERT_EMAIL` | an address someone reads: unexpected errors send it a short note (step 13b) |
| `ADS_ACCESS_EMAIL` | the address agencies invite to their Meta or Google ad accounts; empty if you do not run ads |
| `BACKUP_ENABLED` | `true` (step 13b) |
| `BACKUP_MYSQLDUMP` | only if `mysqldump` is not found by name: its full path |
| `AI_ENABLED` | leave out or `false` unless you mean to switch the AI features on; they cost money per use |

**Staff will be asked to accept the work activity notice again** after this release: its wording and version changed.
Nothing more is recorded about a person until they accept. Tell them beforehand.

Leave `SNAPSHOTS_ENABLED` and `REQUIRE_EXTENSION_FOR_WORK` as they are today unless you mean to switch them on now:
each changes what is recorded and asks staff to accept the notice again, same as `PRESENCE_MODE`.

## 8. Apply the changes
```bash
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache
php artisan storage:link        # only if it was never run; "already exists" is fine
php artisan tinker --execute="echo config('attendance.passkey.rp_id');"
```
The last command must print `technicalsupport.digikonsolution.com`.

## 9. Publish the app (frontend)
On the build machine, create `frontend/.env.production` (do not commit it):
```
VITE_API_URL=https://technicalsupportapi.digikonsolution.com/api
VITE_AUTH_MODE=api
```
```bash
cd frontend
npm ci
npm run build
```
Upload the **contents** of `frontend/dist` to the app's web folder. Keep the server's rule that sends every address to
`index.html` (often an `.htaccess` file there): do not delete it.

## 10. Background jobs
Without these, emails wait forever and reminders, automatic closing and checks do not run.

Before starting a worker for the first time, see whether old emails are waiting (they will all be sent):
```bash
php artisan tinker --execute="echo DB::table('jobs')->count();"
```
Add to cron:
```
* * * * * cd /PATH/backend && php artisan schedule:run >> /dev/null 2>&1
```
Keep a worker running with Supervisor or your host's equivalent (`php artisan queue:work --tries=3`). On shared hosting
without that, use a second cron line:
```
* * * * * cd /PATH/backend && php artisan queue:work --stop-when-empty --max-time=50 >> /dev/null 2>&1
```
Then:
```bash
php artisan queue:restart
php artisan up
```

## 11. Check it works
- [ ] `https://technicalsupportapi.digikonsolution.com/up` opens without an error.
- [ ] Administrator and employee can sign in.
- [ ] Attendance: check in and out with a test employee.
- [ ] Attendance, Access: the **Phones** tab shows "The phone check is Off"; **Change log** opens.
- [ ] Attendance, Month close opens; a file upload and download work.
- [ ] A test email arrives.
- [ ] `php artisan schedule:list` shows the jobs, and a few minutes after cron starts
      `https://technicalsupportapi.digikonsolution.com/api/health/scheduler` answers `{"ok":true}`.
- [ ] Team tasks opens for the administrator; Ads opens for the administrator and for an agency owner.
- [ ] The page `https://technicalsupport.digikonsolution.com/login` still opens after a refresh.

## 12. Set up your data
- [ ] Working days and hours, company holidays.
- [ ] Joining date for every employee, and salary on the Letters tab.
- [ ] Browser extension: distribute version 1.3.0 to staff **before** setting `REQUIRE_EXTENSION_FOR_WORK=true`
      (see [extension-testing.md](extension-testing.md)) — turning that setting on while nobody has the extension
      stops every employee from starting a ticket, project or timer.

## 13. Switch on the phone check

### Pilot first
1. Attendance, Access, Groups: create a group **Pilot** and add one or two people, ideally one Android and one iPhone.
2. In Pilot set **Phone check rule** to **Flag** and save.
3. Each opens Attendance **on their phone**, My phone, Set up this phone.
4. Check it is really them, then approve under Phones.
5. Their next check-in asks for the phone. Open Review, **All**: it should say **Phone verified**.
6. Try check-out, cancelling the unlock once, a laptop with the QR code, and "I lost this phone".

### Everyone
7. Everyone sets up a phone; approve each. Excuse anyone without a suitable phone (Phones tab).
8. Set **Flag** in every group. People not yet approved can still check in; they appear in Review.
9. Watch Review for at least a week.
10. Set **Block** group by group. The screen names anyone who would be stopped.

### What happens at the first check-in after approval

| Group rule | Asks for the phone | Without unlocking | After unlocking |
|---|---|---|---|
| Off | No | Saved, not checked | not asked |
| Flag | Yes | Saved, "not verified" | Saved, "verified" |
| Ask for a reason | Yes | Saved after a reason, "not verified" | Saved, "verified" |
| Block | Yes | Refused | Saved, "verified" |

Check-out asks again. Breaks do not ask unless the group includes them.

## 13a. Switch on presence check (attendance compared with activity)

Setting `PRESENCE_MODE=remind` (step 7) switches this on for everyone the moment you deploy, with no separate pilot
step: going from "off" to "on" is what makes staff accept the notice again, so there is no quieter way to try it on a
few people first. **In `remind` mode nothing is ever decided automatically** — a difference only becomes a reminder
in the employee's notifications; an administrator still has to look and decide. The config file's own comment
suggests starting in `observe` (admin-only, no employee notice) for about two weeks before `remind`; going straight to
`remind` is a reasonable choice if you would rather staff hear about a difference straight away, but you will not have
an observe-only period to see what turns up first.

- [ ] Decide which you want and set `PRESENCE_MODE` to `observe` or `remind` in step 7 before deploying.
- [ ] After deploying, check **Attendance, Requests** (or wherever presence cases are shown to admins) a few times in
      the first days: this is what tells you whether the comparison is firing sensibly, not false alarms.
- [ ] It needs the browser extension (or the open web app) to say "the computer is in use"; without that nothing is
      ever compared for that employee (see `App\Services\Presence::computerActive`).
- [ ] It only compares timestamps. It never issues a formal notice or changes pay by itself; only `flag` mode (not
      used here) asks the employee to explain, and even then an administrator decides.
- [ ] To turn it off again: set `PRESENCE_MODE=off`, `php artisan config:cache`. Switching off never asks for
      re-acceptance; only turning it on does.

## 13b. Switch on the protections
- [ ] **Second sign-in step:** each administrator opens Profile, **Second sign-in step**, adds the key to an
      authenticator app and keeps the recovery codes somewhere safe. If both phone and codes are lost, run on the server:
      `php artisan admin:two-factor-off THEIR_EMAIL`. The step relies on `APP_KEY` (see step 1).
- [ ] **Error notes:** with `ERROR_ALERT_EMAIL` set, run `php artisan alerts:test` and check it arrives. The note names
      the kind of error and the place in the code only; read the server log for details.
- [ ] **Uptime:** point an outside uptime monitor at `/up` (the application) and `/api/health/scheduler` (background
      jobs; it answers 503 when they have not run for ten minutes). Error notes cannot report a server that is down.
- [ ] **Backups:** with `BACKUP_ENABLED=true`, run `php artisan backup:database` once. It writes to
      `storage/app/backups`, keeps 14 days and then runs daily at 02:00 Pakistan time. It covers the **database only**,
      and the copies are on the same server: copy them, the uploaded files and `.env` elsewhere.
- [ ] **Practise a restore** into an empty database, not the live one:
      `gunzip -c storage/app/backups/db-DATE.sql.gz | mysql -u DB_USER -p EMPTY_DB`

## 14. If something goes wrong
- **Phone check only:** set the rule to Off, or "Turn all rules off" on the Access page.
- **The whole release:**
```bash
php artisan down
git checkout COMMIT_FROM_code-before-golive.txt
composer install --no-dev --optimize-autoloader
mysql -u DB_USER -p DB_NAME < ~/backup-before-golive.sql   # loses anything entered since the backup
php artisan optimize:clear && php artisan config:cache
php artisan up
```
Restore the old app files too.

## Still open after going live
Choosing the outside uptime monitor and the second place for backups, a practised restore, a load and security check,
and the pilot sign-off (see the [production plan](attendance-production-plan.md)). Real email, real accounts and the
real browser extension have not been tried with the newest features: see the
[testing prompt](real-email-testing-prompt.md).
