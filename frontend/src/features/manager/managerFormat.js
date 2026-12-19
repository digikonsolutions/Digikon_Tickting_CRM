import { appLocale } from '../../lib/locale'
// Labels and date helpers for the manager screens. Dates are plain YYYY-MM-DD strings, read as UTC so the viewer's
// timezone never moves them to another day.
export const STATES = {
  full: ['Full day', 'green'],
  room: ['Has room', 'amber'],
  no_tickets: ['Needs tickets', 'amber'],
  clash: ['Booked past their day', 'red'],
  off: ['Off', 'slate'],
}

export const AWAY = { holiday: 'Holiday', leave: 'On leave', half_leave: 'Half-day leave', not_joined: 'Not in the team yet', day_off: 'Day off' }

export const hours = (value) => `${Math.round(Number(value) * 100) / 100} h`

const asDate = (date) => new Date(`${date}T00:00:00Z`)
const format = (date, options) => asDate(date).toLocaleDateString(appLocale(), { timeZone: 'UTC', ...options })

export const longDate = (date) => format(date, { weekday: 'long', day: 'numeric', month: 'long' })
export const shortDay = (date) => format(date, { weekday: 'short', day: 'numeric', month: 'short' })

export function shiftDate(date, days) {
  const next = asDate(date)
  next.setUTCDate(next.getUTCDate() + days)
  return next.toISOString().slice(0, 10)
}
