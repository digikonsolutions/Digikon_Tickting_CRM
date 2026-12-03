import { useCallback, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAuth } from '../../../auth/useAuth'
import { useAsync } from '../../../hooks/useAsync'
import { Card, DueText, EmptyState, PageHeader, Skeleton, Table } from '../../../components/ui'
import { formatDate } from '../../../lib/format'
import { formatMinutes } from '../../time/timeEvents'
import { PeriodPicker } from '../components/PeriodPicker'
import { personRecordsLink, statusLabel, taskLink, today } from '../teamTasks'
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

  return (
    <section className="team-page">
      <PageHeader title={shown.person.name} subtitle="Team tasks and the time logged on them." />
      <Card title="Open tasks">
        <Table
          emptyTitle="No open tasks"
          emptyText="Nothing is assigned to this person right now."
          rows={shown.tasks}
          columns={[
            { key: 'title', label: 'Task', render: (title, task) => <><Link to={taskLink(task.space.id, task.id)}>{title}</Link>{task.parent_id && <span className="team-meta"> (subtask)</span>}</> },
            { key: 'space', label: 'List', render: (space, task) => `${space.name}: ${task.list_name}` },
            { key: 'status', label: 'Status', render: statusLabel },
            { key: 'due_date', label: 'Due', render: (due, task) => (due ? <DueText dueDate={due} status={task.status} /> : 'No date') },
            { key: 'person_minutes', label: 'Their time', render: (minutes, task) => `${formatMinutes(minutes)}${task.estimate_hours ? ` of ${task.estimate_hours} h` : ''}` },
          ]}
        />
      </Card>
      {user.role === 'admin' && (
        <Card title="Snapshots and activity">
          <p><Link className="ui-button ui-button-secondary ui-button-md" to={personRecordsLink(shown.person.id, shown.period.from, shown.period.to)}>Open their team task records for this period</Link></p>
          <p className="team-meta">Only administrators see these. Opening them is recorded.</p>
        </Card>
      )}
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
