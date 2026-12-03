// Sundays are never working days, so a project cannot start or be due on one. A native date input cannot grey out a
// weekday, so the date is checked as it changes: the browser's own validation message blocks the form until it is fixed.
export const SUNDAY_MESSAGE = 'Sundays are not working days. Pick Monday to Saturday.'

export const isSunday = (dateStr) => Boolean(dateStr) && new Date(`${dateStr}T00:00:00`).getDay() === 0

// onChange helper for a date input: marks the field invalid on a Sunday (and says so), then passes the event on.
export function guardSunday(event, next) {
  const input = event.target
  const sunday = isSunday(input.value)
  input.setCustomValidity(sunday ? SUNDAY_MESSAGE : '')
  if (sunday) input.reportValidity()
  next?.(event)
}
