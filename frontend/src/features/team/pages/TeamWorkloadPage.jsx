import { useState } from 'react'
import { Link } from 'react-router-dom'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Avatar, EmptyState, Select, Skeleton } from '../../../components/ui'
import { ShiftWorkModal } from '../components/ShiftWorkModal'
import { TeamHeader } from '../components/TeamHeader'
import { TeamToday } from '../components/TeamToday'
import { useTeamDashboard } from '../useTeamDashboard'
import { awayText, canTakeFrom, loadOf } from '../teamTasks'
import '../team.css'

const round = (value) => Math.round(value * 10) / 10
const hours = (value) => `${round(value)} h`
const people = (n) => `${n} ${n === 1 ? 'person' : 'people'}`

// Free to occupied: the people to give work to come first, and away last because they cannot take any.
const GROUPS = [
  ['ok', 'Has room', 'Under 80% planned. These are the people to give new work to.'],
  ['near', 'Nearly full', '80 to 100% planned. Give them more only if it is small.'],
  ['over', 'Over their week', 'Planned beyond what they can do in the next 7 days. Move or re-plan some of it.'],
  ['away', 'Away', 'On leave or holiday for the whole week, with nothing planned.'],
]
const FULL_FIRST = ['over', 'near', 'ok', 'away']

const SORTS = {
  free: (a, b) => a.percent - b.percent || b.free - a.free,
  full: (a, b) => b.percent - a.percent,
  name: () => 0,
}

/** Pairs each overloaded person with whoever has the most room among those in a department where the work is. */
function suggestMoves(rows) {
  const takers = rows.filter((row) => row.free > 0 && !row.away).map((row) => ({ row, left: row.free })).sort((a, b) => b.left - a.left)
  const moves = []
  for (const giver of rows.filter((row) => row.over > 0).sort((a, b) => b.over - a.over)) {
    let need = giver.over
    for (const taker of takers) {
      if (need <= 0 || moves.length >= 4) break
      if (taker.left <= 0 || !canTakeFrom(giver, taker.row)) continue
      const amount = round(Math.min(need, taker.left))
      if (amount < 1) continue
      moves.push({ from: giver, to: taker.row, amount })
      taker.left -= amount
      need -= amount
    }
  }
  return moves
}

function TeamWeek({ rows, totals, count }) {
  const within = totals.planned - totals.over
  const scale = Math.max(1, totals.capacity + totals.over)
  const pct = (value) => `${(value / scale) * 100}%`
  return (
    <div className="ui-card twl-week">
      <div className="twl-week-head">
        <h2>Team week</h2>
        <p>{people(rows.length)} can take on <b>{hours(totals.capacity)}</b> in the next 7 days. <b>{hours(totals.planned)}</b> is planned.</p>
      </div>
      <div className="twl-week-bar" aria-hidden="true">
        <span className="is-planned" style={{ width: pct(within) }} />
        <span className="is-free" style={{ width: pct(totals.free) }} />
        <span className="is-over" style={{ width: pct(totals.over) }} />
        {totals.over > 0 && <i style={{ left: pct(totals.capacity) }} />}
      </div>
      <div className="twl-figures">
        <div className="twl-total is-planned"><span>Planned</span><b>{hours(totals.planned)}</b><small>on open tasks with an estimate</small></div>
        <div className="twl-total is-ok"><span>Hours left</span><b>{hours(totals.free)}</b><small>{count('ok') + count('near')} with room</small></div>
        <div className={`twl-total${totals.over > 0 ? ' is-over' : ''}`}><span>Overload</span><b>{hours(totals.over)}</b><small>{people(count('over'))} over their week</small></div>
        <div className="twl-total"><span>Can take on</span><b>{hours(totals.capacity)}</b><small>after leave and holidays</small></div>
      </div>
    </div>
  )
}

function Moves({ moves, anyOver, onShift }) {
  return (
    <div className="ui-card twl-moves" aria-label="Suggested moves" role="region">
      <h2>Suggested moves</h2>
      {moves.length > 0 && <p className="twl-calm">Hand some of the overload to people with room.</p>}
      {!anyOver && <p className="twl-calm">Nobody is over their week. Nothing needs moving.</p>}
      {anyOver && moves.length === 0 && <p className="twl-calm">Nobody in the same department has room. Add someone to the department, push due dates or lower estimates.</p>}
      {moves.length > 0 && (
        <ol>
          {moves.map(({ from, to, amount }) => (
            <li key={`${from.user.id}-${to.user.id}`}>
              <span className="twl-move-who"><Avatar name={from.user.name} size="sm" /><span aria-hidden="true">→</span><Avatar name={to.user.name} size="sm" /></span>
              <span className="twl-move-text"><b>{hours(amount)}</b> from <strong>{from.user.name}</strong> to <strong>{to.user.name}</strong></span>
              <button type="button" className="ui-button ui-button-secondary ui-button-sm" onClick={() => onShift(from, to)} aria-label={`Shift work from ${from.user.name} to ${to.user.name}`}>Shift</button>
            </li>
          ))}
        </ol>
      )}
    </div>
  )
}

function PersonRow({ row, onShift }) {
  const scale = Math.max(100, row.percent)
  const inside = Math.min(row.percent, 100)
  return (
    <li className={`twl-row is-${row.level}`}>
      <div className="twl-person">
        <Avatar name={row.user.name} size="sm" />
        <div>
          <Link to={`/team/people/${row.user.id}`}><b>{row.user.name}</b></Link>
          <span className="twl-chips">
            {row.working_on && <span className="twl-chip is-live"><i aria-hidden="true" />Timing now</span>}
            {row.days_off > 0 && !row.away && <span className="twl-chip">{awayText(row.days_off)}</span>}
            {row.unestimated > 0 && <span className="twl-chip is-warn">{row.unestimated} without an estimate</span>}
          </span>
        </div>
      </div>
      <div className="twl-bar">
        <div className="twl-track" role="progressbar" aria-label={`${row.user.name} load`} aria-valuenow={row.percent} aria-valuemin={0} aria-valuemax={100}>
          <span style={{ width: `${(inside / scale) * 100}%` }} />
          {row.percent > 100 && <span className="is-overflow" style={{ left: `${(100 / scale) * 100}%`, width: `${((row.percent - 100) / scale) * 100}%` }} />}
          {row.percent > 100 && <i className="twl-limit" style={{ left: `${(100 / scale) * 100}%` }} aria-hidden="true" />}
        </div>
        <span className="twl-sub">{row.away ? 'Away all week' : `${hours(row.estimated_hours)} planned · can do ${hours(row.capacity_hours)}`}</span>
      </div>
      <div className="twl-figure">
        <b>{row.away ? 'Away' : row.over > 0 ? `${hours(row.over)} over` : `${hours(row.free)} free`}</b>
        <span>{row.away ? 'all week' : row.over > 0 ? `${row.percent}% of their week` : `${row.percent}% used`}</span>
      </div>
      <div className="twl-tasks">
        <Link to={`/team/tasks?assignee=${row.user.id}&led=1`}>{row.open_tasks} open {row.open_tasks === 1 ? 'task' : 'tasks'}</Link>
      </div>
      <div className="twl-act">
        {row.level !== 'over' && !row.away && <Link className="ui-button ui-button-secondary ui-button-sm" to={`/team/assign?to=${row.user.id}`}>Assign</Link>}
        {row.level === 'over' && row.open_tasks > 0 && <button type="button" className="ui-button ui-button-primary ui-button-sm" onClick={() => onShift(row)}>Shift work</button>}
      </div>
    </li>
  )
}

/** Planned hours against each person's next 7 days, in four plain groups, so work can be moved before it slips. */
export function TeamWorkloadPage() {
  const { data, error, isLoading, reload } = useTeamDashboard()
  const [shifting, setShifting] = useState(null)
  // Opens on today; the whole week is one click away.
  const [range, setRange] = useState('today')
  const [show, setShow] = useState('all')
  const [name, setName] = useState('')
  const [sort, setSort] = useState('free')
  const rows = (data?.workload ?? []).map(loadOf).sort((a, b) => SORTS[sort](a, b) || a.user.name.localeCompare(b.user.name))
  const count = (level) => rows.filter((row) => row.level === level).length
  const totals = rows.reduce((sum, row) => ({ capacity: sum.capacity + (row.capacity_hours ?? 0), planned: sum.planned + (row.estimated_hours ?? 0), free: sum.free + row.free, over: sum.over + row.over }), { capacity: 0, planned: 0, free: 0, over: 0 })
  const shown = rows.filter((row) => (show === 'all' || row.level === show) && row.user.name.toLowerCase().includes(name.trim().toLowerCase()))

  return (
    <section className="team-page">
      <TeamHeader
        title="Workload"
        subtitle={range === 'today' ? 'Who has time today: the hours each person can work, what they have logged and what is left.' : 'Who has room in the next 7 days: hours planned on open tasks against what each person can take on, after approved leave and holidays.'}
        action={<Link className="ui-button ui-button-primary ui-button-md" to="/team/assign">Assign a task</Link>}
      />
      <ApiErrorMessage error={error} />
      {isLoading && !data && <Skeleton />}
      {data && !data.sees_team && <EmptyState title="Only for department leads">Leads see the people in their departments. The administrator sees everyone.</EmptyState>}
      {data?.sees_team && rows.length === 0 && <EmptyState title="Nobody to show yet">Add members to a department and give their tasks estimates.</EmptyState>}
      {rows.length > 0 && (
        <div className="ttasks-tabs" role="tablist" aria-label="Period">
          {[['today', 'Today'], ['week', 'Whole week']].map(([key, label]) => (
            <button key={key} type="button" role="tab" aria-selected={range === key} className={`ttasks-tab${range === key ? ' is-active' : ''}`} onClick={() => setRange(key)}>{label}</button>
          ))}
        </div>
      )}
      {rows.length > 0 && range === 'today' && <TeamToday workload={data.workload} dueToday={data.summary?.due_today} full />}
      {rows.length > 0 && range === 'week' && (
        <>
          <div className="twl-top">
            <TeamWeek rows={rows} totals={totals} count={count} />
            <Moves moves={suggestMoves(rows)} anyOver={count('over') > 0} onShift={(from, to) => setShifting({ from, to: to.user.id })} />
          </div>

          <div className="twl-tools">
            <div className="ttasks-tabs" role="tablist" aria-label="Show">
              {[['all', 'Everyone', rows.length], ...GROUPS.map(([key, label]) => [key, label, count(key)])].map(([key, label, n]) => (
                <button key={key} type="button" role="tab" aria-selected={show === key} className={`ttasks-tab twl-tab is-${key}${show === key ? ' is-active' : ''}${key === 'over' && n > 0 ? ' is-alert' : ''}`} onClick={() => setShow(key)}>
                  {key !== 'all' && <i aria-hidden="true" />}{label} <b>{n}</b>
                </button>
              ))}
            </div>
            <div className="twl-tools-right">
              <Select aria-label="Sort" value={sort} onChange={(event) => setSort(event.target.value)}>
                <option value="free">Free to full</option>
                <option value="full">Full to free</option>
                <option value="name">By name</option>
              </Select>
              <input className="ttasks-search" type="search" aria-label="Find a person" placeholder="Find a person" value={name} onChange={(event) => setName(event.target.value)} />
            </div>
          </div>

          {shown.length === 0 && <EmptyState title="Nobody here">Nobody matches. Choose Everyone or clear the name.</EmptyState>}
          {(sort === 'full' ? FULL_FIRST.map((key) => GROUPS.find((group) => group[0] === key)) : GROUPS).map(([key, label, hint]) => {
            const group = shown.filter((row) => row.level === key)
            if (group.length === 0) return null
            return (
              <section key={key} className={`twl-group is-${key}`} aria-label={label}>
                <header>
                  <h2><i aria-hidden="true" />{label} <small>{group.length}</small></h2>
                  <p className="twl-hint">{hint}</p>
                </header>
                <div className="twl-cols" aria-hidden="true"><span>Person</span><span>Next 7 days</span><span>Room</span><span>Tasks</span><span /></div>
                <ul className="twl">{group.map((row) => <PersonRow key={row.user.id} row={row} onShift={(from) => setShifting({ from })} />)}</ul>
              </section>
            )
          })}
        </>
      )}
      {shifting && <ShiftWorkModal from={shifting.from} initialTo={shifting.to} people={rows} onClose={() => setShifting(null)} onDone={reload} />}
    </section>
  )
}
