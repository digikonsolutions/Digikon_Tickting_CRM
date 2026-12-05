import { useCallback, useState } from 'react'
import { authService } from '../../auth/authService'
import { ApiErrorMessage } from '../auth/components/ApiErrorMessage'
import { Badge, Button, Drawer, EmptyState, Input, Select, Skeleton, Textarea } from '../../components/ui'
import { useAsync } from '../../hooks/useAsync'
import { hours, longDate, shortDay } from './managerFormat'

const CLOSED = ['done', 'cancelled']
const EMPTY = { title: '', description: '', estimated_hours: '', priority: 'normal' }

const span = (ticket) => {
  if (!ticket.start_date) return 'no days yet'
  if (ticket.start_date === ticket.due_date) return shortDay(ticket.start_date)
  return `${shortDay(ticket.start_date)} to ${shortDay(ticket.due_date)}`
}

function AddTicket({ project, date, onAdded }) {
  const suggested = Math.min(project.to_cover, project.room)
  const [form, setForm] = useState({ ...EMPTY, estimated_hours: suggested > 0 ? String(suggested) : '' })
  const [state, setState] = useState({ busy: false, error: null })
  const set = (key) => (event) => setForm((current) => ({ ...current, [key]: event.target.value }))
  const errors = state.error?.errors ?? {}

  async function submit(event) {
    event.preventDefault()
    setState({ busy: true, error: null })
    try {
      const { ticket } = await authService.addManagerTicket(project.id, form)
      setForm(EMPTY)
      setState({ busy: false, error: null })
      onAdded(`${ticket.key ?? ticket.title} added, ${span(ticket)}.`)
    } catch (error) {
      setState({ busy: false, error })
    }
  }

  return (
    <form className="mgr-add" onSubmit={submit} aria-label={`New ticket in ${project.title}`}>
      <h4>New ticket</h4>
      <p className="mgr-muted">
        {project.uncovered_from && `It starts on ${shortDay(project.uncovered_from)}, the first booked time without a ticket. `}
        {project.to_cover > 0 && `${hours(project.to_cover)} covers every booked hour up to ${longDate(date)}.`}
      </p>
      <ApiErrorMessage error={state.error} />
      <Input label="Title" required maxLength={160} value={form.title} onChange={set('title')} error={errors.title?.[0]} />
      <Textarea label="What needs doing" required rows={3} value={form.description} onChange={set('description')} error={errors.description?.[0]} />
      <div className="mgr-add-pair">
        <Input label="Hours" type="number" required min="0.25" step="0.25" max={project.room} value={form.estimated_hours} onChange={set('estimated_hours')} error={errors.estimated_hours?.[0]} />
        <Select label="Priority" value={form.priority} onChange={set('priority')}>
          {['low', 'normal', 'high', 'urgent'].map((value) => <option key={value} value={value}>{value[0].toUpperCase() + value.slice(1)}</option>)}
        </Select>
      </div>
      <div><Button type="submit" loading={state.busy} disabled={state.busy}>Add ticket</Button></div>
    </form>
  )
}

const dayList = (days) => days.map((day) => `${shortDay(day.date)} ${hours(day.hours)}`).join(', ')

/** Pass a ticket nobody has started to someone in the team who has the time. */
function LendTicket({ ticket, date, onLent, onCancel }) {
  const [from, setFrom] = useState(date)
  const [helper, setHelper] = useState('')
  const [reason, setReason] = useState('')
  const [state, setState] = useState({ busy: false, error: null })
  const loader = useCallback(() => authService.getLoanHelpers(ticket.id, from), [ticket.id, from])
  const { data, error, isLoading } = useAsync(loader)
  const helpers = data?.helpers ?? []
  const chosen = helpers.find((row) => String(row.employee.id) === helper && row.days)
  const errors = state.error?.errors ?? {}

  async function submit(event) {
    event.preventDefault()
    setState({ busy: true, error: null })
    try {
      await authService.lendTicket(ticket.id, { helper_id: Number(helper), from, reason })
      onLent(`${ticket.key ?? ticket.title} lent to ${chosen.employee.name}: ${dayList(chosen.days)}.`)
    } catch (failure) {
      setState({ busy: false, error: failure })
    }
  }

  return (
    <form className="mgr-add mgr-lend" onSubmit={submit} aria-label={`Lend ${ticket.title}`}>
      <h4>Lend {ticket.key ?? ticket.title} ({hours(ticket.hours)})</h4>
      <ApiErrorMessage error={error ?? state.error} />
      <Input label="From" type="date" required value={from} onChange={(event) => { setFrom(event.target.value); setHelper('') }} />
      {isLoading && !data ? <Skeleton /> : (
        <Select label="Who helps" required value={helper} onChange={(event) => setHelper(event.target.value)} error={errors.helper_id?.[0]}>
          <option value="">Choose a person</option>
          {helpers.map((row) => (
            <option key={row.employee.id} value={row.employee.id} disabled={!row.days}>
              {row.employee.name} · {row.agency.name} · {row.days ? dayList(row.days) : 'not enough free time'}
            </option>
          ))}
        </Select>
      )}
      <Textarea label="Why" required minLength={5} maxLength={500} rows={2} value={reason} onChange={(event) => setReason(event.target.value)} error={errors.reason?.[0]} />
      <p className="mgr-muted">The ticket's hours stay in this project. The helper sees only this ticket, and both people are told why.</p>
      <div className="mgr-lend-actions">
        <Button type="submit" loading={state.busy} disabled={state.busy || !chosen}>Lend ticket</Button>
        <Button type="button" variant="secondary" onClick={onCancel}>Close</Button>
      </div>
    </form>
  )
}

function ProjectTickets({ project, date, onChanged }) {
  const [state, setState] = useState({ busy: false, error: null })
  const [lending, setLending] = useState(null)
  const open = project.tickets.filter((ticket) => !CLOSED.includes(ticket.status))

  // Two open tickets swap places; finished and cancelled ones keep theirs, as the server wants every ticket listed.
  async function move(index, step) {
    const ids = project.tickets.map((ticket) => ticket.id)
    const from = ids.indexOf(open[index].id)
    const to = ids.indexOf(open[index + step].id)
    ;[ids[from], ids[to]] = [ids[to], ids[from]]
    setState({ busy: true, error: null })
    try {
      await authService.orderManagerTickets(project.id, ids)
      setState({ busy: false, error: null })
      onChanged('Order saved. Ticket days were planned again.')
    } catch (error) {
      setState({ busy: false, error })
    }
  }

  async function approve(ticket) {
    setState({ busy: true, error: null })
    try {
      await authService.approveManagerTicket(ticket.id)
      setState({ busy: false, error: null })
      onChanged(`${ticket.key ?? ticket.title} is approved. Work on it can start.`)
    } catch (error) {
      setState({ busy: false, error })
    }
  }

  async function takeBack(ticket) {
    setState({ busy: true, error: null })
    try {
      await authService.takeBackLoan(ticket.loan.id)
      setState({ busy: false, error: null })
      onChanged(`${ticket.key ?? ticket.title} is back with its project employee.`)
    } catch (error) {
      setState({ busy: false, error })
    }
  }

  return (
    <section className="mgr-project" aria-label={project.title}>
      <h3>{project.title}</h3>
      <p className="mgr-muted">
        {project.agency.name} · {hours(project.hours)} in the project · {hours(project.room)} not on a ticket yet
        {project.awaiting_schedule && ' · waiting for the admin to plan its days'}
      </p>
      <ApiErrorMessage error={state.error} />
      {open.length === 0 ? <p className="mgr-muted">No open tickets.</p> : (
        <ol className="mgr-order">
          {open.map((ticket, index) => (
            <li key={ticket.id}>
              <span>
                <b>{ticket.key}</b> {ticket.title}
                <small>{hours(ticket.hours)} · {span(ticket)} · {ticket.status.replaceAll('_', ' ')}</small>
                {ticket.waiting_confirm && <Badge variant="warning">Waiting for approval</Badge>}
                {ticket.waiting_confirm && <button type="button" className="mgr-link" aria-label={`Approve ${ticket.title}`} disabled={state.busy} onClick={() => approve(ticket)}>Approve</button>}
                {ticket.loan && <Badge variant="info">With {ticket.loan.helper}</Badge>}
                {ticket.loan && <small>Lent because: {ticket.loan.reason}{!ticket.loan.returnable && ' · started, so it stays until done'}</small>}
                {ticket.lendable && <button type="button" className="mgr-link" aria-label={`Lend ${ticket.title}`} onClick={() => setLending(ticket.id)}>Lend to someone free</button>}
                {ticket.loan?.conflicts?.length > 0 && <small className="mgr-warn">Needs moving: {ticket.loan.helper} no longer has the time on {ticket.loan.conflicts.map(shortDay).join(', ')}.</small>}
                {ticket.loan?.returnable && <button type="button" className="mgr-link" aria-label={`Lend ${ticket.title} to someone else`} onClick={() => setLending(ticket.id)}>Lend to someone else</button>}
                {ticket.loan?.returnable && <button type="button" className="mgr-link" aria-label={`Take back ${ticket.title}`} disabled={state.busy} onClick={() => takeBack(ticket)}>Take back</button>}
              </span>
              <span className="mgr-moves">
                <button type="button" aria-label={`Move ${ticket.title} up`} disabled={state.busy || index === 0} onClick={() => move(index, -1)}>↑</button>
                <button type="button" aria-label={`Move ${ticket.title} down`} disabled={state.busy || index === open.length - 1} onClick={() => move(index, 1)}>↓</button>
              </span>
            </li>
          ))}
        </ol>
      )}
      {open.filter((ticket) => ticket.id === lending && (ticket.lendable || ticket.loan?.returnable)).map((ticket) => (
        <LendTicket key={ticket.id} ticket={ticket} date={date} onCancel={() => setLending(null)} onLent={(message) => { setLending(null); onChanged(message) }} />
      ))}
      {project.room > 0
        ? <AddTicket key={`${project.room}-${project.to_cover}`} project={project} date={date} onAdded={onChanged} />
        : <p className="mgr-muted">Every project hour is on a ticket. More work needs more project hours, which the admin or the agency adds.</p>}
    </section>
  )
}

function Projects({ person, date, onChanged }) {
  const loader = useCallback(() => authService.getManagerProjects(person.id, date), [person.id, date])
  const { data, error, isLoading, reload } = useAsync(loader)
  const [done, setDone] = useState('')
  function changed(message) {
    setDone(message)
    reload()
    onChanged()
  }
  return (
    <div className="mgr-projects">
      <ApiErrorMessage error={error} />
      <p role="status" className="mgr-done">{done}</p>
      {isLoading && !data && <Skeleton />}
      {data && data.projects.length === 0 && <EmptyState title="No open project">Tickets can be added once this person has an open project in one of your agencies.</EmptyState>}
      {data?.projects.map((project) => <ProjectTickets key={project.id} project={project} date={date} onChanged={changed} />)}
    </div>
  )
}

/** One person's tickets, project by project, to add to and to put in order. `person` null keeps it closed. */
export function TicketDrawer({ person, date, onClose, onChanged }) {
  return (
    <Drawer open={Boolean(person)} onClose={onClose} title={person ? `Tickets for ${person.name}` : ''} width="lg">
      {person && <Projects person={person} date={date} onChanged={onChanged} />}
    </Drawer>
  )
}
