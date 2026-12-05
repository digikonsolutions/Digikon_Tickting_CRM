import { useCallback, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { authService } from '../../auth/authService'
import { ApiErrorMessage } from '../auth/components/ApiErrorMessage'
import { Avatar, EmptyState, PageHeader, Skeleton } from '../../components/ui'
import { useAsync } from '../../hooks/useAsync'
import { DateBar, ManagerBoard, useBoardAddress } from './ManagerBoard'
import { ManagersWeek } from './WeekFigures'
import { toDateStr } from '../../lib/format'
import { hours, longDate } from './managerFormat'
import './manager.css'

const ownDay = (own) => {
  if (!own) return 'No project work of their own'
  if (own.day === 0 && own.booked === 0) return 'Off'
  return `${hours(own.booked)} of ${hours(own.day)} booked · ${hours(own.worked)} worked`
}

const SUBTITLE = {
  day: "Each manager's agencies and team for one day, and who still has hours to fill.",
  week: "Each manager's week side by side. Read the figures together: none of them is a score on its own.",
}

function Week({ date }) {
  const loader = useCallback(() => authService.getAdminManagerFigures(date), [date])
  const { data, error, isLoading } = useAsync(loader)
  return (
    <>
      <ApiErrorMessage error={error} />
      {isLoading && !data && <Skeleton />}
      {data && (
        <>
          <h2 className="mgr-date">Week of {longDate(data.from)}</h2>
          {data.managers.length === 0
            ? <EmptyState title="No managers yet">Choose a manager on an agency first.</EmptyState>
            : <ManagersWeek rows={data.managers} suffix={`?view=week&date=${data.from}`} />}
        </>
      )}
    </>
  )
}

/** One line per manager, for a day (did they fill their team's day?) or for a week. */
export function AdminManagersPage() {
  const { date, view, go } = useBoardAddress()
  // Today in the viewer's own calendar, only to give the date field something to step from before a date is chosen.
  const [thisDay] = useState(() => toDateStr(new Date()))
  return (
    <section className="mgr-page">
      <PageHeader title="Managers" subtitle={SUBTITLE[view]} />
      {view === 'week' ? (
        <>
          <DateBar shown={date || thisDay} view="week" go={go} />
          <Week date={date} />
        </>
      ) : <Day date={date} go={go} />}
    </section>
  )
}

function Day({ date, go }) {
  const loader = useCallback(() => authService.getAdminManagers(date), [date])
  const { data, error, isLoading } = useAsync(loader)
  const suffix = date ? `?date=${date}` : ''

  return (
    <>
      <DateBar shown={date || (data?.date ?? '')} view="day" go={go} />
      <ApiErrorMessage error={error} />
      {isLoading && !data && <Skeleton />}
      {data && (
        <>
          <h2 className="mgr-date">{longDate(data.date)}{data.date === data.today && ' · today'}</h2>
          {data.managers.length === 0 ? (
            <EmptyState title="No managers yet">Open an employee, turn on the Agency manager permission, then choose them as account manager on an agency.</EmptyState>
          ) : (
            <div className="mgr-scroll">
              <table className="mgr-table">
                <thead><tr><th scope="col">Manager</th><th scope="col">Agencies</th><th scope="col">Team</th><th scope="col">Booked</th><th scope="col">Without a ticket</th><th scope="col">Free</th><th scope="col">Worked</th><th scope="col">Short day</th><th scope="col">Own work</th></tr></thead>
                <tbody>
                  {data.managers.map(({ manager, agencies, totals, own }) => (
                    <tr key={manager.id}>
                      <th scope="row">
                        <Link className="mgr-who" to={`/admin/managers/${manager.id}${suffix}`}><Avatar name={manager.name} src={manager.photo_url} size="sm" /><b>{manager.name}</b></Link>
                        {!manager.can_open_screen && <small>No manager permission: cannot open their screen</small>}
                      </th>
                      <td>{agencies.length === 0 ? 'None yet' : agencies.map((agency) => agency.name).join(', ')}</td>
                      <td>{totals.people}</td>
                      <td>{hours(totals.booked)}<small>of {hours(totals.day)}</small></td>
                      <td className={totals.without_ticket > 0 ? 'is-warn' : undefined}>{hours(totals.without_ticket)}</td>
                      <td className={totals.free > 0 ? 'is-warn' : undefined}>{hours(totals.free)}</td>
                      <td>{hours(totals.worked)}</td>
                      <td className={totals.short > 0 ? 'is-warn' : undefined}>{totals.short} of {totals.people}{totals.clashes > 0 && <small>{totals.clashes} booked past their day</small>}</td>
                      <td>{ownDay(own)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          {data.unmanaged.length > 0 && (
            <section className="mgr-section" aria-label="Agencies without a manager">
              <h3>Agencies without a manager</h3>
              <ul className="mgr-salaries">
                {data.unmanaged.map((agency) => (
                  <li key={agency.id}><span><b>{agency.name}</b> · {agency.people} {agency.people === 1 ? 'person' : 'people'}</span><Link to={`/admin/agencies/${agency.id}`}>Set a manager</Link></li>
                ))}
              </ul>
            </section>
          )}
        </>
      )}
    </>
  )
}

/** The admin looking at one manager: the same screen the manager has, without the salary panel. */
export function AdminManagerPage() {
  const { id } = useParams()
  const [name, setName] = useState('Manager')
  const load = useCallback((view, date) => (view === 'week' ? authService.getAdminManagerWeek(id, date) : authService.getAdminManagerDay(id, date)), [id])
  const onData = useCallback((data) => setName(data.manager.name), [])
  return (
    <section className="mgr-page">
      <PageHeader title={name} subtitle="The same day and week this manager sees." />
      <ManagerBoard load={load} onData={onData} ownTitle="Manager's own work" projectLinks />
    </section>
  )
}
