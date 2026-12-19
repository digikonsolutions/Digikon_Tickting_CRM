import { useCallback, useState } from 'react'
import { authService } from '../../auth/authService'
import { useAsync } from '../../hooks/useAsync'
import { Alert, Button, Icon, Input } from '../../components/ui'
import './conversation.css'

const EMPTY = { service: '', login: '', secret: '', url: '' }

// A login stays hidden until asked for, so it is not on screen while someone is just reading.
function Entry({ entry, canEdit, onRemove }) {
  const [shown, setShown] = useState(false)
  return (
    <li>
      <div>
        <strong>{entry.service}</strong>
        {entry.url && <a href={entry.url} target="_blank" rel="noreferrer">{entry.url}</a>}
      </div>
      <dl>
        {entry.login && <><dt>Login</dt><dd>{entry.login}</dd></>}
        {entry.secret && <><dt>Password</dt><dd>{shown ? entry.secret : '••••••••'}</dd></>}
      </dl>
      <div className="access-actions">
        {entry.secret && <Button type="button" size="sm" variant="ghost" aria-pressed={shown} onClick={() => setShown(!shown)}>{shown ? 'Hide' : 'Show'}</Button>}
        {canEdit && <Button type="button" size="sm" variant="ghost" aria-label={`Remove ${entry.service}`} onClick={() => onRemove(entry)}>Remove</Button>}
      </div>
    </li>
  )
}

export function AccessBox({ ticketId }) {
  const load = useCallback(() => authService.listTicketAccess(ticketId), [ticketId])
  const { data, error, reload } = useAsync(load)
  const [form, setForm] = useState(null)
  const [problem, setProblem] = useState(null)
  const [busy, setBusy] = useState(false)

  if (error) return <Alert variant="error">{error.message}</Alert>
  const entries = data?.entries ?? []
  // Nothing to show and nothing to add: the box stays out of the way.
  if (!data || (!entries.length && !data.can_edit)) return null

  async function run(task) {
    setBusy(true)
    setProblem(null)
    try {
      await task()
      await reload()
      return true
    } catch (reason) {
      setProblem(reason)
      return false
    } finally {
      setBusy(false)
    }
  }

  async function save(event) {
    event.preventDefault()
    if (await run(() => authService.addTicketAccess(ticketId, form))) setForm(null)
  }

  const field = (name, label, props = {}) => (
    <Input label={label} value={form[name]} onChange={(event) => setForm({ ...form, [name]: event.target.value })} error={problem?.errors?.[name]?.[0]} {...props} />
  )

  return (
    <section className="access-box" aria-label="Share access">
      <header>
        <h3><Icon name="shield" size={17} /> Share access</h3>
        {data.can_edit && !form && <Button type="button" size="sm" variant="secondary" onClick={() => setForm(EMPTY)}>Add login</Button>}
      </header>
      <p className="ui-field-help">
        {data.can_edit ? 'Put logins here, not in messages. They are stored encrypted and only the people on this ticket can see them.' : 'Logins shared for this ticket.'}
      </p>
      {problem && !problem.errors && <Alert variant="error">{problem.message}</Alert>}
      {entries.length > 0 && (
        <ul className="access-list">
          {entries.map((entry) => <Entry key={entry.id} entry={entry} canEdit={data.can_edit} onRemove={(item) => run(() => authService.removeTicketAccess(ticketId, item.id))} />)}
        </ul>
      )}
      {form && (
        <form className="access-form" onSubmit={save}>
          {field('service', 'Service', { required: true, placeholder: 'Website admin' })}
          {field('url', 'Web address', { type: 'url', placeholder: 'https://' })}
          {field('login', 'Login', { autoComplete: 'off' })}
          {field('secret', 'Password', { autoComplete: 'off' })}
          <div className="access-actions">
            <Button type="submit" size="sm" loading={busy} disabled={!form.service.trim() || (!form.login && !form.secret)}>Save login</Button>
            <Button type="button" size="sm" variant="secondary" disabled={busy} onClick={() => { setForm(null); setProblem(null) }}>Cancel</Button>
          </div>
        </form>
      )}
    </section>
  )
}
