// Shared wording and number formatting for attendance, so every screen says the same thing.

export const STATUS = Object.freeze({
  present: { label: 'Present', hint: 'Checked in on time and worked at least half a day.' },
  late: { label: 'Late', hint: 'Checked in after the grace period of the shift.' },
  half_day: { label: 'Half day', hint: 'Worked less than the half-day line.' },
  absent: { label: 'Absent', hint: 'A working day with no attendance, leave or holiday.' },
  on_leave: { label: 'On leave', hint: 'Approved leave.' },
  holiday: { label: 'Holiday', hint: 'A company holiday.' },
  weekly_off: { label: 'Weekly off', hint: 'Not a working day in this schedule.' },
  incomplete: { label: 'Incomplete', hint: 'Not checked out. No working hours count until a correction is approved.' },
})

export const STATUS_ORDER = ['present', 'late', 'half_day', 'incomplete', 'absent', 'on_leave', 'holiday', 'weekly_off']

export const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']
export const WEEKDAYS_LONG = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']

export const CORRECTION_KINDS = [
  { value: 'missed_check_in', label: 'I forgot to check in' },
  { value: 'missed_check_out', label: 'I forgot to check out' },
  { value: 'wrong_times', label: 'My times are wrong' },
  { value: 'missed_day', label: 'I worked but have no record' },
]

/** 450 -> "7h 30m", 45 -> "45m", 0 -> "0m". */
export function minutesLabel(minutes) {
  const total = Math.max(0, Math.round(Number(minutes) || 0))
  const h = Math.floor(total / 60)
  const m = total % 60
  if (h === 0) return `${m}m`
  return m === 0 ? `${h}h` : `${h}h ${String(m).padStart(2, '0')}m`
}

/** 3725 seconds -> "01:02:05". */
export function clockLabel(seconds) {
  const total = Math.max(0, Math.floor(seconds))
  const h = Math.floor(total / 3600)
  const m = Math.floor((total % 3600) / 60)
  const s = total % 60
  return [h, m, s].map((part) => String(part).padStart(2, '0')).join(':')
}

export function timeLabel(iso, timeZone) {
  if (!iso) return '–'
  return new Intl.DateTimeFormat([], { hour: '2-digit', minute: '2-digit', hour12: false, timeZone }).format(new Date(iso))
}

/** "HH:MM" in a timezone, for filling a time input from an instant. */
export function timeInputValue(iso, timeZone) {
  if (!iso) return ''
  return new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone }).format(new Date(iso))
}

const parseDate = (date) => {
  const [y, m, d] = String(date).slice(0, 10).split('-').map(Number)
  return new Date(Date.UTC(y, m - 1, d))
}

export function dateLabel(date, options = { weekday: 'short', month: 'short', day: 'numeric' }) {
  return new Intl.DateTimeFormat([], { ...options, timeZone: 'UTC' }).format(parseDate(date))
}

export function monthLabel(month) {
  return new Intl.DateTimeFormat([], { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(parseDate(`${month}-01`))
}

export const toDateKey = (date) => `${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, '0')}-${String(date.getUTCDate()).padStart(2, '0')}`

export function addDays(date, days) {
  const next = parseDate(date)
  next.setUTCDate(next.getUTCDate() + days)
  return toDateKey(next)
}

export function shiftMonth(month, delta) {
  const [y, m] = month.split('-').map(Number)
  const next = new Date(Date.UTC(y, m - 1 + delta, 1))
  return `${next.getUTCFullYear()}-${String(next.getUTCMonth() + 1).padStart(2, '0')}`
}

/** Monday of the week that contains a date (ISO weeks). */
export function weekStart(date) {
  const day = parseDate(date)
  const iso = (day.getUTCDay() + 6) % 7
  return addDays(date, -iso)
}

export function monthRange(month) {
  const [y, m] = month.split('-').map(Number)
  return { from: `${month}-01`, to: toDateKey(new Date(Date.UTC(y, m, 0))) }
}

/** Today's date in a timezone, as YYYY-MM-DD. */
export function todayIn(timeZone) {
  return new Intl.DateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', day: '2-digit', timeZone }).format(new Date())
}

export function isoWeekday(date) {
  return ((parseDate(date).getUTCDay() + 6) % 7) + 1
}

/** One line that explains a day to the person looking at it. */
export function describeDay(day) {
  if (!day) return ''
  const r = day.record
  if (r) {
    const parts = []
    if (day.status === 'incomplete') parts.push('Not checked out: the day was closed automatically.')
    if (r.is_late) parts.push(`Arrived ${minutesLabel(r.late_minutes)} after the shift start.`)
    if (r.off_day_work) parts.push('Worked on a day off.')
    if (r.adjusted) parts.push('Adjusted by a correction or an administrator.')
    return parts.join(' ')
  }
  if (day.status === 'holiday') return day.holiday ?? 'Company holiday.'
  if (day.status === 'on_leave') return `Approved ${day.leave?.type ?? ''} leave${day.leave?.half_day ? ' (half day)' : ''}.`
  if (day.status === 'weekly_off') return 'Weekly off.'
  if (day.status === 'absent') return 'No attendance was recorded. If you worked, request a correction.'
  return ''
}

const EXTRA_STATUS = { pending: 'waiting for approval', approved: 'approved', rejected: 'not approved' }

// "2h overtime, waiting for approval": a day's time beyond the ordinary week, or null when there is none.
export function extraText(record) {
  if (!record?.extra_minutes) return null
  const kind = record.off_day_work ? 'day off' : 'overtime'
  return `${minutesLabel(record.extra_minutes)} ${kind}, ${EXTRA_STATUS[record.extra_status] ?? record.extra_status}`
}
