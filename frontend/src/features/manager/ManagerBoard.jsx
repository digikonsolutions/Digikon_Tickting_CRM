import { useCallback, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { authService } from '../../auth/authService'
import { ApiErrorMessage } from '../auth/components/ApiErrorMessage'
import { Avatar, Badge, Button, EmptyState, Skeleton } from '../../components/ui'
import { useAsync } from '../../hooks/useAsync'
import { TicketDrawer } from './ManagerTickets'
import { NeedsYou } from './NeedsYou'
import { WeekFigures } from './WeekFigures'
import { AWAY, STATES, hours, longDate, shiftDate, shortDay } from './managerFormat'
import './manager.css'
import { formatMoney } from '../../lib/format'

/** The date being looked at lives in the address, so a reload or a shared link shows the same days. */
export function useBoardAddress() {
  const [params, setParams] = useSearchParams()
  const date = params.get('date') ?? ''
  const view = params.get('view') === 'week' ? 'week' : 'day'
  const go = (next) => {
    const merged = { date, view, ...next }
    const query = {}
    if (merged.date) query.date = merged.date
    if (merged.view === 'week') query.view = 'week'
    setParams(query, { replace: true })
  }
  return { date, view, go }
}

export function DateBar({ shown, view, go, weekly = true }) {
  const step = view === 'week' ? 7 : 1
  return (
    <div className="mgr-bar">
      <Button type="button" variant="secondary" onClick={() => go({ date: shiftDate(shown, -step) })} disabled={!shown}>Earlier</Button>
      <input type="date" aria-label="Date" value={shown} onChange={(event) => go({ date: event.target.value })} />
      <Button type="button" variant="secondary" onClick={() => go({ date: shiftDate(shown, step) })} disabled={!shown}>Later</Button>
      <Button type="button" variant="secondary" onClick={() => go({ date: '' })}>Today</Button>
      {weekly && (
        <div className="mgr-views" role="group" aria-label="View">
          {['day', 'week'].map((key) => (
            <button key={key} type="button" aria-pressed={view === key} onClick={() => go({ view: key })}>{key === 'day' ? 'Day' : 'Week'}</button>
          ))}
        </div>
      )}
    </div>
  )
}

export function Figures({ items }) {
  return (
    <dl className="mgr-figures">
      {items.map(([label, value, tone]) => (
        <div key={label} className={tone ? `is-${tone}` : undefined}><dt>{label}</dt><dd>{value}</dd></div>
      ))}
    </dl>
  )
}

/** Booked time with a ticket, booked time without one, and what is left of the day. */
export function DayBar({ row, label }) {
  const total = Math.max(row.day, row.booked) || 1
  const part = (value) => `${(value / total) * 100}%`
  return (
    <div className="mgr-track" role="img" aria-label={`${label}: ${hours(row.given)} with a ticket, ${hours(row.without_ticket)} booked without a ticket, ${hours(row.free)} free`}>
      <span className="is-given" style={{ width: part(row.given) }} />
      <span className="is-bare" style={{ width: part(row.without_ticket) }} />
    </div>
  )
}

function PersonRow({ row, projectLinks, onTickets }) {
  const [label, variant] = STATES[row.state]
  const away = row.away ? AWAY[row.away] : null
  const flags = [
    row.overdue > 0 && `${row.overdue} overdue`,
    row.blocked > 0 && `${row.blocked} blocked`,
    row.in_review > 0 && `${row.in_review} in review`,
  ].filter(Boolean)
  return (
    <li className="mgr-row">
      <details>
        <summary>
          <span className="mgr-who">
            <Avatar name={row.employee.name} src={row.employee.photo_url} size="sm" />
            <span><b>{row.employee.name}</b><small>{row.agency?.name ?? 'No agency yet'}</small></span>
          </span>
          <DayBar row={row} label={row.employee.name} />
          <span className="mgr-numbers"><b>{hours(row.given)}</b> given · <b>{hours(row.worked)}</b> worked · <b>{hours(row.free)}</b> free</span>
          <span className="mgr-state"><Badge variant={variant}>{label}</Badge>{away && <small>{away}</small>}</span>
        </summary>
        <div className="mgr-detail">
          <p>
            Day {hours(row.day)} · booked {hours(row.booked)}
            {row.without_ticket > 0 && ` · ${hours(row.without_ticket)} without a ticket`}
            {row.over > 0 && ` · ${hours(row.over)} booked beyond the day`}
            {flags.length > 0 && ` · ${flags.join(', ')}`}
          </p>
          {row.timer && <p>Timer running: {row.timer.title ?? 'other work'}</p>}
          {row.projects.length > 0 && (
            <p>Projects: {row.projects.map((project, index) => (
              <span key={project.id}>{index > 0 && ', '}{projectLinks ? <Link to={`/admin/projects/${project.id}`}>{project.title}</Link> : project.title} ({hours(project.hours)})</span>
            ))}</p>
          )}
          {row.tickets.length === 0 ? <p className="mgr-muted">No tickets planned for this day.</p> : (
            <ul className="mgr-tickets">
              {row.tickets.map((ticket) => (
                <li key={ticket.id}>
                  <b>{ticket.key ?? `Ticket ${ticket.id}`}</b> {ticket.title}
                  {ticket.support_for && <> <Badge variant="info">Support for {ticket.support_for}</Badge></>}
                  <small>{ticket.project.title} · {hours(ticket.hours)} · {ticket.status.replaceAll('_', ' ')}{ticket.blocked ? ' · blocked' : ''}</small>
                </li>
              ))}
            </ul>
          )}
          {onTickets && row.agency && <div><Button type="button" variant="secondary" onClick={() => onTickets(row.employee)} aria-label={`Tickets for ${row.employee.name}`}>Add or order tickets</Button></div>}
        </div>
      </details>
    </li>
  )
}

function DayView({ data, own, projectLinks, onTickets }) {
  const { totals } = data
  return (
    <>
      <h2 className="mgr-date">{longDate(data.date)}{data.date === data.today && ' · today'}</h2>
      {onTickets && data.people.length > 0 && <NeedsYou people={data.people} onTickets={onTickets} />}
      {data.own && (
        <section aria-label={own} className="mgr-section">
          <h3>{own}</h3>
          <ul className="mgr-rows"><PersonRow row={data.own} projectLinks={projectLinks} onTickets={onTickets} /></ul>
        </section>
      )}
      <section aria-label="Team" className="mgr-section">
        <h3>Team</h3>
        <Figures items={[
          ['Hours available', hours(totals.day)], ['Booked', hours(totals.booked)],
          ['Without a ticket', hours(totals.without_ticket), totals.without_ticket > 0 ? 'warn' : null],
          ['Free', hours(totals.free), totals.free > 0 ? 'warn' : null], ['Worked', hours(totals.worked)],
          ['People with a short day', `${totals.short} of ${totals.people}`, totals.short > 0 ? 'warn' : null],
        ]} />
        {data.people.length === 0
          ? <EmptyState title="Nobody in this team yet">People appear here when the agencies managed have an employee.</EmptyState>
          : <ul className="mgr-rows">{data.people.map((row) => <PersonRow key={row.employee.id} row={row} projectLinks={projectLinks} onTickets={onTickets} />)}</ul>}
      </section>
    </>
  )
}

function WeekView({ data, own, go }) {
  const rows = [...(data.own ? [{ ...data.own, isOwn: true }] : []), ...data.people]
  if (rows.length === 0) return <EmptyState title="Nobody in this team yet">People appear here when the agencies managed have an employee.</EmptyState>
  return (
    <>
      <h2 className="mgr-date">{longDate(data.from)} to {longDate(data.to)}</h2>
      <div className="mgr-scroll">
        <table className="mgr-week">
          <thead><tr><th scope="col">Person</th>{rows[0].days.map((day) => <th scope="col" key={day.date}>{shortDay(day.date)}</th>)}<th scope="col">Week</th></tr></thead>
          <tbody>
            {rows.map((row) => (
              <tr key={row.employee.id}>
                <th scope="row">{row.employee.name}<small>{row.isOwn ? own : row.agency?.name}</small></th>
                {row.days.map((day) => (
                  <td key={day.date} className={`is-${day.state}`}>
                    <button type="button" onClick={() => go({ view: 'day', date: day.date })} aria-label={`${row.employee.name}, ${shortDay(day.date)}: ${STATES[day.state][0]}`}>
                      {day.day === 0 && day.booked === 0 ? <b>{AWAY[day.away] ?? 'Off'}</b> : <><b>{hours(day.booked)}</b><small>{day.free > 0 ? `${hours(day.free)} free` : STATES[day.state][0]}</small></>}
                    </button>
                  </td>
                ))}
                <td><b>{hours(row.totals.booked)}</b><small>of {hours(row.totals.day)} · {hours(row.totals.worked)} worked</small></td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      {data.figures && <WeekFigures figures={data.figures} />}
    </>
  )
}

/**
 * A manager's day or week. `load(view, date)` must be stable; the manager and the admin differ only in what it calls,
 * in what the manager's own row is titled, in whether projects link to the admin pages and in who may change tickets.
 */
export function ManagerBoard({ load, ownTitle, projectLinks = false, canManage = false, onData }) {
  const [person, setPerson] = useState(null)
  const { date, view, go } = useBoardAddress()
  const loader = useCallback(async () => {
    const data = await load(view, date)
    onData?.(data)
    return { ...data, view }
  }, [load, view, date, onData])
  const { data, error, isLoading, reload } = useAsync(loader)
  const current = data?.view === view ? data : null

  return (
    <>
      <DateBar shown={date || (current?.date ?? current?.today ?? '')} view={view} go={go} />
      <ApiErrorMessage error={error} />
      {isLoading && !current && <Skeleton />}
      {current && view === 'day' && <DayView data={current} own={ownTitle} projectLinks={projectLinks} onTickets={canManage ? setPerson : undefined} />}
      {current && view === 'week' && <WeekView data={current} own={ownTitle} go={go} />}
      {canManage && <TicketDrawer person={person} date={current?.date ?? date} onClose={() => setPerson(null)} onChanged={reload} />}
    </>
  )
}

/** Salaries are fetched only on request, and the server records each look. */
export function TeamSalaries() {
  const [state, setState] = useState({ people: null, error: null, busy: false })
  async function show() {
    setState({ people: null, error: null, busy: true })
    try {
      const { people } = await authService.getManagerSalaries()
      setState({ people, error: null, busy: false })
    } catch (error) {
      setState({ people: null, error, busy: false })
    }
  }
  return (
    <section className="mgr-section" aria-label="Salaries">
      <h3>Salaries</h3>
      <p className="mgr-muted">Monthly salary of the people in your team. Private: each time you open this it is recorded.</p>
      <ApiErrorMessage error={state.error} />
      {state.people === null
        ? <div><Button type="button" variant="secondary" onClick={show} loading={state.busy} disabled={state.busy}>Show salaries</Button></div>
        : (
          <>
            {state.people.length === 0 ? <p>Nobody in your team yet.</p> : (
              <ul className="mgr-salaries">
                {state.people.map((row) => (
                  <li key={row.employee.id}><span><b>{row.employee.name}</b> · {row.agency.name}</span><span>{row.salary ? formatMoney(row.salary.amount, row.salary.currency) : 'Not set'}</span></li>
                ))}
              </ul>
            )}
            <div><Button type="button" variant="secondary" onClick={() => setState({ people: null, error: null, busy: false })}>Hide salaries</Button></div>
          </>
        )}
    </section>
  )
}
