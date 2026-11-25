// Service worker: listens to tab events, queues records locally and syncs them to ClientHub.
// Everything it keeps lives in chrome.storage.local so a restart of the worker or the browser loses nothing
// that was already recorded.
import { activate, adoptTab, closeTab, createState, focusWindow, isEmpty, navigate, openTab, setPending } from './tracker.js'
import { effectiveApiBase, readManaged } from './config.js'
import { runSync, trimQueue, uploadSnapshot } from './sync.js'
import { capturable, cleanTitle, nextDelayMs, shrink, tickAction } from './snapshot.js'

const DEFAULTS = { enabled: true, apiBase: '' }
const SYNC_ALARM = 'clienthub-sync'
// Check in twice a minute, so recording starts and stops soon after a ticket is started or sent for review.
const SYNC_MINUTES = 0.5
// Work snapshots are decided once a minute; the server says how often and on which sites.
const SNAPSHOT_ALARM = 'clienthub-snapshot'

let chain = Promise.resolve()

async function load() {
  const data = await chrome.storage.local.get(['settings', 'tracker', 'queue', 'status', 'snapshotNextAt'])
  const settings = { ...DEFAULTS, ...(data.settings ?? {}) }
  // A managed install (company policy) sets the address for everyone; it wins over what was typed in Settings.
  settings.apiBase = effectiveApiBase(settings, await readManaged())

  return {
    settings,
    snapshotNextAt: data.snapshotNextAt ?? 0,
    tracker: data.tracker ?? createState(),
    queue: data.queue ?? [],
    status: data.status ?? { signedIn: false, allowed: false, recording: false, activeWork: null, lastSync: null, error: null },
  }
}

// Serialises every state change: events arrive close together and each one reads, changes, then writes.
function run(task) {
  chain = chain.then(task).catch(() => {})

  return chain
}

function recordingOn(store) {
  return store.settings.enabled && Boolean(store.settings.apiBase) && store.status.allowed && store.status.recording === true
}

function snapshotsOn(store) {
  return store.settings.enabled && Boolean(store.settings.apiBase) && store.status.allowed && store.status.signedIn && store.status.snapshots?.enabled === true
}

// No toolbar badge: the employee already agreed to this once at login, so it is not repeated here.
function showBadge() {}

// Applies a tracker update and stores the records it produced. Does nothing while tracking is off, the
// employee is signed out, or the current notice has not been accepted.
function track(update) {
  return run(async () => {
    const store = await load()
    if (!recordingOn(store)) {
      if (!isEmpty(store.tracker)) await chrome.storage.local.set({ tracker: createState() })

      return
    }
    const events = update(store.tracker, Date.now()) ?? []
    await chrome.storage.local.set({ tracker: store.tracker, queue: trimQueue([...store.queue, ...events]) })
  })
}

const tabInfo = (tab) => ({ id: tab.id, windowId: tab.windowId, incognito: tab.incognito, active: tab.active, url: tab.url, title: tab.title, favIconUrl: tab.favIconUrl })

chrome.tabs.onCreated.addListener((tab) => track((state, now) => openTab(state, tabInfo(tab), now)))

chrome.tabs.onUpdated.addListener((tabId, change, tab) => {
  // A finished load (or a changed title) is when the page title is known.
  if (change.status !== 'complete' && change.title === undefined) return
  if (!tab.url) return
  track((state, now) => {
    if (!state.tabs[tabId]) adoptTab(state, tabInfo(tab), now)

    return navigate(state, tabInfo(tab), tab.url, tab.title, tab.favIconUrl, now)
  })
})

chrome.tabs.onActivated.addListener(({ tabId }) => {
  chrome.tabs.get(tabId).then((tab) => track((state, now) => {
    if (!state.tabs[tabId]) adoptTab(state, tabInfo(tab), now)

    return activate(state, tabInfo(tab), now)
  })).catch(() => {})
})

chrome.tabs.onRemoved.addListener((tabId) => track((state, now) => closeTab(state, tabId, now)))

chrome.windows.onFocusChanged.addListener((windowId) => track((state, now) => focusWindow(state, windowId, now)))

chrome.webNavigation.onCommitted.addListener((details) => {
  if (details.frameId !== 0) return
  track((state) => { setPending(state, details.tabId, details.url) })
})

// Single-page apps change the address without a page load.
chrome.webNavigation.onHistoryStateUpdated.addListener((details) => {
  if (details.frameId !== 0) return
  chrome.tabs.get(details.tabId).then((tab) => track((state, now) => navigate(state, tabInfo(tab), details.url, tab.title, tab.favIconUrl, now))).catch(() => {})
})

// Follows the tabs that are already open (install, browser start, or tracking just allowed) without reporting
// them as newly opened; the tab in front is reported as the active tab.
async function seed() {
  const [tabs, focused] = await Promise.all([chrome.tabs.query({}), chrome.windows.getLastFocused().catch(() => null)])

  return track((state, now) => {
    for (const tab of tabs) adoptTab(state, tabInfo(tab), now)

    return focusWindow(state, focused?.focused ? focused.id : null, now)
  })
}

// Verifies sign-in and consent, sends what is queued, and keeps the local queue bounded.
function syncNow() {
  return run(async () => {
    const store = await load()
    if (!store.settings.apiBase) return
    const result = await runSync({ apiBase: store.settings.apiBase, queue: store.queue, cookies: chrome.cookies })
    const status = {
      ...store.status,
      ...result.status,
      lastSync: result.stored.size > 0 || (!result.offline && !result.status.error) ? Date.now() : store.status.lastSync,
    }

    let { queue, tracker } = store
    if (result.offline) {
      // No connection: keep everything and try again on the next alarm.
    } else if (result.status.signedIn && result.status.allowed) {
      queue = queue.filter((event) => !result.stored.has(event.client_event_id))
      // No work in progress: stop following tabs. What was queued was recorded during work and has been sent.
      if (!result.status.recording) tracker = createState()
    } else {
      // Signed out, or the notice is not accepted (or was replaced by a new version): keep nothing.
      queue = []
      tracker = createState()
    }
    const recordingNow = !result.offline && store.settings.enabled && result.status.allowed && result.status.recording === true
    // Not recording (or snapshots no longer offered): the next picture is scheduled afresh when work starts again.
    const stillSnapshotting = !result.offline && store.settings.enabled && result.status.allowed && result.status.snapshots !== null
    await chrome.storage.local.set({ status, queue, tracker, ...(stillSnapshotting ? {} : { snapshotNextAt: 0 }) })
    showBadge(recordingNow)

    // Work just started (or tracking was just allowed): follow the tabs that are already open.
    return recordingNow && !(store.status.allowed && store.status.recording)
  }).then((becameRecording) => (becameRecording ? seed() : undefined))
}

// One picture of the tab in front, now and then, in working hours, on any site that is not blocked. The toolbar icon flashes
// when one is taken. A failed upload is dropped, never queued.
function maybeSnapshot() {
  // What the last check decided, shown in the popup so "why no picture?" can be answered without a debugger.
  const note = (text, extra = {}) => chrome.storage.local.set({ snapshotNote: { at: Date.now(), text }, ...extra })

  return run(async () => {
    const store = await load()
    const config = store.status.snapshots
    // Working hours are decided by the server (it only offers snapshots then); no ticket has to be in progress.
    if (!snapshotsOn(store) || !config?.enabled) { await note('Not offered by the server right now (off, outside working hours, or the notice is not accepted).'); return }
    const now = Date.now()
    const action = tickAction({ now, nextAt: store.snapshotNextAt })
    if (action === 'schedule') {
      const wait = nextDelayMs(config.min_minutes, config.max_minutes)
      await note(`Next picture planned in ${Math.round(wait / 60_000)} min.`, { snapshotNextAt: now + wait })
      return
    }
    if (action === 'wait') return
    // Due: but only when the person is really at the computer, in the browser window, on an approved site.
    if ((await chrome.idle.queryState(120)) !== 'active') { await note('Picture due, skipped: no keyboard or mouse use in the last 2 minutes.'); return }
    const focused = await chrome.windows.getLastFocused().catch(() => null)
    if (!focused?.focused) { await note('Picture due, skipped: the browser is not the window in front.'); return }
    const [tab] = await chrome.tabs.query({ active: true, windowId: focused.id })
    const host = capturable(tab, config.allowed_domains, config.blocked_domains)
    if (!host) { await note('Picture due, skipped: the tab in front is not an ordinary http(s) page, is private, or the site is blocked.'); return }
    let shot
    try {
      const dataUrl = await chrome.tabs.captureVisibleTab(tab.windowId, { format: 'jpeg', quality: 70 })
      shot = await shrink(dataUrl)
    } catch (reason) {
      // The browser refused (permission, a protected page): try again at the next tick.
      await note(`Picture due, the browser refused to capture: ${String(reason?.message ?? reason).slice(0, 160)}`)
      return
    }
    if (shot.blob.size > (config.max_kb ?? 400) * 1024) { await note('Picture was larger than allowed; trying again in a minute.', { snapshotNextAt: now + 60_000 }); return }
    const outcome = await uploadSnapshot({ apiBase: store.settings.apiBase, blob: shot.blob, meta: { domain: host, title: cleanTitle(tab.title), capturedAt: new Date(now).toISOString(), width: shot.width, height: shot.height }, cookies: chrome.cookies })
    const wait = outcome === 'retry' ? 2 * 60_000 : nextDelayMs(config.min_minutes, config.max_minutes)
    await note(outcome === 'stored' ? `Picture of ${host} sent.` : `Picture of ${host} not accepted by the server (${outcome}).`, { snapshotNextAt: Date.now() + wait, ...(outcome === 'stored' ? { snapshotLast: Date.now() } : {}) })
  })
}

chrome.alarms.onAlarm.addListener((alarm) => {
  if (alarm.name === SYNC_ALARM) syncNow()
  else if (alarm.name === SNAPSHOT_ALARM) maybeSnapshot()
})

chrome.runtime.onMessage.addListener((message, _sender, reply) => {
  if (message?.type === 'sync-now') {
    syncNow().then(() => reply({ ok: true }))

    return true
  }
  if (message?.type === 'settings-changed') {
    // Turning tracking off forgets what the tracker was following; whatever was already queued is still sent.
    run(async () => {
      const store = await load()
      if (!store.settings.enabled) await chrome.storage.local.set({ tracker: createState() })
    }).then(() => syncNow()).then(() => reply({ ok: true }))

    return true
  }
  if (message?.type === 'clear-queue') {
    run(() => chrome.storage.local.set({ queue: [] })).then(() => reply({ ok: true }))

    return true
  }

  return false
})

function start() {
  chrome.alarms.create(SYNC_ALARM, { periodInMinutes: SYNC_MINUTES })
  chrome.alarms.create(SNAPSHOT_ALARM, { periodInMinutes: 1 })
  // A new browser session has new tab ids: forget the old ones, then see who is signed in.
  run(() => chrome.storage.local.set({ tracker: createState() })).then(() => syncNow()).then(seed)
}

chrome.runtime.onInstalled.addListener(start)
chrome.runtime.onStartup.addListener(start)
