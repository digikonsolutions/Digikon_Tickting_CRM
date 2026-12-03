import { useCallback, useState } from 'react'
import { authService } from '../../auth/authService'
import { useAuth } from '../../auth/useAuth'
import { useAsync } from '../../hooks/useAsync'
import { Badge, Button, Card, EmptyState, Input, PageHeader, RelativeTime, Select, Skeleton, Textarea } from '../../components/ui'
import { formatDate } from '../../lib/format'
import { Problem } from './shared'
import { useAction } from './useAction'

// Announcements and policies. Employees read and confirm; administrators publish and see who confirmed.
export function AnnouncementsPage() {
  const { user } = useAuth()
  const admin = user.role === 'admin'
  const load = useCallback(() => authService.listAnnouncements(admin ? 'admin' : 'employee'), [admin])
  const { data, error, reload } = useAsync(load)
  const { act, busy, error: saveError } = useAction(reload)

  return (
    <section className="page ss-page">
      <PageHeader eyebrow={admin ? 'People' : 'Company'} title="Announcements and policies" subtitle={admin ? 'Publish to all employees. A published text cannot be edited: archive it and publish a new one.' : 'Read what the company published, and confirm the ones that ask for it.'} />
      {admin && <PublishForm onPublished={reload} />}
      <Problem error={error ?? saveError} />
      {!data && !error && <Skeleton variant="card" />}
      {data && data.announcements.length === 0 && <EmptyState title="Nothing published yet" />}
      {data?.announcements.map((item) => (
        <Card key={item.id} title={item.title}>
          <div className="ss-stack">
            <div className="ss-row">
              <Badge variant={item.kind === 'policy' ? 'info' : 'slate'}>{item.kind === 'policy' ? 'Policy' : 'Announcement'}</Badge>
              {item.archived_at && <Badge variant="slate">Archived</Badge>}
              <span className="ss-muted"><RelativeTime date={item.published_at} /></span>
            </div>
            <p className="ss-text">{item.body}</p>
            {!admin && item.requires_ack && (item.acknowledged_at
              ? <p className="ss-muted">You confirmed on {formatDate(item.acknowledged_at.slice(0, 10))}.</p>
              : <div className="ss-actions"><Button type="button" size="sm" disabled={busy} onClick={() => act(() => authService.acknowledgeAnnouncement(item.id))}>I have read this</Button></div>)}
            {admin && (
              <>
                {item.requires_ack && <WhoConfirmed id={item.id} confirmed={item.confirmed} total={item.employees} />}
                {!item.archived_at && <div className="ss-actions"><Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => act(() => authService.archiveAnnouncement(item.id))}>Archive</Button></div>}
              </>
            )}
          </div>
        </Card>
      ))}
    </section>
  )
}

function WhoConfirmed({ id, confirmed, total }) {
  const [open, setOpen] = useState(false)
  return (
    <div className="ss-stack">
      <div className="ss-row">
        <strong>{confirmed} of {total} confirmed</strong>
        <Button type="button" size="sm" variant="secondary" aria-expanded={open} onClick={() => setOpen((v) => !v)}>{open ? 'Hide names' : 'Show who'}</Button>
      </div>
      {open && <Names id={id} />}
    </div>
  )
}

function Names({ id }) {
  const load = useCallback(() => authService.getAnnouncement(id), [id])
  const { data, error } = useAsync(load)
  if (error) return <Problem error={error} />
  if (!data) return <Skeleton variant="text" />
  return (
    <ul className="ss-list">
      {data.people.map((person) => (
        <li key={person.id}><span className="ss-main">{person.name}</span>{person.acknowledged_at ? <Badge variant="success">Confirmed {formatDate(person.acknowledged_at.slice(0, 10))}</Badge> : <Badge variant="warning">Not yet</Badge>}</li>
      ))}
    </ul>
  )
}

function PublishForm({ onPublished }) {
  const empty = { kind: 'announcement', title: '', body: '', requires_ack: false }
  const [form, setForm] = useState(empty)
  const { act, busy, error } = useAction(onPublished)
  const set = (key) => (event) => setForm((current) => ({ ...current, [key]: event.target.value }))
  return (
    <Card title="Publish">
      <Problem error={error} />
      <form className="ui-form" onSubmit={async (event) => { event.preventDefault(); if (await act(() => authService.publishAnnouncement(form))) setForm(empty) }}>
        <Select id="an-kind" label="Kind" value={form.kind} onChange={set('kind')}>
          <option value="announcement">Announcement</option>
          <option value="policy">Policy (everyone must confirm)</option>
        </Select>
        <Input id="an-title" label="Title" maxLength={150} value={form.title} onChange={set('title')} />
        <Textarea id="an-body" label="Text" rows={5} maxLength={20000} value={form.body} onChange={set('body')} />
        {form.kind === 'announcement' && <label className="ss-check"><input type="checkbox" checked={form.requires_ack} onChange={(event) => setForm((f) => ({ ...f, requires_ack: event.target.checked }))} /> Ask employees to confirm they read it</label>}
        <div className="ss-actions"><Button type="submit" loading={busy} loadingText="Publishing…" disabled={form.title.trim().length < 3 || form.body.trim().length < 5}>Publish to all employees</Button></div>
      </form>
    </Card>
  )
}
