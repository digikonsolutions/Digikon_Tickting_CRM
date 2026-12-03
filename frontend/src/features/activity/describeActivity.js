import { getTicketStatusLabel } from '../../lib/ticketStatus'

export const EVENT_TYPES = [
  ['', 'All events'],
  ['login', 'Sign-ins'],
  ['logout', 'Sign-outs'],
  ['session_start', 'Session starts'],
  ['session_end', 'Session ends'],
  ['ticket_status_changed', 'Ticket status changes'],
  ['ticket_comment_added', 'Ticket comments'],
  ['project_status_changed', 'Project status changes'],
  ['idle_detected', 'Idle periods'],
]

export const ACTIVITY_ICONS = {
  login: 'user', logout: 'logout', session_start: 'clock', session_end: 'clock',
  ticket_status_changed: 'arrow', ticket_comment_added: 'chat', project_status_changed: 'briefcase', idle_detected: 'alert',
}

const END_REASONS = { logout: 'signed out', timeout: 'no activity', superseded: 'signed in again' }

/** One recorded work event in plain words. */
export function describeActivity(event) {
  const meta = event.metadata ?? {}
  const status = (value) => getTicketStatusLabel(value) ?? value
  switch (event.event_type) {
    case 'login': return 'Signed in'
    case 'logout': return 'Signed out'
    case 'session_start': return 'Work session started'
    case 'session_end': return `Work session ended (${END_REASONS[meta.reason] ?? meta.reason ?? 'closed'})`
    case 'ticket_status_changed': return `Moved ${meta.ticket_key ?? 'a ticket'} from ${status(meta.from)} to ${status(meta.to)}`
    case 'ticket_comment_added': return `${meta.internal ? 'Added an internal note on' : 'Commented on'} ${meta.ticket_key ?? 'a ticket'}`
    case 'project_status_changed': return `Project ${meta.project_title ?? ''} moved from ${meta.from} to ${meta.to}`.replace('  ', ' ')
    case 'idle_detected': return `No activity for ${meta.idle_after_minutes ?? 'several'} minutes`
    default: return event.event_type
  }
}
