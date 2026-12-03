export const STATUSES = [['todo', 'To do'], ['in_progress', 'In progress'], ['in_review', 'In review'], ['blocked', 'Blocked'], ['done', 'Done']]
export const PRIORITIES = [['low', 'Low'], ['normal', 'Normal'], ['high', 'High'], ['urgent', 'Urgent']]
export const REPEATS = [['daily', 'Every working day'], ['weekly', 'Every week'], ['two_weeks', 'Every two weeks'], ['monthly', 'Every month']]
export const repeatLabel = (key) => REPEATS.find(([value]) => value === key)?.[1] ?? key
export const STANDINGS = { admin: 'Admin', lead: 'Team lead', member: 'Member' }

export const taskLink = (spaceId, taskId) => `/team/spaces/${spaceId}?task=${taskId}`
// Snapshots and browser activity, on the administrator's history screen.
export const taskRecordsLink = (taskId) => `/admin/history?team_task_id=${taskId}`
export const personRecordsLink = (userId, from, to) => `/admin/history?team_person=${userId}&from=${from}&to=${to}`

export const statusLabel = (key) => STATUSES.find(([value]) => value === key)?.[1] ?? key

/** Today as YYYY-MM-DD in the viewer's own time, so a due date turns overdue at their midnight. */
export function today(offsetDays = 0) {
  const date = new Date()
  date.setDate(date.getDate() + offsetDays)
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
}

export const shiftMonth = (month, by) => new Date(Date.UTC(Number(month.slice(0, 4)), Number(month.slice(5, 7)) - 1 + by, 1)).toISOString().slice(0, 7)

/** The days a month's calendar shows: whole weeks, Monday first, as YYYY-MM-DD. */
export function calendarWeeks(month) {
  const year = Number(month.slice(0, 4))
  const index = Number(month.slice(5, 7)) - 1
  const lead = (new Date(Date.UTC(year, index, 1)).getUTCDay() + 6) % 7
  const length = new Date(Date.UTC(year, index + 1, 0)).getUTCDate()
  return Array.from({ length: Math.ceil((lead + length) / 7) * 7 }, (_, i) => new Date(Date.UTC(year, index, 1 - lead + i)).toISOString().slice(0, 10))
}

export const isOverdue = (task) => Boolean(task.due_date) && task.status !== 'done' && task.due_date < today()

export const openSubtasks = (task) => task.subtasks_total - task.subtasks_done

export const NO_FILTERS = Object.freeze({ list: 'all', status: 'open', assignee: 'all', priority: 'all', kind: 'all', tag: 'all', due: 'all' })

function dueMatches(task, due) {
  if (due === 'all') return true
  if (due === 'none') return !task.due_date
  if (due === 'overdue') return isOverdue(task)
  if (!task.due_date) return false
  return due === 'today' ? task.due_date === today() : task.due_date >= today() && task.due_date <= today(7)
}

/** The rows of the list view. A task also shows for a person who only holds one of its subtasks. */
export function filterTasks(tasks, filters, userId) {
  const holders = (task) => [...task.assignees, ...(task.subtasks ?? []).flatMap((sub) => sub.assignees)].map((person) => person.id)
  return tasks.filter((task) => {
    if (filters.list !== 'all' && String(task.list_id) !== filters.list) return false
    if (filters.status === 'open' ? task.status === 'done' : filters.status !== 'all' && task.status !== filters.status) return false
    if (filters.assignee === 'none' && task.assignees.length > 0) return false
    if (filters.assignee === 'me' && !holders(task).includes(userId)) return false
    if (!['all', 'none', 'me'].includes(filters.assignee) && !holders(task).includes(Number(filters.assignee))) return false
    if (filters.priority !== 'all' && task.priority !== filters.priority) return false
    if (filters.kind !== 'all' && String(task.kind?.id ?? '') !== filters.kind) return false
    if (filters.tag !== 'all' && !task.tags?.includes(filters.tag)) return false
    return dueMatches(task, filters.due)
  })
}

const text = (value) => (value === null || value === undefined ? '' : String(value))

const words = (value) => value.split(',').map((word) => word.trim()).filter(Boolean)

export function formatSize(bytes) {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`
}

export function toDraft(task) {
  return {
    title: task.title,
    description: text(task.description),
    status: task.status,
    blocked_reason: text(task.blocked_reason),
    priority: task.priority,
    team_kind_id: text(task.kind?.id),
    team_list_id: text(task.list_id),
    start_date: text(task.start_date),
    due_date: text(task.due_date),
    repeat_every: text(task.repeat_every),
    estimate_hours: text(task.estimate_hours),
    tags: (task.tags ?? []).join(', '),
    assignee_ids: task.assignees.map((person) => person.id).sort((a, b) => a - b),
  }
}

/** Only what the person changed is sent, so saving never overwrites a colleague's change to another field. */
export function draftChanges(before, after) {
  const changes = {}
  for (const [key, value] of Object.entries(after)) {
    if (JSON.stringify(value) === JSON.stringify(before[key])) continue
    if (key === 'assignee_ids' || key === 'title' || key === 'status' || key === 'priority') changes[key] = value
    else if (key === 'tags') changes[key] = words(value)
    else if (key === 'team_kind_id' || key === 'team_list_id') changes[key] = value === '' ? null : Number(value)
    else if (key === 'estimate_hours') changes[key] = value === '' ? null : Number(value)
    else changes[key] = value === '' ? null : value
  }
  if (changes.status === 'blocked') changes.blocked_reason = after.blocked_reason || null
  return changes
}
