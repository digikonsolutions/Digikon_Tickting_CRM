import { useCallback, useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAuth } from '../../../auth/useAuth'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Alert, Avatar, Button, Card, EmptyState, Input, Select, Skeleton, useToast } from '../../../components/ui'
import { NewTaskForm } from '../components/NewTaskModal'
import { SpaceModal } from '../components/SpaceModal'
import { announceDepartmentsChanged } from '../components/TeamShell'
import { TeamHeader } from '../components/TeamHeader'
import { loadOf, taskLink } from '../teamTasks'
import { useTeamDashboard } from '../useTeamDashboard'
import '../team.css'

const hours = (value) => `${Math.round(value * 10) / 10} h`

/** Who in the chosen department has room in the next 7 days, the most free first. Only leads and the administrator see it. */
function WhoHasRoom({ rows }) {
  if (rows.length === 0) return null
  return (
    <Card title="Who has room" description="Planned hours against what each person can take on in the next 7 days.">
      <ul className="tassign-room">
        {rows.map((row) => (
          <li key={row.user.id} className={`is-${row.level}`}>
            <Avatar name={row.user.name} size="sm" />
            <div>
              <b>{row.user.name}</b>
              <span className="twl-track" aria-hidden="true"><span style={{ width: `${Math.min(100, row.percent)}%` }} /></span>
            </div>
            <small>{row.away ? 'Away' : row.over > 0 ? `${hours(row.over)} over` : `${hours(row.free)} free`}</small>
          </li>
        ))}
      </ul>
      <Link className="inline-link" to="/team/workload">See the whole workload</Link>
    </Card>
  )
}

/** A new department has no list yet, and a task needs one: make it here without leaving the page. */
function FirstList({ space, onMade }) {
  const [name, setName] = useState('General')
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  async function make(event) {
    event.preventDefault()
    setBusy(true)
    setFailure(null)
    try {
      await authService.createTeamList(space.id, { name: name.trim() })
      await onMade()
    } catch (reason) {
      setFailure(reason)
      setBusy(false)
    }
  }
  return (
    <Card title={`${space.name} has no lists yet`} description="Tasks are kept in lists, such as a project or a kind of work. Make the first one to put this task in.">
      <form className="team-inline team-add" onSubmit={make}>
        <Input label="List name" maxLength={120} value={name} onChange={(event) => setName(event.target.value)} />
        <Button type="submit" loading={busy} disabled={!name.trim()}>Make the list</Button>
      </form>
      <ApiErrorMessage error={failure} />
    </Card>
  )
}

/** The form for one department, once it is chosen. */
function AssignInDepartment({ spaceId, defaultAssignee, workload }) {
  const { user } = useAuth()
  const { showToast } = useToast()
  const [round, setRound] = useState(0)
  const [made, setMade] = useState(null)
  const { data, error, isLoading, reload } = useAsync(useCallback(() => authService.getTeamSpace(spaceId, { limit: 1 }), [spaceId]))

  const space = data?.space
  const lists = (data?.lists ?? []).filter((list) => !list.archived)
  const people = (space?.members ?? []).filter((person) => person.is_active)
  const memberIds = new Set(people.map((person) => person.id))
  const rows = workload.filter((row) => memberIds.has(row.user.id)).sort((a, b) => b.free - a.free || a.over - b.over)
  const loads = Object.fromEntries(rows.map((row) => [row.user.id, row.away ? 'away' : row.over > 0 ? `${hours(row.over)} over` : `${hours(row.free)} free`]))

  if (error) return <ApiErrorMessage error={error} />
  if (isLoading || !space) return <Skeleton />
  if (lists.length === 0) {
    return space.permissions.create_list
      ? <FirstList space={space} onMade={reload} />
      : <EmptyState title="This department has no lists yet">A task goes into a list. Ask the department lead to make one.</EmptyState>
  }

  return (
    <div className="tassign-grid">
      <Card title={`New task in ${space.name}`}>
        {made && (
          <Alert variant="success" title={`“${made.title}” was created`}>
            {made.warning && <p>{made.warning}</p>}
            <Link to={taskLink(space.id, made.id)}>Open the task</Link> or fill in the form again for the next one.
          </Alert>
        )}
        {!space.permissions.assign_others && <p className="team-meta">You can give tasks to yourself{space.assignable_ids?.length > 1 ? ' and the people of the team you lead' : ''}. A department lead can give them to anyone here.</p>}
        <NewTaskForm
          key={round}
          lists={lists}
          people={people}
          userId={user.id}
          defaultAssignee={memberIds.has(Number(defaultAssignee)) ? defaultAssignee : undefined}
          canAssignOthers={space.permissions.assign_others}
          assignableIds={space.assignable_ids}
          spaceId={space.id}
          kinds={data.kinds ?? []}
          loads={loads}
          submitLabel="Assign task"
          onCreated={(task, title, warning) => { showToast(`“${title}” created.`); setMade({ id: task.id, title, warning }); setRound((value) => value + 1) }}
        />
      </Card>
      <WhoHasRoom rows={rows} />
    </div>
  )
}

/** Give someone a task without opening their department first: choose the department, then fill in one form. */
export function TeamAssignPage() {
  const [params, setParams] = useSearchParams()
  const sidebar = useAsync(useCallback(() => authService.getTeamSidebar(), []))
  const { data: dashboard } = useTeamDashboard()
  const departments = (sidebar.data?.departments ?? []).filter((department) => !department.archived)
  const chosen = params.get('space') ?? (departments.length === 1 ? String(departments[0].id) : '')
  const workload = useMemo(() => (dashboard?.workload ?? []).map(loadOf), [dashboard])

  const [creating, setCreating] = useState(false)
  const canCreate = Boolean(sidebar.data?.can_manage)
  const choose = (value) => {
    const next = new URLSearchParams(params)
    if (value) next.set('space', value)
    else next.delete('space')
    setParams(next, { replace: true })
  }

  return (
    <section className="team-page">
      <TeamHeader title="Assign a task" subtitle="Choose the department, then say what needs doing and who does it." seesTeam={dashboard?.sees_team} />
      <ApiErrorMessage error={sidebar.error} />
      {sidebar.isLoading && !sidebar.data && <Skeleton />}
      {sidebar.data && departments.length === 0 && !canCreate && <EmptyState title="You are not in a department yet">The administrator adds people to departments.</EmptyState>}
      {sidebar.data && departments.length === 0 && canCreate && (
        <EmptyState title="No departments yet">Make the first one, then give it a task. <Button type="button" onClick={() => setCreating(true)}>Create a department</Button></EmptyState>
      )}
      {(departments.length > 1 || (canCreate && departments.length > 0)) && (
        <div className="tassign-pick">
          <Select label="Department" value={chosen} onChange={(event) => (event.target.value === 'new' ? setCreating(true) : choose(event.target.value))}>
            <option value="">Choose a department</option>
            {departments.map((department) => <option key={department.id} value={department.id}>{department.name}</option>)}
            {canCreate && <option value="new">+ Create a new department…</option>}
          </Select>
          {canCreate && <Button type="button" variant="secondary" onClick={() => setCreating(true)}>New department</Button>}
        </div>
      )}
      {creating && (
        <SpaceModal
          onClose={() => setCreating(false)}
          onSaved={async ({ space }) => {
            setCreating(false)
            announceDepartmentsChanged()
            await sidebar.reload()
            choose(String(space.id))
          }}
        />
      )}
      {chosen && <AssignInDepartment key={chosen} spaceId={Number(chosen)} defaultAssignee={params.get('to')} workload={workload} />}
    </section>
  )
}
