import { useCallback, useState } from 'react'
import { authService, getErrorMessage } from '../../../auth/authService'
import { Alert, Badge, Button, Card, Input, PageHeader, Select, Spinner } from '../../../components/ui'
import { useAsync } from '../../../hooks/useAsync'
import { appLocale } from '../../../lib/locale'

const when = (iso) => new Date(iso).toLocaleString(appLocale(), { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
const local = (date) => new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16)

// Who on our team is told first about a critical support ticket, and who is the backup. With nobody on shift the managers
// are told, so a forgotten rota never leaves a critical ticket unannounced. Agencies never see any of this.
export function AdminOnCallPage() {
  const load = useCallback(() => authService.getOnCall(), [])
  const { data, error, reload } = useAsync(load)
  const [form, setForm] = useState(() => ({ user_id: '', starts_at: local(new Date()), ends_at: local(new Date(Date.now() + 8 * 3600000)), note: '' }))
  const [saving, setSaving] = useState(false)
  const [failed, setFailed] = useState(null)
  const set = (field) => (event) => setForm((current) => ({ ...current, [field]: event.target.value }))

  async function add(event) {
    event.preventDefault()
    if (saving) return
    setSaving(true)
    setFailed(null)
    try {
      await authService.addOnCallShift({ ...form, user_id: Number(form.user_id), starts_at: new Date(form.starts_at).toISOString(), ends_at: new Date(form.ends_at).toISOString(), note: form.note.trim() || null })
      await reload()
    } catch (reason) {
      setFailed(getErrorMessage(reason))
    } finally {
      setSaving(false)
    }
  }

  async function remove(id) {
    setFailed(null)
    try {
      await authService.removeOnCallShift(id)
      await reload()
    } catch (reason) {
      setFailed(getErrorMessage(reason))
    }
  }

  if (error) return <Alert variant="error">Could not load the on-call rota.</Alert>
  if (!data) return <Spinner label="Loading the rota" />

  return (
    <div className="page-stack">
      <PageHeader eyebrow="Support" title="On call" subtitle="Who is told first about a critical support ticket. The first person on shift is told first; the others are the backup." />
      <Card title="On call now" description={data.fallback}>
        {data.now.length === 0
          ? <p>Nobody is on shift. The managers will be told.</p>
          : <ol aria-label="On call now">{data.now.map((person, index) => <li key={person.id}><strong>{person.name}</strong> {index === 0 ? <Badge variant="green">First</Badge> : <Badge variant="slate">Backup</Badge>}</li>)}</ol>}
      </Card>
      <Card title="Add a shift">
        <form className="ui-form" onSubmit={add}>
          <Select id="oncall-person" label="Person" required value={form.user_id} onChange={set('user_id')}>
            <option value="">Choose a person</option>
            {data.people.map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
          </Select>
          <Input id="oncall-from" label="From" type="datetime-local" required value={form.starts_at} onChange={set('starts_at')} />
          <Input id="oncall-to" label="Until" type="datetime-local" required value={form.ends_at} onChange={set('ends_at')} />
          <Input id="oncall-note" label="Note" maxLength={200} value={form.note} onChange={set('note')} />
          {failed && <Alert variant="error">{failed}</Alert>}
          <div className="ui-form-actions"><Button type="submit" loading={saving} loadingText="Saving…" disabled={!form.user_id}>Add shift</Button></div>
        </form>
      </Card>
      <Card title="Shifts">
        {data.shifts.length === 0
          ? <p>No shifts yet.</p>
          : (
            <ul className="oncall-shifts" aria-label="Shifts">
              {data.shifts.map((shift) => (
                <li key={shift.id}>
                  <span><strong>{shift.user.name}</strong>{shift.active && <> <Badge variant="green">Now</Badge></>}<br />{when(shift.starts_at)} to {when(shift.ends_at)}{shift.note ? ` · ${shift.note}` : ''}</span>
                  <Button type="button" size="sm" variant="secondary" aria-label={`Remove the shift of ${shift.user.name}, ${when(shift.starts_at)}`} onClick={() => remove(shift.id)}>Remove</Button>
                </li>
              ))}
            </ul>
          )}
      </Card>
    </div>
  )
}
