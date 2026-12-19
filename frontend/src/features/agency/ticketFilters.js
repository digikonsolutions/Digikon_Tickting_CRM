import { formatShortDate } from '../../lib/format'

// The Tickets screen keeps its filters in the address bar, like Projects, so a view can be bookmarked, saved or printed as it is.
// The first six keys are the older links ("?waiting=you", "?project=4") and keep working.
export const TICKET_PARAMS = {
  search: 'q',
  status: 'status',
  priority: 'priority',
  project: 'project',
  client: 'client',
  waiting: 'waiting',
  health: 'health',
  employee: 'employee',
  deadline: 'deadline',
  from: 'from',
  to: 'to',
  createdFrom: 'cfrom',
  createdTo: 'cto',
  sort: 'sort',
}
export const TICKET_FILTER_KEYS = Object.values(TICKET_PARAMS)

export function readTicketFilters(params) {
  const filters = Object.fromEntries(Object.entries(TICKET_PARAMS).map(([key, param]) => [key, params.get(param) ?? '']))
  return { ...filters, sort: filters.sort || 'updated' }
}

/** What the API takes (the list and the download), as a query string. A client has no schedule, client or person filters. */
export function ticketQuery(filters, { isOwner }) {
  const query = new URLSearchParams()
  const set = (name, value) => { if (value) query.set(name, value) }
  set('search', filters.search)
  set('status', filters.status)
  set('priority', filters.priority)
  set('project_id', filters.project)
  set('waiting', filters.waiting)
  set('deadline', filters.deadline)
  set('due_from', filters.from)
  set('due_to', filters.to)
  set('created_from', filters.createdFrom)
  set('created_to', filters.createdTo)
  if (filters.sort && filters.sort !== 'updated') set('sort', filters.sort)
  if (isOwner) {
    set('client_id', filters.client)
    set('employee_id', filters.employee)
    set('health', filters.health)
  }
  return query
}

export const STATUS_CHOICES = [
  { id: 'open', label: 'Open (not done or cancelled)' },
  { id: 'todo', label: 'To do' },
  { id: 'in_progress', label: 'In progress' },
  { id: 'in_review', label: 'In review' },
  { id: 'waiting_on_client', label: 'Waiting on you' },
  { id: 'changes_requested', label: 'Changes requested' },
  { id: 'blocked', label: 'Blocked' },
  { id: 'done', label: 'Done' },
  { id: 'cancelled', label: 'Cancelled' },
]

export const HEALTH_CHOICES = [
  { id: 'on_track', label: 'On track', dot: 'on_track' },
  { id: 'at_risk', label: 'At risk', dot: 'at_risk' },
  { id: 'late', label: 'Late', dot: 'late' },
  { id: 'stuck', label: 'Stuck', dot: 'stuck' },
  { id: 'attention', label: 'Needs attention (late, stuck or at risk)', dot: 'late' },
]
export const HEALTH_LABELS = { on_track: 'On track', at_risk: 'At risk', late: 'Late', stuck: 'Stuck' }

export const DEADLINE_CHOICES = [
  { id: 'overdue', label: 'Past due' },
  { id: 'today', label: 'Due today' },
  { id: 'this_week', label: 'Due in the next 7 days' },
  { id: 'later', label: 'Due later' },
  { id: 'none', label: 'No due date' },
]

export const SORTS = [
  { value: 'updated', label: 'Recently updated' },
  { value: 'due', label: 'Due soonest' },
  { value: 'oldest', label: 'Oldest first' },
  { value: 'title', label: 'Title (A–Z)' },
]

// The tabs above the list: one click for the cuts an owner reaches for most. A view sets these keys and clears the rest.
const VIEW_KEYS = ['status', 'health', 'waiting', 'deadline', 'from', 'to']
export function ticketViews(isOwner) {
  return [
    { id: 'all', label: 'All', set: {}, count: (s) => s?.total },
    { id: 'waiting', label: 'Waiting on you', set: { waiting: 'you' }, count: (s) => s?.waiting, alert: true },
    { id: 'late', label: 'Overdue', set: isOwner ? { health: 'late' } : { deadline: 'overdue' }, count: (s) => s?.late, alert: true },
    ...(isOwner ? [{ id: 'stuck', label: 'Stuck', set: { health: 'stuck' }, count: (s) => s?.stuck, alert: true }] : []),
    { id: 'week', label: 'Due this week', set: { deadline: 'this_week' }, count: (s) => s?.due_this_week },
    { id: 'done', label: 'Done', set: { status: 'done' }, count: (s) => s?.done },
  ]
}
export function viewPatch(view) {
  return Object.fromEntries(VIEW_KEYS.map((key) => [TICKET_PARAMS[key], view.set[key] ?? '']))
}
export function viewIsActive(view, filters) {
  return VIEW_KEYS.every((key) => (filters[key] || '') === (view.set[key] ?? ''))
}

const choiceLabel = (choices, id) => choices.find((choice) => choice.id === id)?.label
const range = (from, to) => [from && `from ${formatShortDate(from)}`, to && `to ${formatShortDate(to)}`].filter(Boolean).join(' ')
const capital = (value) => (value ? value[0].toUpperCase() + value.slice(1) : value)

/** The filters in words, for the results line and the printed report: "Stuck · Client: Acme · Due from Dec 1". */
export function describeTicketFilters(filters, names = {}) {
  return [
    filters.status && choiceLabel(STATUS_CHOICES, filters.status),
    filters.waiting === 'you' && 'Waiting on you',
    filters.health && choiceLabel(HEALTH_CHOICES, filters.health),
    filters.priority && `${capital(filters.priority)} priority`,
    filters.project && `Project: ${names.project ?? 'one project'}`,
    filters.client && `Client: ${names.client ?? 'one client'}`,
    filters.employee && `Assigned to ${names.employee ?? 'one person'}`,
    filters.deadline && choiceLabel(DEADLINE_CHOICES, filters.deadline),
    (filters.from || filters.to) && `Due ${range(filters.from, filters.to)}`,
    (filters.createdFrom || filters.createdTo) && `Created ${range(filters.createdFrom, filters.createdTo)}`,
    filters.search && `Matching “${filters.search}”`,
  ].filter(Boolean)
}

const days = (n) => `${n} ${n === 1 ? 'day' : 'days'}`

/** One short line on why a ticket is on track, at risk, stuck or late: "3 days past the due date", "No update for 9 days". */
export function ticketHealthReason(health) {
  if (!health?.state) return health?.reason === 'cancelled' ? 'Cancelled' : 'Done'
  switch (health.reason) {
    case 'past_due': return health.days === 0 ? 'Due today, still open' : `${days(health.days)} past the due date`
    case 'stuck': return `No update for ${days(health.days)}`
    case 'due_soon_not_started': return health.days === 0 ? 'Due today, not started' : `Due in ${days(health.days)}, not started`
    case 'hours_nearly_used': return `${health.percent}% of the estimated hours used`
    case 'waiting_on_you': return health.days ? `Waiting on you for ${days(health.days)}` : 'Waiting on you since today'
    case 'no_due_date': return 'No due date set'
    case 'on_schedule': return health.days === 0 ? 'Due today' : `Due in ${days(health.days)}`
    default: return ''
  }
}
