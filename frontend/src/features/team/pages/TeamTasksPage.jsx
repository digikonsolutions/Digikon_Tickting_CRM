import { useCallback, useEffect, useRef, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Avatar, Badge, DueText, EmptyState, Pagination, PriorityBadge, Select, Skeleton } from '../../../components/ui'
import { TeamHeader } from '../components/TeamHeader'
import { PRIORITIES, taskLink } from '../teamTasks'
import '../team.css'

/** The tabs, in the order a lead works through them. Each count comes from the server for the filters chosen. */
const TASK_VIEWS = [
  ['open', 'Open'], ['due_today', 'Due today'], ['overdue', 'Overdue'], ['in_review', 'In review'],
  ['blocked', 'Blocked'], ['unassigned', 'Unassigned'], ['done', 'Done'], ['all', 'All'],
]
const FILTERS = ['view', 'space', 'assignee', 'priority', 'q', 'led', 'sort', 'page']

function People({ people }) {
  if (people.length === 0) return <span className="ttasks-none">Nobody</span>
  return (
    <span className="ttasks-people" title={people.map((who) => who.name).join(', ')}>
      {people.slice(0, 3).map((who) => <Avatar key={who.id} name={who.name} src={who.photo_url} size="sm" />)}
      <span>{people.length === 1 ? people[0].name : `${people[0].name} +${people.length - 1}`}</span>
    </span>
  )
}

/** Every task in the departments the person can open, without going into each department first. */
export function TeamTasksPage() {
  const [params, setParams] = useSearchParams()
  const filters = Object.fromEntries(FILTERS.map((key) => [key, params.get(key) ?? '']))
  const view = filters.view || 'open'
  const [search, setSearch] = useState(filters.q)
  const query = params.toString()
  const { data, error, isLoading } = useAsync(useCallback(() => authService.getTeamTasks(Object.fromEntries(new URLSearchParams(query))), [query]))

  // Changing a filter goes back to the first page; the address keeps the choice, so a link or Back returns to it.
  const change = (key, value) => {
    const next = new URLSearchParams(params)
    if (value) next.set(key, value)
    else next.delete(key)
    if (key !== 'page') next.delete('page')
    setParams(next, { replace: key === 'q' })
  }
  // A short wait after typing, so a word is one search and not one per letter.
  const typing = useRef(null)
  useEffect(() => () => clearTimeout(typing.current), [])
  const type = (value) => {
    setSearch(value)
    clearTimeout(typing.current)
    typing.current = setTimeout(() => change('q', value.trim()), 350)
  }

  const counts = data?.counts ?? {}
  const page = Number(filters.page || 1)

  return (
    <section className="team-page">
      <TeamHeader
        title="Tasks"
        subtitle="Every task in your departments in one place. Open one to change it."
        action={<Link className="ui-button ui-button-primary ui-button-md" to="/team/assign">Assign a task</Link>}
      />
      <ApiErrorMessage error={error} />

      <div className="ttasks-tabs" role="tablist" aria-label="Which tasks">
        {TASK_VIEWS.map(([key, label]) => (
          <button key={key} type="button" role="tab" aria-selected={view === key} className={`ttasks-tab${view === key ? ' is-active' : ''}${['overdue', 'blocked'].includes(key) && counts[key] > 0 ? ' is-alert' : ''}`} onClick={() => change('view', key === 'open' ? '' : key)}>
            {label} <b>{counts[key] ?? '–'}</b>
          </button>
        ))}
      </div>

      <div className="ttasks-filters">
        <input className="ttasks-search" type="search" aria-label="Search tasks by title" placeholder="Search by title" value={search} onChange={(event) => type(event.target.value)} />
        <Select aria-label="Department" value={filters.space} onChange={(event) => change('space', event.target.value)}>
          <option value="">All departments</option>
          {(data?.departments ?? []).map((space) => <option key={space.id} value={space.id}>{space.name}</option>)}
        </Select>
        <Select aria-label="Assigned to" value={filters.assignee} onChange={(event) => change('assignee', event.target.value)}>
          <option value="">Anyone</option>
          <option value="me">Me</option>
          {(data?.people ?? []).map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
        </Select>
        <Select aria-label="Priority" value={filters.priority} onChange={(event) => change('priority', event.target.value)}>
          <option value="">Any priority</option>
          {[...PRIORITIES].reverse().map(([key, label]) => <option key={key} value={key}>{label}</option>)}
        </Select>
        <Select aria-label="Sort by" value={filters.sort} onChange={(event) => change('sort', event.target.value)}>
          <option value="">Newest first</option>
          <option value="due">Due date first</option>
        </Select>
      </div>
      {filters.led && (
        <p className="ttasks-note">Showing the departments you lead, as counted on Home. <button type="button" className="inline-link" onClick={() => change('led', '')}>Show all my departments</button></p>
      )}

      {isLoading && !data && <Skeleton />}
      {data && data.tasks.length === 0 && (
        <EmptyState title={view === 'open' ? 'No open tasks' : 'Nothing here'}>
          {filters.q || filters.space || filters.assignee || filters.priority ? 'Nothing matches these filters. Clear one to see more.' : 'Tasks that match this tab appear here.'}
        </EmptyState>
      )}
      {data && data.tasks.length > 0 && (
        <div className="ttasks-table" role="table" aria-label="Tasks">
          <div className="ttasks-row ttasks-head" role="row">
            {['Task', 'Department', 'Assigned', 'Status', 'Priority', 'Due'].map((label) => <span key={label} role="columnheader">{label}</span>)}
          </div>
          {data.tasks.map((task) => (
            <div key={task.id} className={`ttasks-row${task.status === 'blocked' ? ' is-blocked' : ''}`} role="row">
              <div role="cell" className="ttasks-title">
                <Link to={taskLink(task.space.id, task.id)}>{task.title}</Link>
                {task.blocked_reason && <small className="team-blocked">Blocked by: {task.blocked_reason}</small>}
              </div>
              <div role="cell" data-label="Department" className="ttasks-where"><span>{task.space.name}</span><small>{task.list_name}</small></div>
              <div role="cell" data-label="Assigned"><People people={task.assignees} /></div>
              <div role="cell" data-label="Status"><Badge status={task.status}>{task.step?.name}</Badge></div>
              <div role="cell" data-label="Priority"><PriorityBadge priority={task.priority} /></div>
              <div role="cell" data-label="Due">{task.due_date ? <DueText dueDate={task.due_date} status={task.status} /> : <span className="ttasks-none">No date</span>}</div>
            </div>
          ))}
        </div>
      )}
      {data && data.meta.last_page > 1 && (
        <Pagination page={page} lastPage={data.meta.last_page} total={data.meta.total} noun="task" loading={isLoading} onPrevious={() => change('page', String(page - 1))} onNext={() => change('page', String(page + 1))} />
      )}
    </section>
  )
}
