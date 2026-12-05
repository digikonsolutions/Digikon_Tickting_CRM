import { getTicketStatusLabel } from '../../lib/ticketStatus'

function formatMinutes(minutes) {
  const total = Number(minutes) || 0
  const hours = Math.floor(total / 60)
  const rest = total % 60
  if (!hours) return `${rest} min`
  return rest ? `${hours} h ${rest} min` : `${hours} h`
}

const CANCEL_CAUSES = {
  ticket: '',
  project: ' because the project was cancelled',
  assignment_ended: ' because the employee was released',
  employee_deactivated: ' because the employee is no longer available',
}

// One line for a ticket event ("Ada moved this to In review"). Also used to list a project's activity across tickets.
export function describeTimelineItem(item, viewerRole) {
  const actor = item.actor?.name ?? 'System'
  const payload = item.payload ?? {}

  switch (item.type) {
    case 'created':
      return `${actor} created this ticket`
    case 'status_changed':
      if (payload.to_label) return `${actor} moved this to ${payload.to_label}`
      return `${actor} moved this to ${getTicketStatusLabel(payload.to, viewerRole)}`
    case 'rescheduled':
      return payload.reason ?? 'Schedule recalculated'
    case 'hours_adjusted':
      return `${actor} changed the hours from ${payload.from} to ${payload.to}${payload.reason ? ` (${payload.reason})` : ''}`
    case 'reordered':
      return `${actor} changed this ticket's priority order`
    case 'cancelled':
      return `${actor} cancelled this ticket${CANCEL_CAUSES[payload.cause] ?? ''}`
    case 'updated': {
      const fields = Object.keys(payload.changes ?? {}).map((field) => field.replace(/_/g, ' '))
      return `${actor} updated ${fields.join(', ') || 'this ticket'}`
    }
    case 'attachment_added': {
      const count = (payload.files ?? []).length
      return `${actor} attached ${count} file${count === 1 ? '' : 's'}${item.visibility === 'internal' ? ' (internal)' : ''}`
    }
    case 'time_logged':
      return `${actor} logged ${formatMinutes(payload.minutes)}`
    case 'attachment_removed':
      return `${actor} removed ${payload.name ?? 'a file'}`
    case 'priority_changed':
      return `${actor} changed the priority to ${payload.to_label ?? payload.to}`
    case 'quote_sent':
      return 'A quote was sent'
    case 'quote_decided':
      return payload.accepted ? 'The quote was accepted' : 'The quote was declined'
    case 'quote_note':
      return 'Note on the quote answer'
    case 'reassigned':
      return `${actor} reassigned this ticket`
    case 'lent':
      return 'Someone else was brought in to help with this ticket'
    case 'returned':
      // Without hours it is a support ticket going back to the queue; with them, the end of a helper's turn.
      if (payload.hours !== undefined) return 'This ticket went back to the project employee'
      return `${actor} sent this back as not theirs${payload.reason ? `: ${payload.reason}` : ''}`
    case 'status_detail':
      return 'Internal note on the status change'
    case 'secret_flagged':
      return 'Possible password or key in the text: flagged for staff'
    case 'comment':
      return item.visibility === 'internal' ? `${actor} added an internal note` : `${actor} commented`
    default:
      return `${actor} made changes`
  }
}
