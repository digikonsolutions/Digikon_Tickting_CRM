import { useCallback, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAuth } from '../../../auth/useAuth'
import { useAsync } from '../../../hooks/useAsync'
import { Avatar, Card, DueText, EmptyState, KpiCard, PriorityBadge, Skeleton, Table } from '../../../components/ui'
import { formatDate } from '../../../lib/format'
import { formatMinutes } from '../../time/timeEvents'
import { PeriodPicker } from '../components/PeriodPicker'
import { isOverdue, personRecordsLink, statusLabel, taskLink, today } from '../teamTasks'
import '../team.css'

/** One member's team tasks and hours, for their team lead or the admin. */
export function TeamPersonPage() {
  const { id } = useParams()
  const { user } = useAuth()
  const [range, setRange] = useState(() => ({ period: 'week', date: today() }))
  const { data, error, isLoading } = useAsync(useCallback(() => authService.getTeamPerson(id, range), [id, range]))
  const shown = data && String(data.person.id) === id ? data : null

  if (!shown) {
    return (
      <section className="team-page">
        {isLoading && <Skeleton />}
        {error && <EmptyState title={error.status === 404 ? 'Person not found' : 'This page could not be loaded'}>{error.message}</EmptyState>}
      </section>
    )
  }

  const open = shown.tasks
  // The numbers count tasks; their subtasks are listed below but not counted on their own.
  const top = open.filter((task) => !task.parent_id)
  const departments = [...new Set(open.map((task) => task.space.name))]
  const dueSoon = top.filter((task) => task.due_date && task.due_date >= today() && task.due_date <= today(7)).length
  const unestimated = top.filter((task) => !task.estimate_hours).length

  return (
    <section className="team-page">
      <header className="team-hero">
        <div className="team-hero-top">
          <Avatar name={shown.person.name} src={shown.person.photo_url} size="xl" />
          <div className="team-hero-title">
            <h1>{shown.person.name}</h1>
            <p>{departments.length > 0 ? `Working in ${departments.join(', ')}` : 'Nothing open in the departments you lead.'}</p>
          </div>
          {user.role === 'admin' && (
            <div className="team-hero-actions">
              <Link className="ui-button ui-button-secondary ui-button-md" to={personRecordsLink(shown.person.id, shown.period.from, shown.period.to)}>Open their team task records for this period</Link>
            </div>
          )}
        </div>
        {user.role === 'admin' && <p className="team-meta">Snapshots and activity are only seen by administrators. Opening them is recorded.</p>}
      </header>

      <div className="team-summary" aria-label="Their workload">
        <KpiCard title="Assigned" value={top.length} icon="check" />
        <KpiCard title="Overdue" value={top.filter(isOverdue).length} icon="calendar" tone={top.some(isOverdue) ? 'danger' : 'teal'} />
        <KpiCard title="Due in 7 days" value={dueSoon} icon="clock" tone={dueSoon > 0 ? 'warning' : 'teal'} />
        <KpiCard title="Blocked" value={top.filter((task) => task.status === 'blocked').length} icon="alert" tone={top.some((task) => task.status === 'blocked') ? 'danger' : 'teal'} />
        <KpiCard title="Logged this period" value={formatMinutes(shown.total_minutes)} icon="clock" />
      </div>

      <Card title="Open tasks" description={unestimated > 0 ? `${unestimated} without an estimate.` : undefined}>
        <Table
          emptyTitle="No open tasks"
          emptyText="Nothing is assigned to this person right now."
          rows={open}
          columns={[
            { key: 'title', label: 'Task', render: (title, task) => <><Link className="team-title" to={taskLink(task.space.id, task.id)}>{title}</Link>{task.parent_id && <span className="team-meta"> (subtask)</span>}</> },
            { key: 'space', label: 'List', render: (space, task) => `${space.name}: ${task.list_name}` },
            { key: 'priority', label: 'Priority', render: (priority) => <PriorityBadge priority={priority} /> },
            { key: 'status', label: 'Status', render: statusLabel },
            { key: 'due_date', label: 'Due', render: (due, task) => (due ? <DueText dueDate={due} status={task.status} /> : 'No date') },
            { key: 'person_minutes', label: 'Their time', render: (minutes, task) => `${formatMinutes(minutes)}${task.estimate_hours ? ` of ${task.estimate_hours} h` : ''}` },
          ]}
        />
      </Card>

      <Card title="Hours">
        <PeriodPicker period={range.period} date={range.date} shown={shown.period} onChange={setRange} />
        <p><strong>{formatMinutes(shown.total_minutes)}</strong> logged on team tasks</p>
        <Table
          emptyTitle="No hours in this period"
          emptyText="Choose another day, week or month."
          rows={shown.entries}
          columns={[
            { key: 'date', label: 'Date', render: formatDate },
            { key: 'task', label: 'Task', render: (task) => <Link to={taskLink(task.space_id, task.id)}>{task.title}</Link> },
            { key: 'minutes', label: 'Time', render: formatMinutes },
            { key: 'note', label: 'Note', render: (note) => note ?? '—' },
          ]}
        />
      </Card>
    </section>
  )
}
