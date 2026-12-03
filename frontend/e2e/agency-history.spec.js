import { execFileSync } from 'node:child_process'
import { rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { expect, test } from '@playwright/test'
import { loadUsers, signIn, signInExpectingSuccess } from './helpers.js'
import { backendDir } from './support/prepare.mjs'

// Real servers, isolated e2e database. The agency owner's dashboard and work history: nothing of an employee's browsing
// or snapshots appears until they accept the notice, nothing recorded before that ever appears, and the screens fit a
// desktop and a phone. Screenshots go to E2E_SHOTS when it is set.

const SHOTS = process.env.E2E_SHOTS
const shot = async (page, name) => { if (SHOTS) await page.screenshot({ path: `${SHOTS}/${name}.png`, fullPage: true }) }
const tinker = (code, env = {}) => execFileSync('php', ['artisan', 'tinker', `--execute=${code}`], { cwd: backendDir, env: { ...process.env, APP_ENV: 'e2e', ...env }, encoding: 'utf8' })
const sizes = { desktop: { width: 1440, height: 900 }, tablet: { width: 820, height: 1100 }, phone: { width: 375, height: 812 } }

async function fits(page, name) {
  for (const [size, viewport] of Object.entries(sizes)) {
    await page.setViewportSize(viewport)
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
    expect.soft(overflow, `${name} scrolls sideways at ${size} width`).toBeLessThanOrEqual(1)
    await shot(page, `${name}-${size}`)
  }
  await page.setViewportSize(sizes.desktop)
}
const settled = async (page) => {
  await page.waitForLoadState('networkidle')
  await expect(page.locator('.ui-skeleton')).toHaveCount(0)
}
// The test server answers one request at a time, so a sign-out can wait behind a busy first screen.
const signOut = async (page) => {
  await page.locator('.sidebar-logout-button').click()
  await expect(page).toHaveURL(/\/(login|a\/[a-z0-9-]+(\/login)?)\/?$/, { timeout: 60_000 })
}

test.describe.configure({ mode: 'serial' })

test.afterAll(() => rmSync(join(backendDir, 'storage/app/private/snapshots/e2e'), { recursive: true, force: true }))

test('an agency owner sees work history only after the employee accepts the notice', async ({ page }) => {
  test.setTimeout(420_000)
  const problems = []
  page.on('pageerror', (error) => problems.push(`page error: ${error.message}`))
  page.on('response', (response) => { if (response.status() >= 500) problems.push(`${response.status()} ${response.url()}`) })
  const users = loadUsers()
  const as = (email) => users.find((user) => user.email === email)
  const owner = as('owner@e2e.test')
  const employee = as('employee@e2e.test')
  const waiting = as('multi@e2e.test')

  tinker(`
    $owner = App\\Models\\User::where('email', 'owner@e2e.test')->first();
    foreach (['employee@e2e.test', 'multi@e2e.test'] as $email) {
      $e = App\\Models\\User::where('email', $email)->first();
      App\\Models\\MonitoringConsent::where('user_id', $e->id)->delete();
      App\\Models\\EmployeeAssignment::updateOrCreate(['active_employee_id' => $e->id], ['holder_id' => $owner->id, 'agency_id' => $owner->agency_id, 'employee_id' => $e->id, 'status' => 'active', 'started_at' => now()->subDays(3)]);
    }
    App\\Models\\AgencyContract::query()->where('agency_id', $owner->agency_id)->delete();
    App\\Models\\AgencyContract::create(['agency_id' => $owner->agency_id, 'status' => 'active', 'plan_name' => 'Growth plan', 'start_date' => now()->subMonths(11)->toDateString(), 'end_date' => now()->addDays(5)->toDateString()]);
    $t = App\\Models\\Ticket::create(['agency_id' => $owner->agency_id, 'number' => 990, 'created_by' => $owner->id, 'title' => 'Waiting on the owner', 'description' => 'x', 'priority' => 'normal', 'status' => 'waiting_agency', 'ref' => 'DG-9900', 'type' => 'technical_support', 'position' => 1, 'estimated_hours' => 0]);
    Illuminate\\Support\\Facades\\DB::table('ticket_quotes')->insert(['ticket_id' => $t->id, 'amount' => 120, 'currency' => 'USD', 'description' => 'Extra work', 'status' => 'pending', 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
  `)

  await test.step('before anyone accepts, the owner is told who is missing', async () => {
    await signInExpectingSuccess(page, owner.email, owner.password)
    await settled(page)
    await expect(page.getByRole('heading', { name: 'Your team' })).toBeVisible()
    // Snapshots and sites have their own page.
    await expect(page.getByRole('heading', { name: 'Latest snapshots' })).toHaveCount(0)
    await expect(page.getByRole('heading', { name: 'Most visited sites' })).toHaveCount(0)
    const urgent = page.getByRole('region', { name: 'Needs attention' })
    await expect(urgent).toContainText('support quote is waiting for your approval')
    await expect(urgent).toContainText('support ticket is waiting for your reply')
    await expect(urgent).toContainText('Your contract ends in')
    const contract = page.getByRole('region', { name: 'Your contract' })
    await expect(contract).toContainText('Growth plan')
    await expect(contract).toContainText('until it ends')
    await shot(page, 'owner-dashboard-before-consent')
    await page.getByRole('link', { name: 'Work history', exact: true }).first().click()
    await expect(page.getByText(/Waiting for 2 employees to accept the updated work notice/)).toBeVisible()
    await signOut(page)
  })

  await test.step('the employee reads that the agency owner can see it, and accepts', async () => {
    await signIn(page, employee.email, employee.password)
    const notice = page.getByRole('main', { name: 'Work activity notice' })
    await expect(notice).toContainText('owner of the agency you are assigned to')
    await expect(notice).not.toContainText('administrators only')
    await shot(page, 'employee-notice')
    await notice.getByRole('button', { name: 'Continue' }).click()
    await expect(page.locator('.sidebar-user-details')).toBeVisible()
    await signOut(page)
  })

  await test.step('records exist from before and after that moment', async () => {
    // A believable picture: a screenshot of the sign-in page.
    const picture = join(tmpdir(), 'e2e-snapshot.jpg')
    writeFileSync(picture, await page.screenshot({ type: 'jpeg', quality: 60 }))
    tinker(`
      $e = App\\Models\\User::where('email', 'employee@e2e.test')->first();
      $n = 0;
      foreach ([['old.example', now()->subDay()], ['app.gohighlevel.com', now()], ['docs.example.com', now()], ['app.gohighlevel.com', now()]] as [$domain, $at]) {
        $n++;
        App\\Models\\BrowserHistoryEvent::query()->insert(['user_id' => $e->id, 'client_event_id' => 'agency-' . $n, 'event_type' => 'navigated', 'tab_session_id' => 's', 'url' => 'https://' . $domain . '/page-' . $n, 'domain' => $domain, 'title' => 'Page ' . $n . ' on ' . $domain, 'duration_seconds' => 240, 'occurred_at' => $at->format('Y-m-d H:i:s')]);
        $path = 'snapshots/e2e/' . $n . '.jpg';
        Illuminate\\Support\\Facades\\Storage::disk('local')->put($path, file_get_contents(getenv('PICTURE')));
        App\\Models\\WorkSnapshot::create(['user_id' => $e->id, 'captured_at' => $at, 'domain' => $domain, 'page_title' => 'Page ' . $n, 'disk' => 'local', 'path' => $path, 'mime' => 'image/jpeg', 'size_bytes' => 1000]);
      }
    `, { PICTURE: picture })
  })

  await test.step('the dashboard puts urgent things and the contract first', async () => {
    await signInExpectingSuccess(page, owner.email, owner.password)
    await settled(page)
    await expect(page.getByRole('list', { name: 'Employees' })).toContainText(employee.name)
    await fits(page, 'owner-dashboard')
  })
  await test.step('work history: report, browsing, snapshots and activity', async () => {
    await page.getByRole('link', { name: 'Work history', exact: true }).first().click()
    await expect(page.getByRole('heading', { name: 'Work history', level: 1 })).toBeVisible()
    await settled(page)
    await expect(page.getByRole('row', { name: new RegExp(employee.name) })).toBeVisible()
    await expect(page.getByText(/Waiting for one employee to accept/)).toBeVisible()
    await expect(page.getByRole('list', { name: 'Most visited sites' })).toContainText('app.gohighlevel.com')
    await expect(page.getByText('old.example')).toHaveCount(0)
    await fits(page, 'history-report')

    await page.getByRole('tab', { name: 'Browsing' }).click()
    await settled(page)
    await expect(page.getByRole('link', { name: 'Page 2 on app.gohighlevel.com' })).toBeVisible()
    await expect(page.getByText('old.example')).toHaveCount(0)
    await fits(page, 'history-browsing')
    await page.getByRole('searchbox', { name: 'Search pages' }).fill('docs')
    await page.getByRole('button', { name: 'Search' }).click()
    await settled(page)
    await expect(page.locator('.wh-visit')).toHaveCount(1)

    await page.getByRole('tab', { name: 'Snapshots' }).click()
    await settled(page)
    await expect(page.locator('.wh-wall button')).toHaveCount(3)
    await page.locator('.wh-wall button').first().click()
    const full = page.getByRole('dialog').locator('img')
    await expect.poll(() => full.evaluate((node) => node.naturalWidth)).toBeGreaterThan(0)
    await page.getByRole('dialog').getByRole('button', { name: 'Older' }).click()
    await expect(page.getByRole('dialog').getByText('2 of 3')).toBeVisible()
    await shot(page, 'history-snapshot-open')
    await page.keyboard.press('Escape')
    await fits(page, 'history-snapshots')

    await page.getByRole('tab', { name: 'Work activity' }).click()
    await settled(page)
    await expect(page.locator('.wh-event').first()).toBeVisible()
    await fits(page, 'history-activity')

    await page.getByRole('combobox', { name: 'Employee' }).selectOption({ label: waiting.name })
    await page.getByRole('tab', { name: 'Snapshots' }).click()
    await settled(page)
    await expect(page.getByText('No snapshots to show')).toBeVisible()
  })

  await test.step('a project nobody has estimated never reads "of 0 h"', async () => {
    const id = tinker(`
      $a = App\\Models\\EmployeeAssignment::whereHas('employee', fn ($q) => $q->where('email', 'employee@e2e.test'))->first();
      $client = App\\Models\\User::where('email', 'client@e2e.test')->first();
      $p = App\\Models\\WorkItem::create(['agency_id' => $a->agency_id, 'assignment_id' => $a->id, 'employee_id' => $a->employee_id, 'client_id' => $client->id, 'title' => 'No estimate project', 'description' => 'x', 'estimated_hours' => 0, 'awaiting_schedule' => true, 'timeline_status' => 'proposed', 'start_date' => now()->toDateString(), 'due_date' => now()->addDays(9)->toDateString(), 'status' => 'scheduled']);
      echo 'id=' . $p->id;
    `).match(/id=(\d+)/)[1]
    await page.goto(`/agency/projects/${id}`)
    await expect(page.getByRole('heading', { name: 'No estimate project', level: 1 })).toBeVisible()
    await settled(page)
    await expect(page.getByText('No hours are planned for this project yet.')).toBeVisible()
    await expect(page.locator('main')).not.toContainText(/(\/|of) 0 h/)
    await fits(page, 'project-no-estimate')
  })

  await test.step('a client sees their own dashboard and no work history', async () => {
    await page.goto('/agency/dashboard')
    await signOut(page)
    const client = as('client@e2e.test')
    await signInExpectingSuccess(page, client.email, client.password)
    await settled(page)
    await expect(page.getByRole('link', { name: 'Work history' })).toHaveCount(0)
    await fits(page, 'client-dashboard')
    await page.goto('/agency/work-history')
    await expect(page.getByRole('heading', { name: 'Work history', level: 1 })).toHaveCount(0)
  })
  expect(problems).toEqual([])
})
