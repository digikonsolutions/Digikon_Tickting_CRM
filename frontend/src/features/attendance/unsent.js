// A punch the network lost, remembered in this browser so a reload does not forget it. The server's clock still decides
// the recorded time.
const KEY = 'attendance:unsent'

export const UNSENT_ACTIONS = {
  'check-in': { label: 'check-in', next: 'check_in' },
  'check-out': { label: 'check-out', next: 'check_out' },
  'break/start': { label: 'break start', next: 'break_start' },
  'break/end': { label: 'break end', next: 'break_end' },
}

export function rememberUnsent(action, date) {
  try {
    window.localStorage.setItem(KEY, JSON.stringify({ action, date, at: new Date().toISOString() }))
  } catch {
    // Storage blocked: the error message on screen still says it did not go through.
  }
}

export function readUnsent() {
  try {
    return JSON.parse(window.localStorage.getItem(KEY))
  } catch {
    return null
  }
}

export function clearUnsent() {
  try {
    window.localStorage.removeItem(KEY)
  } catch {
    // nothing to clear
  }
}
