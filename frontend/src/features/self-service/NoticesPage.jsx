import { useCallback, useState } from 'react'
import { authService } from '../../auth/authService'
import { useAsync } from '../../hooks/useAsync'
import { Badge, Button, Card, EmptyState, Input, PageHeader, RelativeTime, Select, Skeleton, Textarea } from '../../components/ui'
import { formatDate } from '../../lib/format'
import { Problem, StatusChip, Thread, WriteBox } from './shared'
import { useAction } from './useAction'
import { appLocale } from '../../lib/locale'

const TIMES = { computer_active_at: 'Computer last in use', portal_active_at: 'App last in use', check_in_at: 'Checked in', check_out_at: 'Checked out', seen_at: 'Noticed' }
const clock = (iso) => new Date(iso).toLocaleTimeString(appLocale(), { hour: '2-digit', minute: '2-digit' })

function Evidence({ evidence }) {
  const rows = Object.entries(TIMES).filter(([key]) => evidence?.[key])
  return (
    <p className="ss-muted">
      {rows.map(([key, label]) => `${label} ${clock(evidence[key])}`).join(' · ')}{evidence?.timer_running ? ' · A timer was running' : ''}
    </p>
  )
}

// The employee's side: questions about presence to explain, and formal notices to read and answer.
export function NoticesPage() {
  const load = useCallback(() => authService.getMyNotices(), [])
  const { data, error, reload } = useAsync(load)
  const { act, busy, error: saveError } = useAction(reload)

  return (
    <section className="page ss-page">
      <PageHeader eyebrow="Me" title="Questions and notices" subtitle="Explain anything that looks wrong. Nothing is decided automatically." />
      <Problem error={error ?? saveError} />
      {!data && !error && <Skeleton variant="card" />}
      {data && data.cases.length === 0 && data.notices.length === 0 && <EmptyState title="Nothing to answer" />}
      {data?.notices.map((notice) => (
        <Card key={`n${notice.id}`} title={`Notice: ${notice.subject}`}>
          <div className="ss-stack">
            <span className="ss-muted">From {notice.issued_by ?? 'an administrator'} · <RelativeTime date={notice.created_at} /></span>
            <p className="ss-text">{notice.body}</p>
            {notice.acknowledged_at
              ? <p className="ss-muted">You confirmed you read this.</p>
              : <div className="ss-actions"><Button type="button" size="sm" disabled={busy} onClick={() => act(() => authService.acknowledgeNotice(notice.id))}>I have read this</Button></div>}
            <Thread messages={notice.replies} isMine={(m) => !m.from_admin} nameOf={(m) => (m.from_admin ? 'Administrator' : 'You')} />
            <WriteBox id={`reply-${notice.id}`} label="Reply" button="Send reply" busy={busy} onSend={(text) => act(() => authService.replyNotice('employee', notice.id, text))} />
          </div>
        </Card>
      ))}
      {data?.cases.map((item) => (
        <Card key={`c${item.id}`} title={`${item.kind_label}, ${formatDate(item.work_date)}`}>
          <div className="ss-stack">
            <div className="ss-row"><StatusChip status={item.status} /></div>
            <Evidence evidence={item.evidence} />
            {item.explanation && <p className="ss-text"><strong>Your explanation:</strong> {item.explanation}</p>}
            {item.decision_note && <p className="ss-text"><strong>Administrator:</strong> {item.decision_note}</p>}
            {['reminded', 'flagged'].includes(item.status) && (
              <WriteBox id={`explain-${item.id}`} label="What happened? (a meeting, another tool, power or internet, forgot…)" button="Send explanation" minimum={3} busy={busy} onSend={(text) => act(() => authService.explainPresence(item.id, text))} />
            )}
          </div>
        </Card>
      ))}
    </section>
  )
}

const MODES = {
  off: 'Presence checking is off. Set PRESENCE_MODE in the server settings to switch it on.',
  observe: 'Observe only: differences are listed here and employees are not told.',
  remind: 'Employees are reminded. Nothing becomes a flag.',
  flag: 'A difference that stays becomes a flag the employee explains and you decide.',
}

// The administrator's side: decide presence cases, issue notices and read replies.
export function AdminPresencePage() {
  const [status, setStatus] = useState('')
  const loadCases = useCallback(() => authService.listPresenceCases(status), [status])
  const loadNotices = useCallback(() => authService.listNotices(), [])
  const cases = useAsync(loadCases)
  const notices = useAsync(loadNotices)

  return (
    <section className="page ss-page">
      <PageHeader eyebrow="People" title="Presence and notices" subtitle={cases.data ? MODES[cases.data.mode] : 'Differences between attendance and activity, and formal notices.'} />
      <div className="ss-row">
        <Select id="pc-status" label="Cases to show" value={status || cases.data?.status || 'to_decide'} onChange={(event) => setStatus(event.target.value)}>
          <option value="to_decide">To decide</option>
          <option value="observed">Observed only</option>
          <option value="closed">Closed</option>
          <option value="all">All</option>
        </Select>
      </div>
      <Problem error={cases.error} />
      {cases.data && cases.data.cases.length === 0 && <EmptyState title="No cases here" />}
      {cases.data?.cases.map((item) => <CaseCard key={item.id} item={item} onDone={async () => { await cases.reload(); await notices.reload() }} />)}
      {cases.data?.statuses?.length > 0 && (
        <Card title="Statuses set today">
          <ul className="ss-list">
            {cases.data.statuses.map((row) => (
              <li key={row.id}>
                <span className="ss-main"><strong>{row.employee ?? 'Employee'}: {row.label}</strong>{row.note && <span className="ss-muted">{row.note}</span>}</span>
                <span className="ss-muted">{clock(row.from)} to {clock(row.ended_at ?? row.until)}</span>
              </li>
            ))}
          </ul>
        </Card>
      )}
      <IssueNotice employees={notices.data?.employees ?? []} onDone={notices.reload} />
      <Problem error={notices.error} />
      {notices.data?.notices.map((notice) => <AdminNotice key={notice.id} notice={notice} onDone={notices.reload} />)}
    </section>
  )
}

function CaseCard({ item, onDone }) {
  const { act, busy, error } = useAction(onDone)
  const [note, setNote] = useState('')
  const [notice, setNotice] = useState(null)
  const open = ['reminded', 'flagged', 'explained'].includes(item.status)
  const decide = (decision, extra = {}) => act(() => authService.decidePresenceCase(item.id, { decision, note: note.trim() || null, ...extra }))

  return (
    <Card title={`${item.employee?.name ?? 'Employee'}: ${item.kind_label}, ${formatDate(item.work_date)}`}>
      <div className="ss-stack">
        <div className="ss-row"><StatusChip status={item.status} /></div>
        <Evidence evidence={item.evidence} />
        {item.explanation ? <p className="ss-text"><strong>Explanation:</strong> {item.explanation}</p> : open && <p className="ss-muted">No explanation yet.</p>}
        {item.decision_note && <p className="ss-text"><strong>Decision note:</strong> {item.decision_note}</p>}
        <Problem error={error} />
        {open && (
          <>
            <Input id={`note-${item.id}`} label="Note to the employee (optional)" maxLength={2000} value={note} onChange={(event) => setNote(event.target.value)} />
            {notice && (
              <div className="ui-form">
                <Input id={`subject-${item.id}`} label="Notice subject" maxLength={150} value={notice.subject} onChange={(event) => setNotice({ ...notice, subject: event.target.value })} />
                <Textarea id={`body-${item.id}`} label="Notice text" rows={4} maxLength={5000} value={notice.body} onChange={(event) => setNotice({ ...notice, body: event.target.value })} />
              </div>
            )}
            <div className="ss-actions">
              <Button type="button" size="sm" variant="secondary" disabled={busy} onClick={() => decide('accepted')}>Accept</Button>
              <Button type="button" size="sm" variant="secondary" disabled={busy} onClick={() => decide('corrected')} title="Correct the record on the Attendance screen first.">Record corrected</Button>
              {notice
                ? <Button type="button" size="sm" variant="danger" disabled={busy || notice.subject.trim().length < 3 || notice.body.trim().length < 10} onClick={() => decide('noticed', notice)}>Send notice</Button>
                : <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => setNotice({ subject: item.kind_label, body: '' })}>Issue a notice…</Button>}
            </div>
          </>
        )}
      </div>
    </Card>
  )
}

function IssueNotice({ employees, onDone }) {
  const empty = { user_id: '', subject: '', body: '' }
  const [form, setForm] = useState(empty)
  const { act, busy, error } = useAction(onDone)
  const set = (key) => (event) => setForm((current) => ({ ...current, [key]: event.target.value }))
  return (
    <Card title="New notice">
      <Problem error={error} />
      <form className="ui-form" onSubmit={async (event) => { event.preventDefault(); if (await act(() => authService.issueNotice({ ...form, user_id: Number(form.user_id) }))) setForm(empty) }}>
        <Select id="nt-user" label="Employee" value={form.user_id} onChange={set('user_id')}>
          <option value="">Choose an employee</option>
          {employees.map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
        </Select>
        <Input id="nt-subject" label="Subject" maxLength={150} value={form.subject} onChange={set('subject')} />
        <Textarea id="nt-body" label="Text" rows={4} maxLength={5000} value={form.body} onChange={set('body')} />
        <div className="ss-actions"><Button type="submit" loading={busy} loadingText="Sending…" disabled={!form.user_id || form.subject.trim().length < 3 || form.body.trim().length < 10}>Send notice</Button></div>
      </form>
    </Card>
  )
}

function AdminNotice({ notice, onDone }) {
  const { act, busy, error } = useAction(onDone)
  return (
    <Card title={`${notice.employee?.name ?? 'Employee'}: ${notice.subject}`}>
      <div className="ss-stack">
        <div className="ss-row">
          {notice.acknowledged_at ? <Badge variant="success">Read and confirmed</Badge> : <Badge variant="warning">Not confirmed</Badge>}
          <span className="ss-muted"><RelativeTime date={notice.created_at} /></span>
        </div>
        <p className="ss-text">{notice.body}</p>
        <Thread messages={notice.replies} isMine={(m) => m.from_admin} nameOf={(m) => (m.from_admin ? 'Administrator' : notice.employee?.name ?? 'Employee')} />
        <Problem error={error} />
        <WriteBox id={`areply-${notice.id}`} label="Reply" button="Send reply" busy={busy} onSend={(text) => act(() => authService.replyNotice('admin', notice.id, text))} />
      </div>
    </Card>
  )
}
