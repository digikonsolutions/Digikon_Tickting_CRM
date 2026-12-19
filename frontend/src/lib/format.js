import { AT_RISK_DAYS } from './constants'
import { appLocale } from './locale'

// All date strings are `YYYY-MM-DD` and are parsed as LOCAL dates.
// Never use `new Date('2026-11-14')`: that is parsed as UTC and shifts by timezone.

const MS_PER_DAY = 86400000
// Work that is not finished yet: a due date on it can be close or missed.
const OPEN_STATUSES = ['scheduled', 'in_progress', 'todo', 'in_review', 'blocked', 'waiting_on_client', 'changes_requested']

// pluralize(1, 'agency') -> "agency"; pluralize(4, 'agency') -> "agencies"; pass `plural` for irregular nouns.
export function pluralize(count, noun, plural) {
  if (count === 1) return noun
  if (plural) return plural
  return /[^aeiou]y$/i.test(noun) ? `${noun.slice(0, -1)}ies` : `${noun}s`
}

function parseLocal(dateStr) {
  if (typeof dateStr !== 'string') return null
  const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(dateStr)
  if (!match) return null
  return new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]))
}

export function toDateStr(date) {
  const y = date.getFullYear()
  const m = String(date.getMonth() + 1).padStart(2, '0')
  const d = String(date.getDate()).padStart(2, '0')
  return `${y}-${m}-${d}`
}

export function todayStr() {
  return toDateStr(new Date())
}

// Monday (as a local Date) of the week containing `dateStr`, or of the current week.
export function mondayOf(dateStr) {
  const d = (dateStr && parseLocal(dateStr)) || parseLocal(todayStr())
  const dayOfWeek = d.getDay() || 7
  d.setDate(d.getDate() - dayOfWeek + 1)
  return d
}

// Today as `YYYY-MM-DD` in a given IANA timezone (the app's, from the API), not the browser's or UTC.
export function todayIn(timezone) {
  if (!timezone) return todayStr()
  try {
    const parts = new Intl.DateTimeFormat('en-CA', { timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date())
    const get = (type) => parts.find((part) => part.type === type)?.value
    return `${get('year')}-${get('month')}-${get('day')}`
  } catch {
    return todayStr()
  }
}

// Whole days from `from` to `to` (negative when `to` is earlier). Both are `YYYY-MM-DD`.
export function daysBetween(from, to) {
  const a = parseLocal(from)
  const b = parseLocal(to)
  if (!a || !b) return null
  return Math.round((b - a) / MS_PER_DAY)
}

// ISO weekday of a `YYYY-MM-DD` date: 1 = Monday ... 7 = Sunday.
export function isoWeekday(dateStr) {
  const date = parseLocal(dateStr)
  return date ? (date.getDay() || 7) : null
}

// "Mon" for a `YYYY-MM-DD` date.
export function weekdayLabel(dateStr) {
  const date = parseLocal(dateStr)
  return date ? new Intl.DateTimeFormat(appLocale(), { weekday: 'short' }).format(date) : ''
}

// "Week of Dec 7, 2026" for the Monday of a week.
export function formatWeekOf(mondayStr) {
  const date = parseLocal(mondayStr)
  return date ? `Week of ${new Intl.DateTimeFormat(appLocale(), { month: 'short', day: 'numeric', year: 'numeric' }).format(date)}` : ''
}

// `YYYY-MM-DD` shifted by `days` (may be negative).
export function addDays(dateStr, days) {
  const d = parseLocal(dateStr)
  d.setDate(d.getDate() + days)
  return toDateStr(d)
}

function shortDate(date, { weekday }) {
  const options = { month: 'short', day: 'numeric' }
  if (weekday) options.weekday = 'short'
  if (date.getFullYear() !== new Date().getFullYear()) options.year = 'numeric'
  return new Intl.DateTimeFormat(appLocale(), options).format(date)
}

// "Fri, Nov 14"; the year is added only when it is not the current year.
export function formatDate(dateStr) {
  const date = parseLocal(dateStr)
  return date ? shortDate(date, { weekday: true }) : '—'
}

// "Nov 21" (no weekday); the year is added only when it is not the current year.
export function formatShortDate(dateStr) {
  const date = parseLocal(dateStr)
  return date ? shortDate(date, { weekday: false }) : '—'
}

// "Nov 10 – Nov 14"
export function formatDateRange(start, due) {
  const startDate = parseLocal(start)
  const dueDate = parseLocal(due)
  if (startDate && dueDate) return `${shortDate(startDate, {})} – ${shortDate(dueDate, {})}`
  if (startDate || dueDate) return shortDate(startDate ?? dueDate, {})
  return '—'
}

// 6 -> "6 h", 6.5 -> "6.5 h", "6.00" -> "6 h", null/NaN -> "—"
export function formatHours(value) {
  if (value === null || value === undefined || value === '') return '—'
  const number = Number(value)
  if (!Number.isFinite(number)) return '—'
  return `${Number(number.toFixed(2))} h`
}

// The hours a project has to work with: the planned total, else the agency's estimate. Null while nobody has said.
export function projectHoursTotal(project) {
  const total = Number(project?.hours?.total ?? project?.planned_hours ?? project?.estimated_hours)
  return total > 0 ? total : null
}

// "3 h of 8 h", or only "3 h logged" while there is nothing to measure against: never "3 h of 0 h".
export function formatHoursOf(part, total, { between = ' of ', alone = ' logged' } = {}) {
  return Number(total) > 0 ? `${formatHours(part)}${between}${formatHours(total)}` : `${formatHours(part)}${alone}`
}

function plural(count, word) {
  return `${count} ${word}${count === 1 ? '' : 's'}`
}

// { label, tone } where tone is 'danger' | 'warning' | 'neutral'.
// `todayDate` (YYYY-MM-DD) lets a caller use the app's own "today" from the API instead of the browser's.
export function getDueInfo(dueDateStr, status, todayDate = todayStr()) {
  const due = parseLocal(dueDateStr)
  if (!due) return { label: 'No due date', tone: 'neutral' }
  if (!OPEN_STATUSES.includes(status)) return { label: formatDate(dueDateStr), tone: 'neutral' }

  const today = parseLocal(todayDate)
  const days = Math.round((due - today) / MS_PER_DAY)
  if (days < 0) return { label: `${plural(-days, 'day')} overdue`, tone: 'danger' }
  if (days === 0) return { label: 'Due today', tone: 'warning' }
  if (days <= AT_RISK_DAYS) return { label: `Due in ${plural(days, 'day')}`, tone: 'warning' }
  if (days <= 14) return { label: `Due in ${plural(days, 'day')}`, tone: 'neutral' }
  return { label: `Due ${formatDate(dueDateStr)}`, tone: 'neutral' }
}

// "3/5 tickets done" from a project payload's ticket progress fields.
export function formatTicketProgress(project) {
  const total = Number(project?.tickets_total)
  if (!Number.isFinite(total) || total <= 0) return 'No tickets yet'
  return `${Number(project.tickets_done) || 0}/${total} ticket${total === 1 ? '' : 's'} done`
}

// Full local date and time with the reader's time zone: "Fri, Nov 14, 3:05 PM GMT+5" or "Fri 14 Nov, 15:05 GMT+5".
// People in different countries read the same timestamp, so the zone is always written out.
export function formatDateTime(value) {
  const date = value ? new Date(value) : null
  if (!date || Number.isNaN(date.getTime())) return ''
  const options = { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZoneName: 'short' }
  if (date.getFullYear() !== new Date().getFullYear()) options.year = 'numeric'
  return new Intl.DateTimeFormat(appLocale(), options).format(date)
}

// "$1,200", "€99.50", "PKR 46,000.00" in the reader's number format. Whole amounts drop the cents unless `cents` is
// set. An unknown currency code falls back to "XYZ 1,200" instead of failing.
export function formatMoney(amount, currency, { cents = null } = {}) {
  if (amount === null || amount === undefined || amount === '') return '—'
  const number = Number(amount)
  if (!Number.isFinite(number)) return '—'
  const digits = (cents ?? !Number.isInteger(number)) ? 2 : 0
  try {
    return new Intl.NumberFormat(appLocale(), { style: 'currency', currency: String(currency || 'USD').toUpperCase(), minimumFractionDigits: digits, maximumFractionDigits: digits }).format(number)
  } catch {
    return `${currency ?? ''} ${number.toLocaleString(appLocale(), { minimumFractionDigits: digits, maximumFractionDigits: digits })}`.trim()
  }
}

// "just now", "5 min ago", "3 h ago", "yesterday", otherwise the date. `value` is an ISO timestamp.
export function formatRelativeTime(value, now = new Date()) {
  const date = value ? new Date(value) : null
  if (!date || Number.isNaN(date.getTime())) return ''
  const seconds = Math.floor((now - date) / 1000)
  if (seconds < 60) return 'just now'
  const minutes = Math.floor(seconds / 60)
  if (minutes < 60) return `${minutes} min ago`
  const dateStr = toDateStr(date)
  if (dateStr === toDateStr(now)) return `${Math.floor(minutes / 60)} h ago`
  const yesterday = new Date(now)
  yesterday.setDate(yesterday.getDate() - 1)
  if (dateStr === toDateStr(yesterday)) return 'yesterday'
  return formatDate(dateStr)
}

// How long ago an ISO timestamp was, in coarse units: "less than an hour", "3 hours", "2 days".
export function formatElapsed(value, now = new Date()) {
  const date = value ? new Date(value) : null
  if (!date || Number.isNaN(date.getTime())) return ''
  const hours = Math.floor((now - date) / 3600000)
  if (hours < 1) return 'less than an hour'
  if (hours < 24) return `${hours} hour${hours === 1 ? '' : 's'}`
  const days = Math.floor(hours / 24)
  return `${days} day${days === 1 ? '' : 's'}`
}
