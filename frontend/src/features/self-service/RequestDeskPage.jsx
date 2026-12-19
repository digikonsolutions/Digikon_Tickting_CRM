import { useCallback, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { authService } from '../../auth/authService'
import { useAuth } from '../../auth/useAuth'
import { useAsync } from '../../hooks/useAsync'
import { Badge, Button, Card, EmptyState, Input, PageHeader, RelativeTime, Select, Skeleton, Textarea, useToast } from '../../components/ui'
import { formatDate } from '../../lib/format'
import { FilePicker, Problem, StatusChip, Thread, WriteBox } from './shared'
import { useAction } from './useAction'
import { appLocale } from '../../lib/locale'

const DECISIONS = { needs_info: 'Ask for more information', approved: 'Approve', refused: 'Refuse', done: 'Mark as done' }
const when = (row) => [row.date_from && formatDate(row.date_from), row.date_to && row.date_to !== row.date_from && `to ${formatDate(row.date_to)}`].filter(Boolean).join(' ')

// The request desk. Employees ask and follow the answer; administrators answer, decide and hand over.
export function RequestDeskPage() {
  const { id } = useParams()
  const { user } = useAuth()
  const scope = user.role === 'admin' ? 'admin' : 'employee'
  const base = scope === 'admin' ? '/admin/requests' : '/my-work/help'
  return id ? <RequestThread key={id} id={id} scope={scope} base={base} /> : <RequestList scope={scope} base={base} />
}

function RequestList({ scope, base }) {
  const admin = scope === 'admin'
  const [filters, setFilters] = useState(admin ? { status: 'waiting', mine: '' } : {})
  const load = useCallback(() => authService.listEmployeeRequests(scope, filters), [scope, filters])
  const { data, error } = useAsync(load)
  const [writing, setWriting] = useState(false)

  return (
    <section className="page ss-page">
      <PageHeader
        eyebrow={admin ? 'People' : 'My day'} title={admin ? 'Employee requests' : 'My requests'}
        subtitle={admin ? 'Answer, decide or hand over what employees ask for.' : 'Ask for anything you need here, and follow the answer.'}
        action={!admin && !writing ? <Button type="button" onClick={() => setWriting(true)}>New request</Button> : null}
      />
      {!admin && (
        <p className="ss-muted">For leave or a missed check-in use <Link to="/my-work/attendance/requests">Attendance requests</Link>. For something confidential use <Link to="/my-work/private-reports">Private reports</Link>.</p>
      )}
      {writing && <RequestForm base={base} onClose={() => setWriting(false)} />}
      {admin && (
        <div className="ss-row">
          <Select id="rq-status" label="Show" value={filters.status} onChange={(event) => setFilters((f) => ({ ...f, status: event.target.value }))}>
            <option value="waiting">Not finished</option>
            <option value="done">Done</option>
            <option value="refused">Refused</option>
            <option value="all">Everything</option>
          </Select>
          <label className="ss-check"><input type="checkbox" checked={filters.mine === '1'} onChange={(event) => setFilters((f) => ({ ...f, mine: event.target.checked ? '1' : '' }))} /> Only mine</label>
        </div>
      )}
      <Problem error={error} />
      {!data && !error && <Skeleton variant="card" />}
      {data && data.requests.length === 0 && !writing && <EmptyState title="No requests">{admin ? 'Nothing is waiting here.' : 'What you ask for appears here, with the replies.'}</EmptyState>}
      {data && data.requests.length > 0 && (
        <ul className="ss-list">
          {data.requests.map((row) => (
            <li key={row.id}>
              <Link className="ss-main" to={`${base}/${row.id}`}>
                <strong>{row.subject}</strong>
                <span className="ss-muted">
                  {row.type_label}{admin ? ` · ${row.employee?.name ?? 'Employee'} · ${row.assignee?.name ?? 'Nobody'} answers` : ''} · <RelativeTime date={row.updated_at} />
                </span>
              </Link>
              {row.overdue && <Badge variant="warning">Reply overdue</Badge>}
              <StatusChip status={row.status} />
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}

function RequestForm({ base, onClose }) {
  const navigate = useNavigate()
  const { showToast } = useToast()
  const load = useCallback(() => authService.getRequestOptions(), [])
  const { data, error } = useAsync(load)
  const [form, setForm] = useState({ type: '', subject: '', details: '', date_from: '', date_to: '', amount: '' })
  const [files, setFiles] = useState([])
  const { act, busy, error: saveError } = useAction()
  const set = (key) => (event) => setForm((current) => ({ ...current, [key]: event.target.value }))
  const problem = (key) => saveError?.errors?.[key]?.[0]
  const type = data?.types.find((item) => item.value === form.type)
  const ready = type && form.subject.trim().length >= 3 && form.details.trim().length >= 5
    && (type.dates === 'none' || form.date_from) && (type.dates !== 'range' || form.date_to) && (!type.amount || form.amount)

  async function submit(event) {
    event.preventDefault()
    if (!ready || busy) return
    await act(async () => {
      const fields = {
        type: type.value, subject: form.subject.trim(), details: form.details.trim(),
        date_from: type.dates === 'none' ? '' : form.date_from, date_to: type.dates === 'range' ? form.date_to : '', amount: type.amount ? form.amount : '',
      }
      const result = await authService.sendEmployeeRequest(fields, files)
      showToast('Your request was sent.')
      navigate(`${base}/${result.request.id}`)
    })
  }

  return (
    <Card title="New request">
      <Problem error={error ?? saveError} />
      <form className="ui-form" onSubmit={submit} noValidate>
        <Select id="rq-type" label="What do you need?" required value={form.type} onChange={set('type')} error={problem('type')} helperText={data ? `A reply is expected within ${data.reply_working_days} working days.` : undefined}>
          <option value="">Choose</option>
          {data?.types.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
        </Select>
        <Input id="rq-subject" label="Subject" required maxLength={150} value={form.subject} onChange={set('subject')} error={problem('subject')} />
        {type && type.dates !== 'none' && (
          <div className="ss-row">
            <Input id="rq-from" label={type.dates === 'range' ? 'From' : 'Date'} type="date" required value={form.date_from} onChange={set('date_from')} error={problem('date_from')} />
            {type.dates === 'range' && <Input id="rq-to" label="To" type="date" required min={form.date_from} value={form.date_to} onChange={set('date_to')} error={problem('date_to')} />}
          </div>
        )}
        {type?.amount && <Input id="rq-amount" label="Amount" type="number" min="1" required value={form.amount} onChange={set('amount')} error={problem('amount')} />}
        <Textarea id="rq-details" label="Details" required rows={5} maxLength={5000} value={form.details} onChange={set('details')} error={problem('details')} />
        <FilePicker id="rq-files" files={files} onChange={setFiles} max={data?.max_files ?? 3} />
        <div className="ss-actions">
          <Button type="button" variant="secondary" onClick={onClose} disabled={busy}>Cancel</Button>
          <Button type="submit" loading={busy} loadingText="Sending…" disabled={!ready}>Send request</Button>
        </div>
      </form>
    </Card>
  )
}

function RequestThread({ id, scope, base }) {
  const load = useCallback(() => authService.getEmployeeRequest(scope, id), [scope, id])
  const { data, error, reload } = useAsync(load)
  const { act, busy, error: saveError } = useAction(reload)
  const [files, setFiles] = useState([])
  const [note, setNote] = useState('')
  const admin = scope === 'admin'

  if (error) return <section className="page ss-page"><Problem error={error} /><Link to={base}>Back to requests</Link></section>
  if (!data) return <section className="page ss-page"><Skeleton variant="card" /></section>
  const row = data.request
  const closed = ['refused', 'done', 'cancelled'].includes(row.status)

  return (
    <section className="page ss-page">
      <PageHeader eyebrow={row.type_label} title={row.subject} subtitle={`${admin ? `From ${row.employee?.name ?? 'an employee'} · ` : ''}${row.assignee?.name ?? 'An administrator'} answers`} action={<Link className="ui-button ui-button-secondary" to={base}>All requests</Link>} />
      <div className="ss-row">
        <StatusChip status={row.status} />
        {row.overdue && <Badge variant="warning">Reply overdue</Badge>}
        {when(row) && <span>{when(row)}</span>}
        {row.amount != null && <span>Amount: {row.amount.toLocaleString(appLocale())}</span>}
      </div>
      <Card title="Request">
        <p className="ss-text">{row.details}</p>
        {row.files.length > 0 && (
          <ul>{row.files.map((file) => <li key={file.id}><a href={authService.requestFileUrl(scope, row.id, file.id)}>{file.name}</a></li>)}</ul>
        )}
      </Card>
      <Thread messages={row.messages} isMine={(m) => m.from_admin === admin} nameOf={(m) => (m.from_admin === admin && !admin ? 'You' : m.author ?? 'Someone')} />
      <Problem error={saveError} />
      {admin && row.moves.length > 0 && (
        <Card title="Decide">
          <div className="ss-stack">
            <Textarea id="rq-note" label="Note to the employee (needed to refuse or to ask for more)" rows={2} maxLength={5000} value={note} onChange={(event) => setNote(event.target.value)} />
            <div className="ss-row">
              {row.moves.map((status) => (
                <Button key={status} type="button" size="sm" variant={status === 'refused' ? 'danger' : 'secondary'} disabled={busy} onClick={async () => { if (await act(() => authService.decideEmployeeRequest(row.id, status, note.trim()))) setNote('') }}>{DECISIONS[status]}</Button>
              ))}
              <Select id="rq-assignee" label="Who answers" value={row.assignee?.id ?? ''} disabled={busy} onChange={(event) => act(() => authService.assignEmployeeRequest(row.id, Number(event.target.value)))}>
                <option value="" disabled>Nobody</option>
                {data.admins?.map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
              </Select>
            </div>
          </div>
        </Card>
      )}
      {!closed && (
        <Card title="Reply">
          <WriteBox id="rq-reply" label="Your message" button="Send reply" busy={busy} onSend={async (text) => { const ok = await act(() => authService.replyEmployeeRequest(scope, row.id, text, files)); if (ok) setFiles([]); return ok }}>
            <FilePicker key={row.files.length} id="rq-reply-files" files={files} onChange={setFiles} />
          </WriteBox>
          {!admin && ['open', 'needs_info'].includes(row.status) && (
            <div className="ss-actions"><Button type="button" variant="ghost" size="sm" disabled={busy} onClick={() => act(() => authService.cancelEmployeeRequest(row.id))}>Withdraw this request</Button></div>
          )}
        </Card>
      )}
    </section>
  )
}
