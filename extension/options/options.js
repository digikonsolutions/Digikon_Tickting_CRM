import { effectiveApiBase, readManaged } from '../src/config.js'
import { BUILT_API_BASE } from '../src/defaults.js'
import { normalizeApiBase } from '../src/sync.js'

const form = document.getElementById('form')
const input = document.getElementById('api')
const message = document.getElementById('message')

function say(text, bad = false) {
  message.textContent = text
  message.className = bad ? 'bad' : ''
}

chrome.storage.local.get('settings').then(async ({ settings }) => {
  const managed = await readManaged()
  input.value = effectiveApiBase(settings, managed)
  // Set by the organisation: show it, but it cannot be changed here.
  if (managed.apiBase || BUILT_API_BASE) {
    input.disabled = true
    form.querySelector('button[type=submit]')?.setAttribute('disabled', 'true')
    say('This address is set by your organisation.')
  }
})

form.addEventListener('submit', async (event) => {
  event.preventDefault()
  const apiBase = normalizeApiBase(input.value)
  if (!apiBase) {
    say('Use an https:// address (http:// only for localhost).', true)
    return
  }
  // Least privilege: ask the browser for access to this one origin only.
  const granted = await chrome.permissions.request({ origins: [`${new URL(apiBase).origin}/*`] })
  if (!granted) {
    say('Access was not granted, so the extension cannot reach Digikon.', true)
    return
  }
  const { settings = {} } = await chrome.storage.local.get('settings')
  await chrome.storage.local.set({ settings: { ...settings, apiBase } })
  input.value = apiBase
  await chrome.runtime.sendMessage({ type: 'sync-now' })
  say('Saved. The popup shows whether you are signed in and tracking.')
})
