import { execFileSync } from 'node:child_process'
import { mkdtempSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, resolve } from 'node:path'
import { chromium, expect, test } from '@playwright/test'
import { loadUsers, signInExpectingSuccess } from './helpers.js'
import { API_ORIGIN, APP_ORIGIN, backendDir } from './support/prepare.mjs'

// The real extension (unpacked, in Microsoft Edge) next to a signed-in employee: with snapshots switched on, a picture of
// the tab in front must reach the server, and the popup must say what it decided.
const CHANNEL = process.env.E2E_EXTENSION_CHANNEL ?? 'msedge'

function php(code) {
  return execFileSync('php', ['artisan', 'tinker', `--execute=${code}`], { cwd: backendDir, env: { ...process.env, APP_ENV: 'e2e' }, encoding: 'utf8' }).trim()
}
const snapshotCount = () => Number(php('echo App\\Models\\WorkSnapshot::count();').split('\n').pop())

test('snapshots: the extension takes a picture of the tab in front and the admin sees it', async ({ browser }) => {
  test.setTimeout(300_000)
  const users = loadUsers()
  const employee = users.find((user) => user.email === 'employee@e2e.test')
  const admin = users.find((user) => user.email === 'admin@e2e.test')

  const extensionPath = resolve(process.cwd(), '..', 'extension')
  const context = await chromium.launchPersistentContext(mkdtempSync(join(tmpdir(), 'clienthub-ext-')), {
    channel: CHANNEL,
    baseURL: APP_ORIGIN,
    args: [`--disable-extensions-except=${extensionPath}`, `--load-extension=${extensionPath}`],
  })
  await context.route(/http:\/\/qa-site-\d\.test\/.*/, (route) => {
    const site = new URL(route.request().url()).hostname
    route.fulfill({ contentType: 'text/html', body: `<!doctype html><title>${site} page</title><h1 style="font-size:80px">${site}</h1>` })
  })
  const worker = context.serviceWorkers()[0] ?? await context.waitForEvent('serviceworker')
  const extensionId = new URL(worker.url()).host
  const extensionPage = await context.newPage()
  await extensionPage.goto(`chrome-extension://${extensionId}/popup/popup.html`)
  const syncNow = () => extensionPage.evaluate(() => chrome.runtime.sendMessage({ type: 'sync-now' }))
  const extensionState = () => extensionPage.evaluate(() => chrome.storage.local.get(['status', 'snapshotNextAt', 'snapshotNote', 'snapshotLast']))

  const page = await context.newPage()
  await signInExpectingSuccess(page, employee.email, employee.password)
  await extensionPage.evaluate((apiBase) => chrome.storage.local.set({ settings: { enabled: true, apiBase } }), `${API_ORIGIN}/api`)
  await syncNow()
  const state = await extensionState()
  console.log('status after sync:', JSON.stringify(state.status))
  expect(state.status.allowed).toBe(true)
  expect(state.status.snapshots?.enabled).toBe(true)

  // A normal website in front, and the picture is due now.
  const site = await context.newPage()
  await site.goto('http://qa-site-1.test/work')
  await site.bringToFront()
  await extensionPage.evaluate(() => chrome.storage.local.set({ snapshotNextAt: Date.now() - 1000 }))

  let last
  for (let i = 0; i < 12 && snapshotCount() === 0; i++) {
    await site.bringToFront()
    await site.mouse.move(100 + i * 5, 100)
    await new Promise((done) => setTimeout(done, 10_000))
    last = await extensionState()
  }
  console.log('extension note:', JSON.stringify(last?.snapshotNote), 'count:', snapshotCount())
  expect(snapshotCount()).toBeGreaterThan(0)
  await context.close()

  const adminContext = await browser.newContext({ baseURL: APP_ORIGIN })
  const adminPage = await adminContext.newPage()
  await signInExpectingSuccess(adminPage, admin.email, admin.password)
  await adminPage.goto('/admin/history')
  const picture = adminPage.locator('.sn-card img').first()
  await picture.scrollIntoViewIfNeeded()
  // A broken image has no natural size: the picture must really load from the API.
  await expect.poll(() => picture.evaluate((img) => img.naturalWidth), { timeout: 20_000 }).toBeGreaterThan(0)
  await adminContext.close()
})
