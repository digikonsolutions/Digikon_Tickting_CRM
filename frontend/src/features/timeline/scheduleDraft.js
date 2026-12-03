// The numbers behind the scheduling screen, kept apart from the markup. All sums are done in hundredths of an hour,
// as the server does, so 0.1 + 0.2 never reads as "over".
import { mondayOf, toDateStr } from '../../lib/format'

export const MIN_TICKET_HOURS = 0.25
export const MIN_REASON = 5
export const MAX_REASON = 500

const units = (value) => Math.round(Number(value || 0) * 100)
const total = (values) => values.reduce((sum, value) => sum + units(value), 0) / 100

/** The days that hold hours, oldest first: the full list the server expects. */
export function dayEntries(hours) {
  return Object.entries(hours)
    .filter(([, value]) => Number(value) > 0)
    .map(([date, value]) => ({ date, hours: Number(value) }))
    .sort((a, b) => a.date.localeCompare(b.date))
}

/** Everything the screen shows and sends, derived from the server's data and what the admin has typed. */
export function scheduleSummary(data, draft) {
  const { project, timeline, tickets, days } = data
  const entries = dayEntries(draft.hours)
  const saved = dayEntries(Object.fromEntries(days.map((day) => [day.date, day.hours])))
  const daysDirty = timeline.can_edit_days && (JSON.stringify(entries) !== JSON.stringify(saved) || draft.dueDate !== (project.due_date ?? ''))
  const planned = total(entries.map((entry) => entry.hours))
  // Before any day is planned the project still has the agency's estimate to work against.
  const projectTotal = daysDirty || (timeline.can_edit_days && entries.length > 0) ? planned : Number(project.hours.total)

  const rows = tickets.filter((ticket) => ticket.status !== 'cancelled').map((ticket) => {
    const value = draft.ticketHours[ticket.id] ?? String(ticket.estimated_hours)
    const closed = ticket.status === 'done'
    const changed = !closed && (value === '' || units(value) !== units(ticket.estimated_hours))
    const logged = Number(ticket.logged_hours ?? 0)
    let problem = null
    if (changed && Number(value) < MIN_TICKET_HOURS) problem = `At least ${MIN_TICKET_HOURS} h`
    else if (changed && units(value) < units(logged)) problem = `${logged} h are already logged`
    return { ...ticket, value, closed, changed, logged, problem }
  })
  const ticketChanges = rows.filter((row) => row.changed).map((row) => ({ id: row.id, hours: Number(row.value) }))
  const inTickets = total(rows.map((row) => row.value))
  const remaining = (units(projectTotal) - units(inTickets)) / 100
  const dirty = daysDirty || ticketChanges.length > 0
  const over = remaining < 0 && rows.some((row) => !row.closed)

  let blocker = null
  if (daysDirty && entries.length === 0) blocker = 'Plan hours on at least one day.'
  else if (rows.some((row) => row.problem)) blocker = 'Fix the ticket hours marked in red.'
  else if (dirty && over) blocker = `Tickets are ${-remaining} h over the total. Lower ticket hours or plan more days.`
  else if (ticketChanges.length > 0 && draft.note.trim().length < MIN_REASON) blocker = 'Add a short reason for the ticket hour changes.'

  return { entries, daysDirty, planned, projectTotal, rows, ticketChanges, inTickets, remaining, over, dirty, blocker }
}

/**
 * Monday-to-Saturday rows. A day is listed up to the due date, or when it holds hours; weeks that are over and empty
 * are left out. Sundays are never shown.
 */
export function planWeeks(days, hours, dueDate) {
  const weeks = []
  days.forEach((day) => {
    const date = new Date(`${day.date}T00:00:00`)
    const filled = Number(hours[day.date] || 0) > 0 || day.hours > 0
    if (date.getDay() === 0 || (dueDate && day.date > dueDate && !filled)) return
    // Local dates throughout: toISOString() would shift the key back a day east of UTC.
    const key = toDateStr(mondayOf(day.date))
    let week = weeks.find((item) => item.key === key)
    if (!week) { week = { key, days: [] }; weeks.push(week) }
    week.days.push(day)
  })
  return weeks.filter((week) => week.days.some((day) => !day.past || day.hours > 0))
}
