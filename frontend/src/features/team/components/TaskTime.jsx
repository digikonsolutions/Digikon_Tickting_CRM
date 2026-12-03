import { useState } from 'react'
import { authService } from '../../../auth/authService'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, FieldRow, Input, useToast } from '../../../components/ui'
import { formatDate } from '../../../lib/format'
import { announceTimerChanged, formatMinutes } from '../../time/timeEvents'
import { today } from '../teamTasks'
import { TaskTimerButton } from './TaskTimerButton'

/** Time on one task: the timer, adding time by hand, and the entries this person may see. */
export function TaskTime({ task, isAdmin, closed, onChanged }) {
  const { showToast } = useToast()
  const [form, setForm] = useState(null)
  const [removing, setRemoving] = useState(null)
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  const canAdd = !closed && task.permissions.log_time

  async function run(action, message) {
    setBusy(true)
    setFailure(null)
    try {
      await action()
      setForm(null)
      setRemoving(null)
      setReason('')
      showToast(message)
      onChanged()
    } catch (error) {
      setFailure(error)
    } finally {
      setBusy(false)
    }
  }

  const minutes = form ? (Number(form.hours) || 0) * 60 + (Number(form.minutes) || 0) : 0

  function add(event) {
    event.preventDefault()
    run(() => authService.logTeamTime(task.id, { entryDate: form.date, minutes, note: form.note.trim() }), 'Time added.')
  }

  const remove = (entry) => run(async () => {
    await authService.deleteTimeEntry(entry.id, isAdmin ? reason.trim() : undefined)
    announceTimerChanged()
  }, 'Time entry removed.')

  return (
    <section>
      <h3>Time</h3>
      <p className="team-meta">
        {formatMinutes(task.logged_minutes)} logged{task.estimate_hours ? ` of ${task.estimate_hours} h estimated` : ''}
      </p>
      <div className="team-actions">
        {!closed && <TaskTimerButton task={task} />}
        {canAdd && !form && <Button type="button" size="sm" variant="ghost" onClick={() => setForm({ date: today(), hours: '', minutes: '', note: '' })}>Add time</Button>}
      </div>

      {form && (
        <form className="ui-form team-time-form" onSubmit={add} noValidate>
          <FieldRow columns={3}>
            <Input label="Date" type="date" max={today()} value={form.date} onChange={(event) => setForm({ ...form, date: event.target.value })} />
            <Input label="Hours" type="number" min="0" max="12" value={form.hours} onChange={(event) => setForm({ ...form, hours: event.target.value })} />
            <Input label="Minutes" type="number" min="0" max="59" value={form.minutes} onChange={(event) => setForm({ ...form, minutes: event.target.value })} />
          </FieldRow>
          <Input label="Note (optional)" maxLength={500} value={form.note} onChange={(event) => setForm({ ...form, note: event.target.value })} />
          <div className="team-actions">
            <Button type="submit" size="sm" loading={busy} disabled={minutes < 1}>Save time</Button>
            <Button type="button" size="sm" variant="ghost" onClick={() => setForm(null)}>Cancel</Button>
          </div>
        </form>
      )}

      <ApiErrorMessage error={failure} />

      <ul className="team-subtasks">
        {task.time_entries.map((entry) => (
          <li key={entry.id}>
            <strong>{formatMinutes(entry.minutes)}</strong>
            <span className="team-meta">{formatDate(entry.entry_date)} · {entry.user.name}{entry.note ? ` · ${entry.note}` : ''}</span>
            {!closed && entry.can_modify && removing !== entry.id && (
              <Button type="button" size="sm" variant="ghost" aria-label={`Remove ${formatMinutes(entry.minutes)} on ${entry.entry_date}`} onClick={() => { setRemoving(entry.id); setReason('') }}>Remove</Button>
            )}
            {removing === entry.id && (
              <span className="team-actions">
                {isAdmin && <Input aria-label="Reason for removing" placeholder="Reason" value={reason} onChange={(event) => setReason(event.target.value)} />}
                <Button type="button" size="sm" variant="danger" loading={busy} disabled={isAdmin && reason.trim().length < 3} onClick={() => remove(entry)}>Remove it</Button>
                <Button type="button" size="sm" variant="ghost" onClick={() => setRemoving(null)}>Keep it</Button>
              </span>
            )}
          </li>
        ))}
      </ul>
    </section>
  )
}
