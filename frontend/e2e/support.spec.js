import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { Api } from './global-setup.mjs'
import { loadUsers, signInExpectingSuccess, signOut } from './helpers.js'
import { backendDir } from './support/prepare.mjs'

// Real servers, isolated e2e database. The support module end to end: an agency raises tickets, staff work one from new
// to closed and back, the side flows hold their rules, and every support page fits a desktop and a phone without
// errors. Screenshots go to E2E_SHOTS when it is set (for looking at the layout by hand).

const SHOTS = process.env.E2E_SHOTS
const users = () => {
  const all = loadUsers()
  const by = (email) => all.find((user) => user.email === email)
  return { admin: by('admin@e2e.test'), owner: by('owner@e2e.test'), client: by('client@e2e.test'), builder: by('employee@e2e.test'), tester: by('multi@e2e.test') }
}

function artisan(...args) {
  return execFileSync('php', ['artisan', ...args], { cwd: backendDir, env: { ...process.env, APP_ENV: 'e2e' }, encoding: 'utf8' })
}
const tinker = (code) => artisan('tinker', `--execute=${code}`)

async function apiFor(user, agency = false) {
  const api = new Api()
  await api.call('POST', '/auth/login', { email: user.email, password: user.password, ...(agency ? { agency_slug: 'e2e-agency' } : {}) })
  return api
}
// The status of a request that is expected to be refused.
async function refused(api, method, path, body) {
  try {
    await api.call(method, path, body)
  } catch (error) {
    return Number(/-> (\d{3})/.exec(error.message)?.[1])
  }
  return 200
}

// Anything the browser complains about, or any server error, fails the test that saw it.
function watch(page) {
  const problems = []
  page.on('pageerror', (error) => problems.push(`page error: ${error.message}`))
  page.on('console', (message) => { if (message.type() === 'error' && !/Failed to load resource/.test(message.text())) problems.push(`console: ${message.text()}`) })
  page.on('response', (response) => { if (response.status() >= 500) problems.push(`${response.status()} ${response.url()}`) })
  return problems
}

const shot = async (page, name) => { if (SHOTS) await page.screenshot({ path: `${SHOTS}/${name}.png`, fullPage: true }) }
const nextSteps = (page) => page.getByRole('group', { name: 'Next steps' })
const dialog = (page) => page.getByRole('dialog')
const field = (scope, name) => scope.getByRole('textbox', { name, exact: true })
const statusBadge = (page) => page.locator('.sup-summary .sup-pill').first()

async function step(page, label, fill = async () => {}) {
  await nextSteps(page).getByRole('button', { name: label, exact: true }).click()
  await fill(dialog(page))
  await dialog(page).getByRole('button', { name: label, exact: true }).click()
  await expect(dialog(page)).toBeHidden()
}

test.describe.configure({ mode: 'serial' })

let bugRef
let incidentRef

test.beforeAll(async () => {
  const u = users()
  const admin = await apiFor(u.admin)
  const { people } = await admin.call('GET', '/staff/people')
  const id = (name) => people.find((person) => person.name === name).id
  await admin.call('PATCH', `/staff/people/${id(u.builder.name)}/capabilities`, { capabilities: ['builder'] })
  await admin.call('PATCH', `/staff/people/${id(u.tester.name)}/capabilities`, { capabilities: ['qa'] })
})

test('an agency raises a bug and a critical incident through the form', async ({ page }) => {
  test.setTimeout(150_000)
  const problems = watch(page)
  const u = users()
  await signInExpectingSuccess(page, u.owner.email, u.owner.password)

  await test.step('the help page leads to the right form', async () => {
    await page.goto('/agency/support/help')
    await shot(page, 'agency-help-desktop')
    await page.getByRole('link', { name: /Report a bug or error/ }).click()
    await expect(page.getByRole('heading', { name: 'New ticket' })).toBeVisible()
    await expect(page.getByRole('radio', { name: /Bug or error/ })).toBeChecked()
    await expect(page.getByRole('button', { name: 'Submit ticket' })).toBeDisabled()
    await expect(page.getByText(/Still needed: Subject, Description, Expected result/)).toBeVisible()
  })

  await test.step('an unfinished form is kept', async () => {
    await field(page, 'Subject').fill('Booking form does not send')
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByText('Draft saved on this device.')).toBeVisible()
    await page.reload()
    await expect(field(page, 'Subject')).toHaveValue('Booking form does not send')
  })

  await test.step('secrets are warned about, and the ticket is sent', async () => {
    await field(page, 'Description').fill('The booking form spins forever.\nPage: https://example.test/book\npassword: hunter2secret')
    await expect(page.getByRole('alert').filter({ hasText: /password/i })).toBeVisible()
    await field(page, 'Description').fill('The booking form spins forever.\nPage: https://example.test/book')
    await field(page, 'Expected result').fill('A confirmation appears and the lead is saved.')
    await field(page, 'Steps to reproduce (numbered, repeatable)').fill('1. Open the page\n2. Fill the form\n3. Press Book')
    await field(page, 'What is happening?').fill('The button spins.')
    await field(page, 'Who or what is affected?').fill('Every visitor')
    await field(page, 'When did it occur?').fill('Since Monday')
    await field(page, 'Evidence or example (link)').fill('https://example.test/video')
    await shot(page, 'agency-new-desktop')
    await page.getByRole('button', { name: 'Submit ticket' }).click()
    await expect(page.getByRole('heading', { name: 'Ticket received' })).toBeVisible()
    bugRef = (await page.locator('.sup-done .sup-ref').innerText()).match(/[A-Z]+-\d+/)[0]
    await page.getByRole('link', { name: 'View ticket' }).click()
    await expect(page.getByRole('heading', { level: 1, name: 'Booking form does not send' })).toBeVisible()
    await expect(page.locator('.sup-answers')).toContainText('Steps to reproduce')
    await expect(page.getByText(/We aim to respond by/)).toBeVisible()
  })

  await test.step('a critical incident is raised as P1', async () => {
    await page.goto('/agency/support/help')
    await page.getByRole('link', { name: 'Report a critical incident' }).click()
    await expect(field(page, 'Subject')).toHaveValue('')
    await field(page, 'Subject').fill('All lead capture is down')
    await field(page, 'Description').fill('No form on any site saves a lead.')
    await field(page, 'Expected result').fill('Leads are saved again.')
    await field(page, 'What is down?').fill('Every form')
    await field(page, 'Since when?').fill('One hour ago')
    await field(page, 'Revenue impact').fill('All new leads')
    await field(page, 'Emergency phone').fill('+1 555 0100')
    await page.getByRole('button', { name: 'Submit ticket' }).click()
    incidentRef = (await page.locator('.sup-done .sup-ref').innerText()).match(/[A-Z]+-\d+/)[0]
  })

  await test.step('the list finds, filters and clears', async () => {
    await page.goto('/agency/support')
    const list = page.getByRole('list', { name: 'Tickets' })
    await expect(list.getByRole('listitem')).toHaveCount(2)
    await page.getByRole('searchbox', { name: 'Search' }).fill('booking')
    await expect(list.getByRole('listitem')).toHaveCount(1)
    await page.getByRole('button', { name: 'Clear filters' }).click()
    await expect(page.getByRole('searchbox', { name: 'Search' })).toHaveValue('')
    await expect(list.getByRole('listitem')).toHaveCount(2)
    await expect(list).toContainText('P1 Critical')
  })
  expect(problems).toEqual([])
})

test('a bug goes from new to closed, with a failed check and a reopen on the way', async ({ page }) => {
  test.setTimeout(240_000)
  const problems = watch(page)
  const u = users()

  await test.step('staff triage, assign and start it', async () => {
    await signInExpectingSuccess(page, u.admin.email, u.admin.password)
    await page.goto('/staff/tickets')
    await page.getByRole('link', { name: 'Booking form does not send' }).click()
    await expect(statusBadge(page)).toHaveText('New')
    await step(page, 'Triage')
    await expect(statusBadge(page)).toHaveText('Triage')
    await step(page, 'Assigned', (box) => box.getByRole('combobox', { name: 'Owner' }).selectOption({ label: u.builder.name }))
    await step(page, 'In progress')
    await expect(statusBadge(page)).toHaveText('In progress')
  })

  await test.step('an internal note stays internal, then staff ask the agency', async () => {
    await page.getByRole('button', { name: 'Internal note', exact: true }).click()
    await field(page, 'Internal note').fill('INTERNAL-ONLY: the webhook secret expired.')
    await page.getByRole('button', { name: 'Add internal note' }).click()
    await expect(page.locator('.sup-internal-card')).toContainText('INTERNAL-ONLY')
    await step(page, 'Waiting for agency', (box) => box.getByRole('textbox', { name: 'What do we need from the agency?' }).fill('Please confirm which form.'))
    await expect(statusBadge(page)).toHaveText('Waiting for agency')
    await shot(page, 'staff-ticket-waiting-desktop')
    await signOut(page)
  })

  await test.step('the agency replies, which puts it back to work', async () => {
    await signInExpectingSuccess(page, u.owner.email, u.owner.password)
    await page.goto('/agency/support?tab=waiting')
    await page.getByRole('link', { name: 'Booking form does not send' }).click()
    await expect(page.getByText('We are waiting for you')).toBeVisible()
    await expect(page.getByText('INTERNAL-ONLY')).toHaveCount(0)
    await field(page, 'Message').fill('It is the booking form on /book.')
    await page.getByRole('button', { name: 'Send reply' }).click()
    await expect(statusBadge(page)).toHaveText('In progress')
    await signOut(page)
  })

  await test.step('QA fails it, then passes it', async () => {
    await signInExpectingSuccess(page, u.admin.email, u.admin.password)
    await page.goto(`/staff/tickets/${bugRef}`)
    const toQa = () => step(page, 'QA / testing', (box) => box.getByRole('combobox', { name: 'QA reviewer' }).selectOption({ label: u.tester.name }))
    await toQa()
    await page.getByRole('tab', { name: 'QA and bug' }).click()
    await page.locator('.sup-qa-row').first().getByLabel('Fail').check()
    await field(page, 'What failed? (required)').fill('Still spins on Safari.')
    await page.getByRole('button', { name: 'Fail and send back' }).click()
    await expect(statusBadge(page)).toHaveText('In progress')
    await toQa()
    await page.locator('.sup-qa-row').first().getByLabel('Pass').check()
    await field(page, 'Resolution summary (written for the agency)').fill('The form saves and confirms again.')
    await page.getByRole('combobox', { name: 'Resolution category' }).selectOption({ label: 'Fixed' })
    await page.getByRole('button', { name: 'Pass and resolve' }).click()
    await expect(statusBadge(page)).toHaveText('Resolved')
    await expect(page.getByText('Resolution breached')).toHaveCount(0)
    await signOut(page)
  })

  await test.step('the agency confirms, rates it, and reopens it', async () => {
    await signInExpectingSuccess(page, u.owner.email, u.owner.password)
    await page.goto(`/agency/support/${bugRef}`)
    await expect(page.getByText('The form saves and confirms again.').first()).toBeVisible()
    await expect(page.getByText('Sending a reply reopens this ticket.')).toBeVisible()
    await shot(page, 'agency-ticket-resolved-desktop')
    await page.getByRole('button', { name: 'Confirm resolved' }).click()
    await expect(statusBadge(page)).toHaveText('Closed')
    await page.getByRole('radio', { name: '5 (great)' }).check()
    await page.getByRole('button', { name: 'Send feedback' }).click()
    await expect(page.getByRole('button', { name: 'Send feedback' })).toHaveCount(0)
    await page.getByRole('button', { name: 'Reopen this ticket' }).click()
    await field(dialog(page), 'What is still wrong?').fill('It broke again this morning.')
    await dialog(page).getByRole('button', { name: 'Reopen', exact: true }).click()
    await expect(statusBadge(page)).toHaveText('Triage')
  })
  expect(problems).toEqual([])
})

test('the side flows hold their rules', async () => {
  test.setTimeout(180_000)
  const u = users()
  const admin = await apiFor(u.admin)
  const owner = await apiFor(u.owner, true)
  const client = await apiFor(u.client, true)
  const builder = await apiFor(u.builder)
  const tester = await apiFor(u.tester)
  const raise = async (title, extra = {}) => (await client.call('POST', '/agency/support/tickets', { type: 'technical_support', title, description: 'Side flow.', expected_result: 'Works.', details: { goal: 'Test' }, ...extra })).ticket
  const move = (api, ref, to, data = {}) => api.call('POST', `/staff/tickets/${ref}/transition`, { to, ...data })
  const read = async (ref) => (await admin.call('GET', `/staff/tickets/${ref}`)).ticket

  await test.step('rejecting stops the clocks and the ticket can come back', async () => {
    const t = await raise('Reject me')
    expect(await refused(admin, 'POST', `/staff/tickets/${t.ref}/transition`, { to: 'rejected' })).toBe(422)
    await move(admin, t.ref, 'rejected', { reason: 'Out of scope.' })
    expect((await read(t.ref)).sla.resolution.state).toBe('met')
    await move(admin, t.ref, 'triage', { reason: 'Changed our minds.' })
    expect((await read(t.ref)).sla.resolution.state).toBe('on_track')
  })

  await test.step('an unassigned ticket that was waiting returns to triage', async () => {
    const t = await raise('Waiting without an owner')
    await move(admin, t.ref, 'triage')
    await move(admin, t.ref, 'waiting_agency', { waiting_reason: 'Need access', follow_up_date: new Date(Date.now() + 3 * 86400000).toISOString().slice(0, 10) })
    await client.call('POST', `/tickets/${t.id}/comments`, { body: 'Here you go.' })
    expect((await read(t.ref)).status).toBe('triage')
  })

  await test.step('who may do what', async () => {
    const t = await raise('Permissions')
    expect(await refused(owner, 'GET', '/staff/tickets')).toBe(403)
    expect(await refused(builder, 'POST', `/staff/tickets/${t.ref}/assign`, { assigned_to_id: null })).toBe(403)
    expect(await refused(builder, 'GET', '/staff/settings')).toBe(403)
    expect(await refused(builder, 'GET', '/staff/workload')).toBe(403)
    expect(await refused(client, 'POST', `/tickets/${t.id}/comments`, { body: 'sneaky', is_internal: true })).toBe(403)
    await admin.call('POST', `/tickets/${t.id}/comments`, { body: 'INTERNAL-NOTE', is_internal: true })
    expect(JSON.stringify(await client.call('GET', `/tickets/${t.id}/comments`))).not.toContain('INTERNAL-NOTE')
    expect(JSON.stringify(await client.call('GET', `/tickets/${t.id}/timeline`))).not.toContain('INTERNAL-NOTE')
    const seen = JSON.stringify(await client.call('GET', `/agency/support/tickets/${t.ref}`))
    for (const secret of ['sla', 'billing_status', 'scope_classification', 'reviewer']) expect(seen).not.toContain(`"${secret}"`)

    tinker("$a = App\\Models\\Agency::firstOrCreate(['name' => 'Rival Agency']); App\\Models\\User::updateOrCreate(['email' => 'rival@e2e.test'], ['name' => 'Rae Rival', 'password' => getenv('RIVAL') ?: Illuminate\\Support\\Str::password(24), 'role' => App\\Enums\\Role::AgencyOwner, 'agency_id' => $a->id, 'is_active' => true]);")
    const rivalSees = tinker(`$u = App\\Models\\User::where('email', 'rival@e2e.test')->first(); $t = App\\Models\\Ticket::where('ref', '${t.ref}')->first(); echo app(App\\Services\\TicketAccess::class)->canView($u, $t) ? 'yes' : 'no';`)
    expect(rivalSees.trim()).toBe('no')
  })

  await test.step('quotes: staff send, only the owner answers', async () => {
    const t = await raise('Quote me', { type: 'change_request', details: { what_new: 'A new funnel', why: 'Growth' } })
    await admin.call('POST', `/staff/tickets/${t.ref}/quote`, { amount: 450, description: 'Build the funnel.' })
    expect(await refused(client, 'POST', `/agency/support/tickets/${t.ref}/quote`, { accept: true })).toBe(403)
    await owner.call('POST', `/agency/support/tickets/${t.ref}/quote`, { accept: true })
    expect((await read(t.ref)).billing_status).toBe('billable')
    expect(await refused(owner, 'POST', `/agency/support/tickets/${t.ref}/quote`, { accept: false })).toBe(422)
  })

  await test.step('time, scope, approvals, related tickets and following', async () => {
    const t = await raise('Operations')
    const other = await raise('Operations twin')
    await move(admin, t.ref, 'triage')
    const { people } = await admin.call('GET', '/staff/people')
    await admin.call('POST', `/staff/tickets/${t.ref}/assign`, { assigned_to_id: people.find((p) => p.name === u.builder.name).id })
    await builder.call('POST', `/staff/tickets/${t.ref}/time`, { minutes: 45, activity: 'work', billable: true })
    expect((await builder.call('GET', `/staff/tickets/${t.ref}/time`)).time.billable_minutes).toBe(45)
    await builder.call('POST', `/staff/tickets/${t.ref}/scope`, { scope_classification: 'bug' })
    expect((await read(t.ref)).scope_classification).toBeNull()
    expect(await refused(builder, 'POST', `/staff/tickets/${t.ref}/scope/approve`)).toBe(403)
    await admin.call('POST', `/staff/tickets/${t.ref}/scope/approve`)
    expect((await read(t.ref)).billing_status).toBe('non_billable')
    const { approvals } = await builder.call('POST', `/staff/tickets/${t.ref}/approvals`, { kind: 'delivery' })
    expect(await refused(builder, 'POST', `/staff/tickets/${t.ref}/approvals/${approvals[0].id}`, { approve: true })).toBe(403)
    await tester.call('POST', `/staff/tickets/${t.ref}/approvals/${approvals[0].id}`, { approve: true })
    const linked = await admin.call('POST', `/staff/tickets/${t.ref}/relations`, { ref: other.ref, type: 'duplicate' })
    expect(linked.relations).toHaveLength(1)
    expect((await admin.call('POST', `/staff/tickets/${t.ref}/watch`, { on: true })).watching).toBe(true)
    expect(await refused(admin, 'POST', `/staff/tickets/${t.ref}/relations`, { ref: t.ref, type: 'related' })).toBe(422)
  })

  await test.step('bulk actions report each ticket; saved views are kept', async () => {
    const a = await raise('Bulk one')
    const b = await raise('Bulk two')
    await move(admin, b.ref, 'rejected', { reason: 'No.' })
    const result = await admin.call('POST', '/staff/tickets/bulk', { refs: [a.ref, b.ref], action: 'transition', to: 'triage' })
    expect(result.done).toBe(1)
    expect(result.results.find((r) => r.ref === b.ref).error).toBeTruthy()
    const { views } = await admin.call('POST', '/staff/saved-views', { name: 'Mine', filters: { priority: 'urgent' } })
    await admin.call('DELETE', `/staff/saved-views/${views[0].id}`)
  })

  await test.step('converting keeps the history and closes the ticket', async () => {
    tinker("$o = App\\Models\\User::where('email', 'owner@e2e.test')->first(); $e = App\\Models\\User::where('email', 'employee@e2e.test')->first(); App\\Models\\EmployeeAssignment::firstOrCreate(['active_employee_id' => $e->id], ['holder_id' => $o->id, 'agency_id' => $o->agency_id, 'employee_id' => $e->id, 'status' => 'active', 'started_at' => now()]);")
    const t = await raise('Convert me')
    const { assignments } = await admin.call('GET', `/staff/tickets/${t.ref}/assignments`)
    const first = await admin.call('POST', `/staff/tickets/${t.ref}/convert`, { to: 'project', assignment_id: assignments[0].id })
    const again = await admin.call('POST', `/staff/tickets/${t.ref}/convert`, { to: 'project', assignment_id: assignments[0].id })
    expect(again.project.id).toBe(first.project.id)
    expect((await read(t.ref)).status).toBe('closed')
    const change = await raise('Make me a change request')
    expect((await admin.call('POST', `/staff/tickets/${change.ref}/convert`, { to: 'change_request' })).ticket.kind).toBe('change_request')
  })

  await test.step('recurring tickets, the sweep, reports and settings', async () => {
    await owner.call('POST', '/agency/support/recurring', { type: 'technical_support', title: 'Weekly health check', description: 'Check.', expected_result: 'Healthy.', details: { goal: 'Health' }, frequency: 'weekly', start_on: new Date().toISOString().slice(0, 10) })
    expect(artisan('tickets:run-recurring')).toContain('created: 1')
    expect(artisan('tickets:run-recurring')).toContain('created: 0')
    artisan('tickets:sla-sweep')
    expect((await admin.call('GET', '/staff/dashboard')).kpis.volume.total).toBeGreaterThan(5)
    expect((await admin.call('GET', '/staff/workload')).people.length).toBeGreaterThan(0)
    const { settings } = await admin.call('GET', '/staff/settings')
    await admin.call('PUT', '/staff/settings', settings)
    expect(await refused(admin, 'PUT', '/staff/settings', { ...settings, timezone: 'Nowhere/City' })).toBe(422)
  })
  expect(incidentRef).toBeTruthy()
})

test('every support page fits a desktop and a phone, without errors', async ({ page }) => {
  test.setTimeout(600_000)
  const problems = watch(page)
  const u = users()
  const sizes = { desktop: { width: 1440, height: 900 }, tablet: { width: 820, height: 1100 }, phone: { width: 375, height: 812 } }

  // One load per page; the layout is then checked at each width.
  async function visit(path, name) {
    await page.setViewportSize(sizes.desktop)
    await page.goto(path)
    await page.waitForLoadState('networkidle')
    await expect(page.locator('main h1, .page h1').first()).toBeVisible()
    await expect(page.locator('.ui-skeleton')).toHaveCount(0)
    for (const [size, viewport] of Object.entries(sizes)) {
      await page.setViewportSize(viewport)
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
      expect.soft(overflow, `${name} scrolls sideways at ${size} width`).toBeLessThanOrEqual(1)
      await shot(page, `${name}-${size}`)
    }
  }

  await signInExpectingSuccess(page, u.admin.email, u.admin.password)
  await visit('/staff/tickets', 'staff-queue')
  await visit('/staff/tickets?layout=board', 'staff-board')
  await visit(`/staff/tickets/${bugRef}`, 'staff-ticket')
  await visit('/staff/reports', 'staff-reports')
  await visit('/staff/workload', 'staff-workload')
  await visit('/staff/settings', 'staff-settings')
  await visit('/admin/rush-requests', 'admin-urgent')

  await test.step('every tab of a ticket opens on a phone', async () => {
    await page.setViewportSize(sizes.phone)
    await page.goto(`/staff/tickets/${bugRef}`)
    await page.locator('.sup-folded > summary').click()
    for (const tab of ['Internal notes', 'Activity', 'Files', 'Time', 'QA and bug', 'Conversation']) {
      await page.getByRole('tab', { name: tab }).click()
      await page.waitForLoadState('networkidle')
      await expect(page.locator('[role="tabpanel"] .ui-skeleton')).toHaveCount(0)
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
      expect.soft(overflow, `the ${tab} tab scrolls sideways`).toBeLessThanOrEqual(1)
      await shot(page, `staff-tab-${tab.replaceAll(' ', '-').toLowerCase()}-phone`)
    }
  })

  await test.step('the queue selects, acts in bulk and follows the filters', async () => {
    await page.setViewportSize(sizes.desktop)
    await page.goto('/staff/tickets')
    await page.getByRole('checkbox', { name: 'Select all tickets on this page' }).check()
    await expect(page.getByRole('region', { name: 'Bulk actions' })).toBeVisible()
    await page.getByRole('tab', { name: /Critical/ }).click()
    await expect(page.getByRole('region', { name: 'Bulk actions' })).toHaveCount(0)
    await page.goto('/staff/tickets?priority=low&q=nothing-like-this')
    await page.getByRole('button', { name: 'Clear filters' }).first().click()
    await expect(page.getByRole('searchbox', { name: 'Search' })).toHaveValue('')
    await expect(page.locator('.sup-queue-main tbody tr').first()).toBeVisible()
  })

  await page.setViewportSize(sizes.desktop)
  await signOut(page)
  await signInExpectingSuccess(page, u.owner.email, u.owner.password)
  await visit('/agency/support', 'agency-list')
  await visit('/agency/support/help', 'agency-help')
  await visit('/agency/support/new?type=bug', 'agency-new')
  await visit('/agency/support/recurring', 'agency-recurring')
  await visit(`/agency/support/${bugRef}`, 'agency-ticket')
  expect(problems).toEqual([])
})
