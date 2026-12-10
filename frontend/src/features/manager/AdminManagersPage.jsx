import { useCallback, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { authService } from '../../auth/authService'
import { ApiErrorMessage } from '../auth/components/ApiErrorMessage'
import { Avatar, EmptyState, PageHeader, Skeleton } from '../../components/ui'
import { useAsync } from '../../hooks/useAsync'
import { DateBar, ManagerBoard, useBoardAddress } from './ManagerBoard'
import { ManagerWeekCard } from './WeekFigures'
import { toDateStr } from '../../lib/format'
import { hours, longDate } from './managerFormat'
import './manager.css'

const ownDay = (own) => {
  if (!own) return 'No project work of their own'
  if (own.day === 0 && own.booked === 0) return 'Off'
  return `${hours(own.booked)} of ${hours(own.day)} booked · ${hours(own.worked)} worked`
}

const plural = (count, one, many) => `${count} ${count === 1 ? one : many}`

/** What is wrong with one person's day, and what the manager should do about it. */
const reason = (person) => {
  if (person.state === 'clash') return `${hours(person.over)} more booked than they can work. Move some of it to someone else.`
  if (person.state === 'no_tickets') return `${hours(person.without_ticket)} booked but no ticket, so they do not know what to work on. Add a ticket.`
  const parts = [`${hours(person.free)} with nothing booked. Give them work or lend them a ticket.`]
  if (person.without_ticket > 0) parts.push(`Also ${hours(person.without_ticket)} booked without a ticket.`)
  return parts.join(' ')
}

/** One sentence for the whole card: is this manager's team sorted for the day? */
const verdict = (totals, attention) => {
  if (totals.people === 0) return ['No one works in their agencies yet.', 'quiet']
  if (totals.day === 0) return ['Day off for the whole team.', 'quiet']
  if (attention.length === 0) return [`All ${plural(totals.people, 'person', 'people')} have a full day, and every hour has a ticket.`, 'ok']
  return [`${attention.length} of ${plural(totals.people, 'person needs', 'people need')} attention today.`, totals.clashes > 0 ? 'bad' : 'warn']
}

function ManagerCard({ manager, agencies, totals, own, attention = [], suffix }) {
  const [text, tone] = verdict(totals, attention)
  const link = `/admin/managers/${manager.id}${suffix}`
  return (
    <article className="mgr-line" aria-label={manager.name}>
      <header className="mgr-line-head">
        <Link className="mgr-who" to={link}><Avatar name={manager.name} src={manager.photo_url} /><span><b>{manager.name}</b><small>{plural(agencies.length, 'agency', 'agencies')} · {plural(totals.people, 'person', 'people')} in their team</small></span></Link>
        <Link className="mgr-link" to={link}>Open their day</Link>
      </header>
      {!manager.can_open_screen && <p className="mgr-verdict is-bad">They are account manager of an agency but do not have the Agency manager permission, so they cannot open their screen.</p>}
      <p className={`mgr-verdict is-${tone}`}>{text}</p>
      {attention.length > 0 && (
        <ul className="mgr-attn">
          {attention.map((person) => (
            <li key={person.employee.id} className={`is-${person.state}`}><Avatar name={person.employee.name} src={person.employee.photo_url} size="sm" /><span><b>{person.employee.name}</b>{reason(person)}</span></li>
          ))}
        </ul>
      )}
      <dl className="mgr-facts">
        <div><dt>Team hours booked</dt><dd>{hours(totals.booked)} of {hours(totals.day)}</dd></div>
        <div><dt>Team hours worked so far</dt><dd>{hours(totals.worked)}</dd></div>
        <div><dt>Their own work</dt><dd>{ownDay(own)}</dd></div>
      </dl>
      <p className="mgr-muted">Agencies: {agencies.length === 0 ? 'none yet' : agencies.map((agency) => agency.name).join(', ')}</p>
    </article>
  )
}

const SUBTITLE = {
  day: 'Is every manager’s team sorted for the day? Each line says what is still missing and who it is about.',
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
          {data.managers.length === 0 ? <EmptyState title="No managers yet">Follow the steps above to set one up.</EmptyState> : (
            <>
              <p className="mgr-help"><b>How to read this.</b> A short day is a working day where someone had empty hours or hours without a ticket. Each manager's line names who had them. The figures below it say how the work went: hours worked, tickets finished on time, overdue and sent back. Read them together; there is no single score.</p>
              <div className="mgr-lines">
                {data.managers.map((row) => <ManagerWeekCard key={row.manager.id} {...row} suffix={`?view=week&date=${data.from}`} />)}
              </div>
            </>
          )}
        </>
      )}
    </>
  )
}

/** Where a manager is made and given agencies: two places elsewhere in the admin, linked from here. */
function SetUp({ open }) {
  return (
    <details className="mgr-setup" open={open}>
      <summary>Add a manager or give a manager an agency</summary>
      <ol>
        <li><b>Make someone a manager.</b> Open <Link to="/admin/employees">Employees</Link>, choose the person (or <Link to="/admin/employees/new">create an employee</Link> first), open the <b>Permissions</b> tab, turn on <b>Agency manager</b> and save.</li>
        <li><b>Give them an agency.</b> Open <Link to="/admin/agencies">Agencies</Link>, choose the agency, click <b>Edit agency</b>, pick them as <b>Account manager</b> and save. For a new agency, pick the account manager in the new-agency form.</li>
        <li><b>Done.</b> They now see <b>Managed team</b> in their menu, with everyone working for that agency, and they appear here. An agency has one manager; picking another moves it.</li>
      </ol>
    </details>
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
      <SetUp />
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
            <EmptyState title="No managers yet">Follow the steps above to set one up.</EmptyState>
          ) : (
            <>
              <p className="mgr-help"><b>How to read this.</b> Everyone works 6 hours a day. A manager makes sure each person in their agencies has those hours booked on a project, and that every booked hour has a ticket saying what to do. A line turns orange or red when someone still has empty hours, hours without a ticket, or more work than fits in their day.</p>
              <div className="mgr-lines">
                {data.managers.map((row) => <ManagerCard key={row.manager.id} {...row} suffix={suffix} />)}
              </div>
            </>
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
