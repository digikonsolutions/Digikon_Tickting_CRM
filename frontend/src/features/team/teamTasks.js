export const STATUSES = [['todo', 'To do'], ['in_progress', 'In progress'], ['in_review', 'In review'], ['blocked', 'Blocked'], ['done', 'Done']]
export const PRIORITIES = [['low', 'Low'], ['normal', 'Normal'], ['high', 'High'], ['urgent', 'Urgent']]
export const REPEATS = [['daily', 'Every working day'], ['weekly', 'Every week'], ['two_weeks', 'Every two weeks'], ['monthly', 'Every month']]
export const repeatLabel = (key) => REPEATS.find(([value]) => value === key)?.[1] ?? key
export const FIELD_TYPES = [['text', 'Text'], ['number', 'Number'], ['date', 'Date'], ['choice', 'Choice']]
export const TRIGGERS = [['created', 'a task is created'], ['in_progress', 'a task moves to In progress'], ['in_review', 'a task moves to In review'], ['blocked', 'a task is blocked'], ['done', 'a task is done']]

export function ruleText(rule, members) {
  const value = rule.action_value
  const then = {
    assign: `assign ${members.find((person) => String(person.id) === value)?.name ?? 'someone who has left'}`,
    priority: `set the priority to ${PRIORITIES.find(([key]) => key === value)?.[1] ?? value}`,
    tag: `add the tag ${value}`,
    checklist: `add “${value}” to the checklist`,
    tell_leads: 'tell the department leads',
  }[rule.action]
  return `When ${TRIGGERS.find(([key]) => key === rule.trigger)?.[1] ?? rule.trigger}, ${then}`
}

// A status choice is a status ("done"), or a space's own step inside one ("in_review:7").
export const baseOf = (value) => value.split(':')[0]
export const statusValue = (task) => (task.step ? `${task.status}:${task.step.id}` : task.status)
export const statusChange = (value) => (value.includes(':') ? { team_status_id: Number(value.split(':')[1]) } : { status: value })
/** The steps a task may use: the department's own, and those of its list. */
export const stepsFor = (steps = [], listId) => steps.filter((step) => !step.team_list_id || step.team_list_id === listId)
export const statusOptions = (steps = []) => STATUSES.flatMap(([key, label]) => [[key, label], ...steps.filter((step) => step.base === key).map((step) => [`${key}:${step.id}`, step.name])])

export const STANDINGS = { admin: 'Admin', lead: 'Department lead', member: 'Member' }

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

export const addDays = (date, count) => new Date(Date.parse(`${date}T00:00:00Z`) + count * 86400000).toISOString().slice(0, 10)
export const daysBetween = (from, to) => Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86400000)
export const weekStart = (date) => addDays(date, -((new Date(`${date}T00:00:00Z`).getUTCDay() + 6) % 7))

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

export const words = (value) => value.split(',').map((word) => word.trim()).filter(Boolean)

export function formatSize(bytes) {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`
}

export function toDraft(task) {
  return {
    title: task.title,
    description: text(task.description),
    status: statusValue(task),
    fields: { ...task.fields },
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
    assignee_roles: Object.fromEntries(task.assignees.map((person) => [person.id, person.role ?? ''])),
    reviewer_id: text(task.reviewer?.id),
    acceptance_criteria: text(task.acceptance_criteria),
    required_skills: (task.required_skills ?? []).join(', '),
  }
}

/** Only what the person changed is sent, so saving never overwrites a colleague's change to another field. */
export function draftChanges(before, after) {
  const changes = {}
  for (const [key, value] of Object.entries(after)) {
    if (JSON.stringify(value) === JSON.stringify(before[key])) continue
    if (key === 'assignee_ids' || key === 'title' || key === 'status' || key === 'priority') changes[key] = value
    else if (key === 'assignee_roles') {
      const moved = Object.entries(value).filter(([id, role]) => (role ?? '') !== (before.assignee_roles?.[id] ?? '') && (before.assignee_ids ?? []).concat(after.assignee_ids ?? []).includes(Number(id)))
      if (moved.length > 0) changes[key] = Object.fromEntries(moved)
    }
    else if (key === 'tags' || key === 'required_skills') changes[key] = words(value)
    else if (key === 'fields') {
      const ids = new Set([...Object.keys(before.fields ?? {}), ...Object.keys(value)])
      changes.fields = Object.fromEntries([...ids].filter((id) => (value[id] ?? '') !== (before.fields?.[id] ?? '')).map((id) => [id, value[id] ?? '']))
    }
    else if (key === 'team_kind_id' || key === 'team_list_id' || key === 'reviewer_id') changes[key] = value === '' ? null : Number(value)
    else if (key === 'estimate_hours') changes[key] = value === '' ? null : Number(value)
    else changes[key] = value === '' ? null : value
  }
  const blocked = baseOf(after.status) === 'blocked'
  if (changes.status !== undefined) {
    const choice = statusChange(changes.status)
    delete changes.status
    Object.assign(changes, choice)
    if (blocked) changes.blocked_reason = after.blocked_reason || null
  }
  return changes
}

/** Days off (approved leave or a company holiday) that lowered what someone can take on in the next 7 days. */
export const awayText = (days) => (days > 0 ? `${days} ${days === 1 ? 'day' : 'days'} off in the next 7` : '')

/** Roles worth suggesting; anything can be typed. */
export const ROLE_SUGGESTIONS = ['Frontend developer', 'Backend developer', 'Full-stack developer', 'UI/UX designer', 'Graphic designer', 'QA tester', 'Project manager', 'Content writer', 'Ads specialist', 'SEO specialist', 'GoHighLevel specialist', 'Reviewer']

const roundTenth = (value) => Math.round(value * 10) / 10

/** One person's week in the numbers every load screen uses. Somebody away all week with work still planned is over, not idle. */
export function loadOf(row) {
  const capacity = row.capacity_hours ?? 0
  const planned = row.estimated_hours ?? 0
  const percent = capacity > 0 ? Math.round((planned / capacity) * 100) : planned > 0 ? 999 : 0
  const away = capacity <= 0 && planned <= 0
  const level = away ? 'away' : percent > 100 ? 'over' : percent >= 80 ? 'near' : 'ok'
  return { ...row, percent, away, level, free: roundTenth(Math.max(0, capacity - planned)), over: roundTenth(Math.max(0, planned - capacity)) }
}

/** One person's today: the hours they can work, what they have logged, and what is left. Nothing about the rest of the week. */
export function todayOf(row) {
  const can = row.today_hours ?? 0
  const logged = roundTenth((row.today_minutes ?? 0) / 60)
  const left = roundTenth(Math.max(0, can - logged))
  const state = row.working_on ? 'working' : can <= 0 ? 'off' : left <= 0 ? 'full' : 'free'
  return { ...row, can, logged, left, state }
}

/** Whether `taker` is in a department where `giver` has open work, so at least one task could move. */
export function canTakeFrom(giver, taker) {
  if (!giver.work_in || !taker.departments) return true
  return giver.work_in.some((id) => taker.departments.includes(id))
}
