// Option list and form <-> API mapping for the Letters tab.

export const LETTER_TYPES = [
  { value: 'appointment-letter', label: 'Appointment letter' },
  { value: 'employment-contract', label: 'Employment contract' },
  // The first-day checklist needs no job or salary details, so it is never locked.
  { value: 'employee-onboarding', label: 'Employee onboarding', note: 'First-day steps: account, browser extension, attendance. Available at any time.', anytime: true },
]

const NUMBER_FIELDS = ['monthly_salary', 'weekly_hours', 'probation_months', 'notice_probation_days', 'notice_confirmed_days', 'annual_leave', 'casual_leave', 'sick_leave', 'non_solicit_months']

export const toForm = (details) => Object.fromEntries(Object.entries(details).map(([key, value]) => [key, value === null || value === undefined ? '' : String(value)]))

// Only changed fields are sent. A blank one goes as null (back to the company default). "100,000" is
// accepted for numbers; anything else that is not a number is sent as typed so the server can explain.
export function toPayload(form, saved) {
  const payload = {}
  for (const [key, value] of Object.entries(form)) {
    if (value === saved[key]) continue
    const text = value.trim()
    const digits = NUMBER_FIELDS.includes(key) ? text.replace(/[,\s]/g, '') : null
    if (text === '') payload[key] = null
    else if (digits !== null) payload[key] = /^\d+$/.test(digits) ? Number(digits) : text
    else payload[key] = text
  }
  return payload
}
