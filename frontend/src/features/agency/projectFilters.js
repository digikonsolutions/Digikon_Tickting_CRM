import { formatShortDate } from '../../lib/format'

// The Projects screen keeps its filters in the address bar, so a view can be bookmarked, saved or printed as it is.
export const FILTER_PARAMS = {
  status: 'status',
  health: 'health',
  client: 'client',
  employee: 'employee',
  deadline: 'deadline',
  from: 'from',
  to: 'to',
  createdFrom: 'cfrom',
  createdTo: 'cto',
  search: 'q',
  sort: 'sort',
  mine: 'mine',
}
export const FILTER_KEYS = Object.values(FILTER_PARAMS)

export function readFilters(params) {
  const filters = Object.fromEntries(Object.entries(FILTER_PARAMS).map(([key, param]) => [key, params.get(param) ?? '']))
  // Older links (the dashboard brief) say "overdue" for what is now called late.
  return { ...filters, health: filters.health === 'overdue' ? 'late' : filters.health, sort: filters.sort || 'newest' }
}

// What the API takes (listAgencyProjects, downloadAgencyProjects, getAgencyProjectsReport).
export function apiFilters(filters, { isOwner, isClient }) {
  return {
    status: filters.status || undefined,
    health: filters.health || undefined,
    search: filters.search || undefined,
    mine: isClient && filters.mine === '1' ? true : undefined,
    clientId: isOwner ? filters.client || undefined : undefined,
    employeeId: filters.employee || undefined,
    deadline: filters.deadline || undefined,
    dueFrom: filters.from || undefined,
    dueTo: filters.to || undefined,
    createdFrom: filters.createdFrom || undefined,
    createdTo: filters.createdTo || undefined,
    sort: filters.sort,
  }
}

export const STATUS_CHOICES = [
  { id: 'open', label: 'Active (scheduled or in progress)' },
  { id: 'scheduled', label: 'Scheduled' },
  { id: 'in_progress', label: 'In progress' },
  { id: 'completed', label: 'Delivered' },
  { id: 'cancelled', label: 'Cancelled' },
]

export const HEALTH_CHOICES = [
  { id: 'on_track', label: 'On track', dot: 'on_track' },
  { id: 'at_risk', label: 'At risk', dot: 'at_risk' },
  { id: 'late', label: 'Late', dot: 'late' },
  { id: 'attention', label: 'Needs attention (at risk or late)', dot: 'late' },
]

export const DEADLINE_CHOICES = [
  { id: 'overdue', label: 'Past due' },
  { id: 'this_week', label: 'Due in the next 7 days' },
  { id: 'later', label: 'Due later' },
  { id: 'none', label: 'No due date' },
]

export const SORTS = [
  { value: 'newest', label: 'Newest first' },
  { value: 'oldest', label: 'Oldest first' },
  { value: 'due', label: 'Due soonest' },
  { value: 'title', label: 'Name (A–Z)' },
]

// The tabs above the list: one click for the views an owner reaches for most. A view sets these keys and clears the rest.
const VIEW_KEYS = ['status', 'health', 'deadline', 'from', 'to']
export const VIEWS = [
  { id: 'all', label: 'All', set: {} },
  { id: 'attention', label: 'Needs attention', set: { health: 'attention' }, count: (s) => (s ? s.at_risk + s.late : null) },
  { id: 'active', label: 'Active', set: { status: 'open' }, count: (s) => s?.active },
  { id: 'week', label: 'Due this week', set: { deadline: 'this_week' }, count: (s) => s?.due_this_week },
  { id: 'delivered', label: 'Delivered', set: { status: 'completed' }, count: (s) => s?.completed },
  { id: 'cancelled', label: 'Cancelled', set: { status: 'cancelled' }, count: (s) => s?.cancelled },
]
export function viewPatch(view) {
  return Object.fromEntries(VIEW_KEYS.map((key) => [FILTER_PARAMS[key], view.set[key] ?? '']))
}
export function viewIsActive(view, filters) {
  return VIEW_KEYS.every((key) => (filters[key] || '') === (view.set[key] ?? ''))
}

const choiceLabel = (choices, id) => choices.find((choice) => choice.id === id)?.label
const range = (from, to) => [from && `from ${formatShortDate(from)}`, to && `to ${formatShortDate(to)}`].filter(Boolean).join(' ')

/** The filters in words, for the results line and the printed report: "At risk · Client: Acme · Due from Dec 1". */
export function describeFilters(filters, names = {}) {
  return [
    filters.status && choiceLabel(STATUS_CHOICES, filters.status),
    filters.health && choiceLabel(HEALTH_CHOICES, filters.health),
    filters.client && `Client: ${names.client ?? 'one client'}`,
    filters.employee && `Assigned to ${names.employee ?? 'one person'}`,
    filters.deadline && choiceLabel(DEADLINE_CHOICES, filters.deadline),
    (filters.from || filters.to) && `Due ${range(filters.from, filters.to)}`,
    (filters.createdFrom || filters.createdTo) && `Created ${range(filters.createdFrom, filters.createdTo)}`,
    filters.search && `Matching “${filters.search}”`,
    filters.mine === '1' && 'Created by me',
  ].filter(Boolean)
}

export const HEALTH_LABELS = { on_track: 'On track', at_risk: 'At risk', late: 'Late' }

const days = (n) => `${n} ${n === 1 ? 'day' : 'days'}`

/** One short line on why a project is on track, at risk or late: "2 days past the due date", "Due in 3 days, nothing booked". */
/** For a client the reason is told in terms of the planned date only: no booking or scheduling internals. */
export function clientHealthReason(health, project) {
  if (!health?.state) return healthReason(health, project)
  if (health.state === 'late') return health.days === 0 ? 'Due today' : `Planned date passed ${days(health.days)} ago`
  if (health.state === 'at_risk') return 'May finish after the planned date'
  return health.reason === 'no_due_date' ? 'No planned date yet' : health.days === 0 ? 'Due today' : `Planned in ${days(health.days)}`
}

export function healthReason(health, project) {
  if (!health?.state) return project.status === 'completed' ? (project.completed_at ? `Delivered ${formatShortDate(project.completed_at.slice(0, 10))}` : 'Delivered') : 'Cancelled'
  switch (health.reason) {
    case 'past_due': return health.days === 0 ? 'Due today, still open' : `${days(health.days)} past the due date`
    case 'booked_past_due': return `Work booked ${days(health.days)} past the due date`
    case 'not_booked': return health.days === 0 ? 'Due today, no work booked' : `Due in ${days(health.days)}, no work booked`
    case 'no_due_date': return 'No due date set'
    default: return health.days === 0 ? 'Due today, on schedule' : `Due in ${days(health.days)}, on schedule`
  }
}
