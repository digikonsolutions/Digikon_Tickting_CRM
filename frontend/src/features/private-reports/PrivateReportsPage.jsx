import { useCallback, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { authService } from '../../auth/authService'
import { useAuth } from '../../auth/useAuth'
import { useAsync } from '../../hooks/useAsync'
import { ApiErrorMessage } from '../auth/components/ApiErrorMessage'
import { Alert, Badge, Button, Card, EmptyState, Input, PageHeader, RelativeTime, Select, Skeleton, Textarea, useToast } from '../../components/ui'
import { FilePicker } from '../self-service/shared'
import './privateReports.css'

const STATUS = {
  new: { label: 'New', variant: 'warning' },
  reviewing: { label: 'Being reviewed', variant: 'info' },
  needs_info: { label: 'More information needed', variant: 'danger' },
  closed: { label: 'Closed', variant: 'slate' },
}
const StatusChip = ({ status }) => <Badge variant={STATUS[status]?.variant}>{STATUS[status]?.label ?? status}</Badge>
const sender = (report) => (report.from ? report.from.name : 'Name hidden')

// Confidential reports: an employee writes to one administrator, and only those two can read them. The same pages
// serve both sides; the server decides what each may see.
export function PrivateReportsPage() {
  const { id } = useParams()
  const { user } = useAuth()
  const scope = user.role === 'admin' ? 'admin' : 'employee'
  const base = scope === 'admin' ? '/admin/private-reports' : '/my-work/private-reports'
  return id ? <ReportThread key={id} id={id} scope={scope} base={base} /> : <ReportList scope={scope} base={base} />
}

function ReportList({ scope, base }) {
  const load = useCallback(() => authService.listPrivateReports(scope), [scope])
  const { data, error, reload } = useAsync(load)
  const [writing, setWriting] = useState(false)
  const mine = scope === 'employee'

  return (
    <section className="page pr-page">
      <PageHeader
        eyebrow="Confidential" title={mine ? 'Private reports' : 'Private reports to you'}
        subtitle={mine ? 'Tell an administrator something in private. Agencies, clients and colleagues can never see it.' : 'Only you and the person who wrote each report can read it.'}
        action={mine && !writing ? <Button type="button" onClick={() => setWriting(true)}>New report</Button> : null}
      />
      {writing && <ReportForm base={base} onClose={() => setWriting(false)} />}
      <ApiErrorMessage error={error} />
      {error && <Button type="button" variant="secondary" size="sm" onClick={reload}>Try again</Button>}
      {!data && !error && <Skeleton variant="card" />}
      {data && data.reports.length === 0 && !writing && <EmptyState title="No reports">{mine ? 'Anything you send appears here, with the replies.' : 'Nothing has been sent to you.'}</EmptyState>}
      {data && data.reports.length > 0 && (
        <ul className="pr-list">
          {data.reports.map((report) => (
            <li key={report.id}>
              <Link to={`${base}/${report.id}`}>
                <strong>{report.subject}</strong>
                <span className="pr-muted">{report.category_label} · {mine ? `To ${report.to?.name ?? 'an administrator'}` : `From ${sender(report)}`} · <RelativeTime date={report.updated_at} /></span>
              </Link>
              <StatusChip status={report.status} />
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}

function ReportForm({ base, onClose }) {
  const navigate = useNavigate()
  const { showToast } = useToast()
  const load = useCallback(() => authService.getPrivateReportOptions(), [])
  const { data, error } = useAsync(load)
  const [form, setForm] = useState({ recipient_id: '', category: '', subject: '', body: '', hide_name: false })
  const [saveError, setSaveError] = useState(null)
  const [sending, setSending] = useState(false)
  const [files, setFiles] = useState([])
  const set = (key) => (event) => setForm((current) => ({ ...current, [key]: event.target.value }))
  const problem = (key) => saveError?.errors?.[key]?.[0]
  const ready = form.recipient_id && form.category && form.subject.trim().length >= 3 && form.body.trim().length >= 10

  async function submit(event) {
    event.preventDefault()
    if (sending || !ready) return
    setSending(true)
    setSaveError(null)
    try {
      const report = { ...form, recipient_id: Number(form.recipient_id), subject: form.subject.trim(), body: form.body.trim() }
      const result = await authService.sendPrivateReport(report, ...(files.length ? [files] : []))
      showToast('Your report was sent.')
      navigate(`${base}/${result.report.id}`)
    } catch (reason) {
      setSaveError(reason)
      setSending(false)
    }
  }

  return (
    <Card title="New private report">
      <ApiErrorMessage error={error ?? (saveError?.errors ? null : saveError)} />
      <form className="ui-form" onSubmit={submit} noValidate>
        <Select id="pr-to" label="Send to" required value={form.recipient_id} onChange={set('recipient_id')} error={problem('recipient_id')} helperText="Only this person can read it. If it is about an administrator, choose a different one.">
          <option value="">Choose an administrator</option>
          {data?.recipients.map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
        </Select>
        <Select id="pr-category" label="About" required value={form.category} onChange={set('category')} error={problem('category')}>
          <option value="">Choose a topic</option>
          {data?.categories.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
        </Select>
        <Input id="pr-subject" label="Subject" required maxLength={150} value={form.subject} onChange={set('subject')} error={problem('subject')} />
        <Textarea id="pr-body" label="What happened?" required rows={6} maxLength={5000} value={form.body} onChange={set('body')} error={problem('body')} helperText="At least 10 characters. Dates and examples help." />
        <FilePicker id="pr-files" files={files} onChange={setFiles} />
        {problem('files') && <p className="ui-field-error" role="alert">{problem('files')}</p>}
        <label className="pr-check"><input type="checkbox" checked={form.hide_name} onChange={(event) => setForm((current) => ({ ...current, hide_name: event.target.checked }))} /> Hide my name from the reader</label>
        <Alert variant="info">Hiding your name removes it from the screens. The system still links the report to your account so replies reach you, and whoever manages the server or database could find it. Leave out details that identify you if that matters. Attached files are renamed for the reader, but a file can still contain your name inside it.</Alert>
        <div className="pr-actions">
          <Button type="button" variant="secondary" onClick={onClose} disabled={sending}>Cancel</Button>
          <Button type="submit" loading={sending} loadingText="Sending…" disabled={!ready}>Send report</Button>
        </div>
      </form>
    </Card>
  )
}

function ReportThread({ id, scope, base }) {
  const load = useCallback(() => authService.getPrivateReport(scope, id), [scope, id])
  const { data, error, reload } = useAsync(load)
  const [text, setText] = useState('')
  const [files, setFiles] = useState([])
  const [busy, setBusy] = useState(false)
  const [saveError, setSaveError] = useState(null)
  const admin = scope === 'admin'

  async function act(call) {
    setBusy(true)
    setSaveError(null)
    try {
      await call()
      await reload()
      return true
    } catch (reason) {
      setSaveError(reason)
      return false
    } finally {
      setBusy(false)
    }
  }

  if (error) return <section className="page pr-page"><ApiErrorMessage error={error} /><Link to={base}>Back to private reports</Link></section>
  if (!data) return <section className="page pr-page"><Skeleton variant="card" /></section>
  const { report } = data
  const writer = admin ? sender(report) : 'You'
  const reader = admin ? 'You' : report.to?.name ?? 'Administrator'

  return (
    <section className="page pr-page">
      <PageHeader eyebrow="Confidential" title={report.subject} subtitle={`${report.category_label} · ${admin ? `From ${sender(report)}` : `To ${report.to?.name ?? 'an administrator'}${report.hide_name ? ' · your name is hidden' : ''}`}`} action={<Link className="ui-button ui-button-secondary" to={base}>All reports</Link>} />
      <div className="pr-status">
        <StatusChip status={report.status} />
        {admin && (
          <Select id="pr-status" label="Status" value={report.status} disabled={busy} onChange={(event) => act(() => authService.setPrivateReportStatus(report.id, event.target.value))}>
            {Object.entries(STATUS).map(([value, item]) => <option key={value} value={value}>{item.label}</option>)}
          </Select>
        )}
      </div>
      <ol className="pr-thread" aria-label="Messages">
        {report.messages.map((message) => (
          <li key={message.id} className={message.from_admin === admin ? 'is-mine' : undefined}>
            <strong>{message.from_admin ? reader : writer}</strong>
            <p>{message.body}</p>
            <small className="pr-muted"><RelativeTime date={message.created_at} /></small>
          </li>
        ))}
      </ol>
      {report.files?.length > 0 && (
        <Card title="Files">
          <ul>
            {report.files.map((file) => (
              <li key={file.id}><a href={authService.privateReportFileUrl(scope, report.id, file.id)}>{file.name}</a> <span className="pr-muted">from {file.from_admin ? reader : writer}</span></li>
            ))}
          </ul>
        </Card>
      )}
      <Card title="Reply">
        <ApiErrorMessage error={saveError?.errors ? null : saveError} />
        <form className="ui-form" onSubmit={async (event) => { event.preventDefault(); if (await act(() => authService.replyPrivateReport(scope, report.id, text.trim(), ...(files.length ? [files] : [])))) { setText(''); setFiles([]) } }}>
          <Textarea id="pr-reply" label="Your message" rows={4} maxLength={5000} value={text} onChange={(event) => setText(event.target.value)} error={saveError?.errors?.body?.[0]} />
          <FilePicker key={report.files?.length ?? 0} id="pr-reply-files" files={files} onChange={setFiles} />
          {saveError?.errors?.files && <p className="ui-field-error" role="alert">{saveError.errors.files[0]}</p>}
          <div className="pr-actions"><Button type="submit" loading={busy} loadingText="Sending…" disabled={text.trim().length < 2}>Send reply</Button></div>
        </form>
      </Card>
    </section>
  )
}
