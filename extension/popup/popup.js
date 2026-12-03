import { effectiveApiBase, readManaged } from '../src/config.js'
import { problemText } from '../src/problem.js'
const $ = (id) => document.getElementById(id)

async function render() {
  const { settings: stored = {}, queue = [], status = {}, snapshotLast = null, snapshotNote = null } = await chrome.storage.local.get(['settings', 'queue', 'status', 'snapshotLast', 'snapshotNote'])
  // A managed install supplies the address; the popup treats it as set.
  const settings = { ...stored, apiBase: effectiveApiBase(stored, await readManaged()) }
  $('queue').textContent = String(queue.length)
  $('last').textContent = status.lastSync ? new Date(status.lastSync).toLocaleTimeString() : '—'

  const state = $('state')
  state.className = ''
  if (!settings.apiBase) {
    state.textContent = 'Not set up: open Settings and add your Digikon address.'
    state.className = 'bad'
  } else if (problemText(status, settings.apiBase)) {
    state.textContent = problemText(status, settings.apiBase)
    state.className = 'bad'
  } else if (!status.signedIn) {
    state.textContent = `Sign in to Digikon in this browser. The extension is using ${settings.apiBase}`
    state.className = 'bad'
  } else if (!status.allowed) {
    state.textContent = 'Paused: accept the work activity notice in Digikon.'
    state.className = 'bad'
  } else if (!status.recording) {
    state.textContent = 'Not recording: no ticket, project or team task is in progress.'
  } else {
    const work = status.activeWork
    state.textContent = work ? `Recording for ${work.ticket_key ? `${work.ticket_key} ` : ''}${work.title}.` : 'Recording.'
    state.className = 'ok'
  }
  const snap = $('snap')
  snap.hidden = !status.snapshots
  const last = snapshotLast ? ` Last: ${new Date(snapshotLast).toLocaleTimeString()}.` : ''
  snap.textContent = status.snapshots ? `Snapshots on in working hours: a small picture of the tab in front, every ${status.snapshots.min_minutes} to ${status.snapshots.max_minutes} minutes.${last}${snapshotNote ? ` ${snapshotNote.text} (${new Date(snapshotNote.at).toLocaleTimeString()})` : ''}` : ''
}

$('sync').addEventListener('click', async (event) => {
  event.target.disabled = true
  await chrome.runtime.sendMessage({ type: 'sync-now' })
  event.target.disabled = false
  render()
})


$('options').addEventListener('click', (event) => {
  event.preventDefault()
  chrome.runtime.openOptionsPage()
})

chrome.storage.onChanged.addListener(render)
render()
