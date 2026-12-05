import { useCallback, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAuth } from '../../../auth/useAuth'
import { useAsync } from '../../../hooks/useAsync'
import { Avatar, Badge, Card, DueText, EmptyState, KpiCard, PriorityBadge, Skeleton, Table } from '../../../components/ui'
import { formatDate } from '../../../lib/format'
import { formatMinutes } from '../../time/timeEvents'
import { PeriodPicker } from '../components/PeriodPicker'
import { PersonAttendance, PersonProgress } from '../components/PersonRecords'
import { awayText, isOverdue, personRecordsLink, statusLabel, taskLink, today } from '../teamTasks'
import '../team.css'

const ROLE = { admin: ['Admin', 'violet'], lead: ['Department lead', 'info'], member: ['Member', 'slate'] }
const DISCIPLINE = { ghl: 'GHL', web: 'Web', ads: 'Ads', software: 'Software', design: 'Design', qa: 'QA', other: 'Other' }
const AVAILABILITY = { available: 'Available', partial: 'Partly available', unavailable: 'Unavailable' }
const TABS = [['overview', 'Overview'], ['tasks', 'Tasks'], ['progress', 'Progress'], ['hours', 'Hours'], ['departments', 'Departments']]
// Attendance and the HR record are the administrator's alone, as everywhere else in the app.
const ADMIN_TABS = [['attendance', 'Attendance'], ['record', 'Record']]

function taskColumns() {
  return [
    { key: 'title', label: 'Task', render: (title, task) => <><Link className="team-title" to={taskLink(task.space.id, task.id)}>{title}</Link>{task.parent_id && <span className="team-meta"> (subtask)</span>}</> },
    { key: 'space', label: 'List', render: (space, task) => `${space.name}: ${task.list_name}` },
    { key: 'priority', label: 'Priority', render: (priority) => <PriorityBadge priority={priority} /> },
    { key: 'status', label: 'Status', render: statusLabel },
    { key: 'due_date', label: 'Due', render: (due, task) => (due ? <DueText dueDate={due} status={task.status} /> : 'No date') },
    { key: 'person_minutes', label: 'Their time', render: (minutes, task) => `${formatMinutes(minutes)}${task.estimate_hours ? ` of ${task.estimate_hours} h` : ''}` },
  ]
}

/** One employee: who they are on the team, what they have on, and their hours. For their department lead or the administrator. */
export function TeamPersonPage() {
  const { id } = useParams()
  const { user } = useAuth()
  const [tab, setTab] = useState('overview')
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

  const profile = shown.profile ?? { departments: [], capacity_hours: 36 }
  const role = ROLE[profile.role] ?? ROLE.member
  const open = shown.tasks
  // The numbers count tasks; their subtasks are listed but not counted on their own.
  const top = open.filter((task) => !task.parent_id)
  const dueSoon = top.filter((task) => task.due_date && task.due_date >= today() && task.due_date <= today(7)).length
  const unestimated = top.filter((task) => !task.estimate_hours).length
  // An estimate shared by several people is split between them, as everywhere else.
  const planned = Math.round(top.reduce((sum, task) => sum + Number(task.estimate_hours ?? 0) / Math.max(1, task.assignees?.length ?? 1), 0) * 10) / 10
  const week = profile.capacity_next_7_days ?? profile.capacity_hours
  const load = week > 0 ? Math.round((planned / week) * 100) : null
  const loadTone = load > 100 ? 'danger' : load >= 60 ? 'success' : 'slate'

  return (
    <section className="team-page">
      <p className="team-meta"><Link to="/team/people">← Employees</Link></p>
      <header className="team-hero">
        <div className="team-hero-top">
          <Avatar name={shown.person.name} src={shown.person.photo_url} size="xl" />
          <div className="team-hero-title">
            <h1>{shown.person.name} <Badge variant={role[1]}>{role[0]}</Badge></h1>
            <p>{profile.headline || (profile.departments.length > 0 ? `Works in ${profile.departments.map((d) => d.name).join(', ')}` : 'Not in a department you can see.')}</p>
            <p className="team-meta">{[profile.email, profile.code && `Code ${profile.code}`, profile.timezone].filter(Boolean).join(' · ')}</p>
          </div>
          {user.role === 'admin' && (
            <div className="team-hero-actions">
              <Link className="ui-button ui-button-secondary ui-button-md" to={personRecordsLink(shown.person.id, shown.period.from, shown.period.to)}>Open their team task records for this period</Link>
            </div>
          )}
        </div>
        {user.role === 'admin' && <p className="team-meta">Snapshots and activity are only seen by administrators. Opening them is recorded.</p>}
      </header>

      <nav className="tperson-tabs" aria-label="Employee sections">
        {[...TABS, ...(user.role === 'admin' ? ADMIN_TABS : [])].map(([key, label]) => (
          <button key={key} type="button" className={`tperson-tab${tab === key ? ' is-active' : ''}`} aria-current={tab === key ? 'page' : undefined} onClick={() => setTab(key)}>{label}</button>
        ))}
      </nav>

      {tab === 'overview' && (
        <>
          <div className="team-summary" aria-label="Their workload">
            <KpiCard title="Assigned" value={top.length} icon="check" />
            <KpiCard title="Overdue" value={top.filter(isOverdue).length} icon="calendar" tone={top.some(isOverdue) ? 'danger' : 'teal'} />
            <KpiCard title="Due in 7 days" value={dueSoon} icon="clock" tone={dueSoon > 0 ? 'warning' : 'teal'} />
            <KpiCard title="Blocked" value={top.filter((task) => task.status === 'blocked').length} icon="alert" tone={top.some((task) => task.status === 'blocked') ? 'danger' : 'teal'} />
            <KpiCard title="Logged this period" value={formatMinutes(shown.total_minutes)} icon="clock" />
          </div>
          <div className="tperson-split">
            <Card title="Workload" description={unestimated > 0 ? `${unestimated} open task${unestimated === 1 ? '' : 's'} without an estimate.` : 'Planned hours against a normal week.'}>
              <p className="tperson-load"><strong>{planned} h</strong> planned of {week} h {profile.days_off > 0 ? `(${awayText(profile.days_off)})` : 'a week'} {load !== null && <Badge variant={loadTone}>{load}%</Badge>}</p>
              <div className="temp-load-bar tperson-bar"><i className={`is-${loadTone}`} style={{ width: `${Math.min(100, load ?? 0)}%` }} /></div>
            </Card>
            <Card title="Details">
              <dl className="tperson-facts">
                <div><dt>Role</dt><dd>{role[0]}</dd></div>
                <div><dt>Discipline</dt><dd>{DISCIPLINE[profile.discipline] ?? '-'}</dd></div>
                <div><dt>Reports to</dt><dd>{profile.reports_to ? <Link to={`/team/people/${profile.reports_to.id}`}>{profile.reports_to.name}</Link> : '-'}</dd></div>
                <div><dt>Availability</dt><dd>{AVAILABILITY[profile.availability] ?? '-'}</dd></div>
                <div><dt>Capacity</dt><dd>{profile.capacity_hours} h a week</dd></div>
              </dl>
            </Card>
          </div>
          <Card title="Next tasks" description={open.length > 5 ? `Showing 5 of ${open.length}. Open the Tasks tab for all.` : undefined}>
            <Table emptyTitle="No open tasks" emptyText="Nothing is assigned to this person right now." rows={open.slice(0, 5)} columns={taskColumns()} />
          </Card>
        </>
      )}

      {tab === 'tasks' && (
        <Card title="Open tasks" description={unestimated > 0 ? `${unestimated} without an estimate.` : undefined}>
          <Table emptyTitle="No open tasks" emptyText="Nothing is assigned to this person right now." rows={open} columns={taskColumns()} />
        </Card>
      )}

      {tab === 'progress' && <PersonProgress progress={shown.progress} />}

      {tab === 'attendance' && user.role === 'admin' && <PersonAttendance personId={shown.person.id} />}

      {tab === 'record' && user.role === 'admin' && (
        <Card title="Record" description="What the team knows about this person. The full HR file, documents and pay are in the employee record.">
          <dl className="tperson-facts">
            <div><dt>Email</dt><dd>{profile.email}</dd></div>
            <div><dt>Employee code</dt><dd>{profile.code ?? '-'}</dd></div>
            <div><dt>Role in the team</dt><dd>{role[0]}</dd></div>
            <div><dt>Discipline</dt><dd>{DISCIPLINE[profile.discipline] ?? '-'}</dd></div>
            <div><dt>Timezone</dt><dd>{profile.timezone ?? '-'}</dd></div>
            <div><dt>Reports to</dt><dd>{profile.reports_to?.name ?? '-'}</dd></div>
            <div><dt>Capacity</dt><dd>{profile.capacity_hours} h a week</dd></div>
          </dl>
          <p><Link className="ui-button ui-button-secondary ui-button-md" to={`/admin/employees/${shown.person.id}`}>Open the full employee record</Link></p>
        </Card>
      )}

      {tab === 'hours' && (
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
      )}

      {tab === 'departments' && (
        <Card title="Departments" description="The departments of the team this person belongs to, and their part in each.">
          {profile.departments.length === 0 && <EmptyState title="No departments">This person is not in a department you can see.</EmptyState>}
          <ul className="tperson-depts">
            {profile.departments.map((department) => (
              <li key={department.id}>
                <Link to={`/team/spaces/${department.id}`}><span className="tshell-tile tperson-tile" aria-hidden="true">{department.name.slice(0, 1).toUpperCase()}</span>{department.name}</Link>
                <Badge variant={department.lead ? 'info' : 'slate'}>{department.lead ? 'Department lead' : 'Member'}</Badge>
              </li>
            ))}
          </ul>
        </Card>
      )}
    </section>
  )
}
