// How dates, times and numbers are written. The app's words are English everywhere, but the ORDER follows the reader's
// region: a browser set to Pakistan, the UK or Germany gets "17 Dec 2026" and 24-hour times, one set to the US gets
// "Dec 17, 2026". A person can pin a format on their profile; that choice is kept in this browser.

const STORAGE_KEY = 'ui:date-format'
const FALLBACK = 'en-US'

export const DATE_FORMAT_OPTIONS = Object.freeze([
  { value: 'auto', label: 'Automatic (from this browser)' },
  { value: 'en-GB', label: 'Day first: 17 Dec 2026, 14:30' },
  { value: 'en-US', label: 'Month first: Dec 17, 2026, 2:30 PM' },
])

let cached = null

function supported(locale) {
  try {
    return Intl.DateTimeFormat.supportedLocalesOf([locale]).length > 0
  } catch {
    return false
  }
}

// "ur-PK" -> "en-PK", "de" -> "en-DE" is not knowable without a region, so a bare language keeps the fallback.
function fromBrowser() {
  const languages = typeof navigator !== 'undefined' ? (navigator.languages?.length ? navigator.languages : [navigator.language]) : []
  for (const tag of languages) {
    if (!tag) continue
    if (/^en(-|$)/i.test(tag) && supported(tag)) return tag.includes('-') ? tag : FALLBACK
    const region = /-([A-Z]{2})\b/i.exec(tag)?.[1]
    if (region && supported(`en-${region.toUpperCase()}`)) return `en-${region.toUpperCase()}`
  }
  return FALLBACK
}

export function getDateFormatPreference() {
  try {
    const value = window.localStorage.getItem(STORAGE_KEY)
    return DATE_FORMAT_OPTIONS.some((option) => option.value === value) ? value : 'auto'
  } catch {
    return 'auto'
  }
}

export function setDateFormatPreference(value) {
  try {
    if (value === 'auto') window.localStorage.removeItem(STORAGE_KEY)
    else window.localStorage.setItem(STORAGE_KEY, value)
  } catch {
    // Nowhere to keep it; the automatic format stays.
  }
  cached = null
}

/** The locale every date, time and number in the app is formatted with. */
export function appLocale() {
  if (cached) return cached
  const preference = getDateFormatPreference()
  cached = preference !== 'auto' && supported(preference) ? preference : fromBrowser()
  return cached
}

/** The reader's own time zone, e.g. { id: 'Asia/Karachi', short: 'GMT+5' }. */
export function localTimeZone(date = new Date()) {
  let id = null
  try {
    id = Intl.DateTimeFormat().resolvedOptions().timeZone ?? null
  } catch {
    id = null
  }
  let short = ''
  try {
    short = new Intl.DateTimeFormat(appLocale(), { timeZoneName: 'short' }).formatToParts(date).find((part) => part.type === 'timeZoneName')?.value ?? ''
  } catch {
    short = ''
  }
  return { id, short }
}
