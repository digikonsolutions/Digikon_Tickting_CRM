import { useState } from 'react'
import { Link } from 'react-router-dom'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Avatar, EmptyState, Skeleton } from '../../../components/ui'
import { TeamHeader } from '../components/TeamHeader'
import { useTeamDashboard } from '../useTeamDashboard'
import { awayText, loadOf } from '../teamTasks'
import '../team.css'

const round = (value) => Math.round(value * 10) / 10
const hours = (value) => `${round(value)} h`


const GROUPS = [
  ['over', 'Over their week', 'Planned beyond what they can do in the next 7 days. Move or re-plan some of it.'],
  ['near', 'Nearly full', '80 to 100% planned. Give them more only if it is small.'],
  ['ok', 'Has room', 'Under 80% planned. These are the people to give new work to.'],
  ['away', 'Away', 'On leave or holiday for the whole week, with nothing planned.'],
]

function PersonRow({ row }) {
  const scale = Math.max(100, row.percent)
  return (
    <li className={`twl-row is-${row.level}`}>
      <Link className="twl-person" to={`/team/people/${row.user.id}`}><Avatar name={row.user.name} size="sm" /><b>{row.user.name}</b></Link>
      <div className="twl-bar">
        <div className="twl-track" role="progressbar" aria-label={`${row.user.name} load`} aria-valuenow={row.percent} aria-valuemin={0} aria-valuemax={100}>
          <span style={{ width: `${Math.min(100, (row.percent / scale) * 100)}%` }} />
          {row.percent > 100 && <i className="twl-limit" style={{ left: `${(100 / scale) * 100}%` }} aria-hidden="true" />}
        </div>
        <span className="twl-sub">{hours(row.estimated_hours)} planned of {hours(row.capacity_hours)}{row.days_off > 0 ? ` · ${awayText(row.days_off)}` : ''}</span>
      </div>
      <div className="twl-figure">
        <b>{row.away ? 'Away' : row.over > 0 ? `${hours(row.over)} over` : `${hours(row.free)} free`}</b>
        <span>{row.away ? 'all week' : row.over > 0 ? `more than they can do in ${row.capacity_hours > 0 ? hours(row.capacity_hours) : 'the week'}` : `${row.percent}% of their week used`}</span>
      </div>
      <div className="twl-tasks">
        <Link to={`/team/tasks?assignee=${row.user.id}&led=1`}>{row.open_tasks} open {row.open_tasks === 1 ? 'task' : 'tasks'}</Link>
        {row.unestimated > 0 && <span className="twl-warn">{row.unestimated} without an estimate</span>}
      </div>
      <div className="twl-act">
        {row.level !== 'over' && !row.away && <Link className="ui-button ui-button-secondary ui-button-sm" to={`/team/assign?to=${row.user.id}`}>Assign</Link>}
      </div>
    </li>
  )
}

/** Planned hours against each person's next 7 days, in four plain groups, so work can be moved before it slips. */
export function TeamWorkloadPage() {
  const { data, error, isLoading } = useTeamDashboard()
  const [show, setShow] = useState('all')
  const [name, setName] = useState('')
  const rows = (data?.workload ?? []).map(loadOf).sort((a, b) => b.percent - a.percent || a.user.name.localeCompare(b.user.name))
  const count = (level) => rows.filter((row) => row.level === level).length
  const totals = rows.reduce((sum, row) => ({ capacity: sum.capacity + row.capacity_hours, planned: sum.planned + row.estimated_hours, free: sum.free + row.free, over: sum.over + row.over }), { capacity: 0, planned: 0, free: 0, over: 0 })
  const shown = rows.filter((row) => (show === 'all' || row.level === show) && row.user.name.toLowerCase().includes(name.trim().toLowerCase()))

  return (
    <section className="team-page">
      <TeamHeader
        title="Workload"
        subtitle="Who has room in the next 7 days. Hours planned on open tasks against what each person can take on, after approved leave and holidays."
        action={<Link className="ui-button ui-button-primary ui-button-md" to="/team/assign">Assign a task</Link>}
      />
      <ApiErrorMessage error={error} />
      {isLoading && !data && <Skeleton />}
      {data && !data.sees_team && <EmptyState title="Only for department leads">Leads see the people in their departments. The administrator sees everyone.</EmptyState>}
      {data?.sees_team && rows.length === 0 && <EmptyState title="Nobody to show yet">Add members to a department and give their tasks estimates.</EmptyState>}
      {rows.length > 0 && (
        <>
          <div className="twl-figures">
            <div className="twl-total"><span>Can take on</span><b>{hours(totals.capacity)}</b><small>{rows.length} {rows.length === 1 ? 'person' : 'people'}, next 7 days</small></div>
            <div className="twl-total"><span>Planned</span><b>{hours(totals.planned)}</b><small>on open tasks with an estimate</small></div>
            <div className="twl-total is-ok"><span>Hours left</span><b>{hours(totals.free)}</b><small>{count('ok') + count('near')} {count('ok') + count('near') === 1 ? 'person has' : 'people have'} room</small></div>
            <div className={`twl-total${totals.over > 0 ? ' is-over' : ''}`}><span>Overload</span><b>{hours(totals.over)}</b><small>{count('over')} {count('over') === 1 ? 'person is' : 'people are'} over their week</small></div>
          </div>

          <div className="twl-tools">
            <div className="ttasks-tabs" role="tablist" aria-label="Show">
              {[['all', 'Everyone', rows.length], ...GROUPS.map(([key, label]) => [key, label, count(key)])].map(([key, label, n]) => (
                <button key={key} type="button" role="tab" aria-selected={show === key} className={`ttasks-tab${show === key ? ' is-active' : ''}${key === 'over' && n > 0 ? ' is-alert' : ''}`} onClick={() => setShow(key)}>{label} <b>{n}</b></button>
              ))}
            </div>
            <input className="ttasks-search" type="search" aria-label="Find a person" placeholder="Find a person" value={name} onChange={(event) => setName(event.target.value)} />
          </div>

          {shown.length === 0 && <EmptyState title="Nobody here">Nobody matches. Choose Everyone or clear the name.</EmptyState>}
          {GROUPS.map(([key, label, hint]) => {
            const group = shown.filter((row) => row.level === key)
            if (group.length === 0) return null
            return (
              <section key={key} className={`twl-group is-${key}`} aria-label={label}>
                <h2><i aria-hidden="true" />{label} <small>{group.length}</small></h2>
                <p className="twl-hint">{hint}</p>
                <ul className="twl">{group.map((row) => <PersonRow key={row.user.id} row={row} />)}</ul>
              </section>
            )
          })}
        </>
      )}
    </section>
  )
}
