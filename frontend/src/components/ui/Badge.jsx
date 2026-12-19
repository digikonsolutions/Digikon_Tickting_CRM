import { TICKET_STATUSES } from '../../lib/ticketStatus'

// One status vocabulary for the whole app, in sentence case ("In progress", not "In Progress"), each with one colour.
// Ticket statuses come from lib/ticketStatus so a ticket reads the same in a badge, a filter and a stepper.
const TICKET_PRESETS = Object.fromEntries(Object.entries(TICKET_STATUSES).flatMap(([key, meta]) => [
  [key, [meta.label, meta.variant]],
  [key.replace(/_/g, ' '), [meta.label, meta.variant]],
]))

const PRESETS = {
  ...TICKET_PRESETS,
  new: ['New', 'info'],
  assigned: ['Assigned', 'primary'],
  scheduled: ['Scheduled', 'info'],
  completed: ['Completed', 'success'],
  active: ['Active', 'success'],
  inactive: ['Inactive', 'slate'],
  'waiting for agency': ['Waiting for agency', 'warning'],
  'waiting on you': ['Waiting on you', 'warning'],
  'qa review': ['QA review', 'violet'],
  resolved: ['Resolved', 'success'],
  closed: ['Closed', 'slate'],
  reopened: ['Reopened', 'orange'],
  low: ['Low', 'slate'],
  normal: ['Normal', 'info'],
  high: ['High', 'warning'],
  urgent: ['Urgent', 'danger'],
  on_track: ['On track', 'success'],
  'on track': ['On track', 'success'],
  at_risk: ['At risk', 'warning'],
  'at risk': ['At risk', 'warning'],
  overdue: ['Overdue', 'danger'],
  breached: ['Breached', 'danger'],
  paused: ['Paused', 'slate'],
}

export function Badge({ variant = 'slate', preset, status, children, className = '', ...props }) {
  const key = String(status ?? preset ?? '').toLowerCase().trim()
  const [presetLabel, presetVariant] = PRESETS[key] ?? []
  const resolvedLabel = children ?? presetLabel ?? (key ? key.replace(/_/g, ' ') : null)
  return (
    <span className={`ui-badge ui-badge-${presetVariant ?? variant} ${className}`.trim()} {...props}>
      {resolvedLabel}
    </span>
  )
}
