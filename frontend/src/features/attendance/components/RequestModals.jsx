import { useState } from 'react'
import { authService } from '../../../auth/authService'
import { Alert, Button, Input, Modal, Select, Textarea, useToast } from '../../../components/ui'
import { CORRECTION_KINDS, dateLabel, timeInputValue } from '../attendanceFormat'

const firstError = (error, field) => error?.errors?.[field]?.[0]
const generalError = (error) => (error && !error.errors?.[Object.keys(error.errors ?? {})[0]] ? error.message : null)

/** An employee asks for a missed or wrong day to be fixed. An administrator reviews it. */
export function CorrectionModal({ open, onClose, onDone, initial, schedule, timezone, today }) {
  const { showToast } = useToast()
  const [form, setForm] = useState(() => ({
    work_date: initial?.work_date ?? today,
    kind: initial?.kind ?? 'missed_day',
    check_in: initial?.check_in ?? timeInputValue(initial?.check_in_at, timezone) ?? '',
    check_out: initial?.check_out ?? timeInputValue(initial?.check_out_at, timezone) ?? '',
    next_day: false,
    reason: '',
  }))
  const [error, setError] = useState(null)
  const [saving, setSaving] = useState(false)
  const set = (name) => (event) => setForm((current) => ({ ...current, [name]: event.target.type === 'checkbox' ? event.target.checked : event.target.value }))

  async function submit(event) {
    event.preventDefault()
    setSaving(true)
    setError(null)
    try {
      await authService.requestAttendanceCorrection({
        work_date: form.work_date,
        kind: form.kind,
        check_in: form.check_in || null,
        check_out: form.check_out || null,
        check_out_next_day: form.next_day,
        reason: form.reason.trim(),
      })
      showToast('Correction sent to your administrator.')
      onDone?.()
    } catch (reason) {
      setError(reason)
    } finally {
      setSaving(false)
    }
  }

  const needsIn = form.kind !== 'missed_check_out'
  const needsOut = form.kind !== 'missed_check_in'

  return (
    <Modal open={open} onClose={() => !saving && onClose()} title="Request an attendance correction" footer={null}>
      <form className="ui-form att-form" onSubmit={submit}>
        <p className="att-muted">Tell us what really happened. An administrator reviews it and you get a notification with the decision. Your shift is {schedule.start_time}–{schedule.end_time} ({timezone}).</p>
        <Input id="cor-date" label="Day to correct" type="date" required value={form.work_date} max={today} onChange={set('work_date')} error={firstError(error, 'work_date')} helperText={form.work_date ? dateLabel(form.work_date, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' }) : undefined} />
        <Select id="cor-kind" label="What happened?" value={form.kind} onChange={set('kind')} error={firstError(error, 'kind')}>
          {CORRECTION_KINDS.map((kind) => <option key={kind.value} value={kind.value}>{kind.label}</option>)}
        </Select>
        <div className="att-form-row">
          <Input id="cor-in" label={needsIn ? 'Started at' : 'Started at (optional)'} type="time" required={needsIn} value={form.check_in} onChange={set('check_in')} error={firstError(error, 'check_in')} />
          <Input id="cor-out" label={needsOut ? 'Finished at' : 'Finished at (optional)'} type="time" required={needsOut} value={form.check_out} onChange={set('check_out')} error={firstError(error, 'check_out')} />
        </div>
        <label className="att-check"><input type="checkbox" checked={form.next_day} onChange={set('next_day')} /> I finished after midnight (the next day)</label>
        <Textarea id="cor-reason" label="Reason" required rows={3} maxLength={1000} value={form.reason} onChange={set('reason')} error={firstError(error, 'reason')} helperText="For example: my laptop crashed and I could not check in." />
        {generalError(error) && <Alert variant="error">{generalError(error)}</Alert>}
        <div className="att-form-actions">
          <Button type="button" variant="secondary" onClick={onClose} disabled={saving}>Cancel</Button>
          <Button type="submit" loading={saving} loadingText="Sending…">Send request</Button>
        </div>
      </form>
    </Modal>
  )
}

/** An employee asks for leave. The server counts working days and checks the balance. */
export function LeaveModal({ open, onClose, onDone, types, balances, today }) {
  const { showToast } = useToast()
  const [form, setForm] = useState({ type: types[0]?.value ?? 'annual', start_date: today, end_date: today, half_day: false, reason: '' })
  const [error, setError] = useState(null)
  const [saving, setSaving] = useState(false)
  const set = (name) => (event) => setForm((current) => {
    const value = event.target.type === 'checkbox' ? event.target.checked : event.target.value
    const next = { ...current, [name]: value }
    if (name === 'start_date' && next.end_date < value) next.end_date = value
    if (name === 'half_day' && value) next.end_date = next.start_date
    return next
  })
  const balance = balances.find((row) => row.type === form.type)

  async function submit(event) {
    event.preventDefault()
    setSaving(true)
    setError(null)
    try {
      await authService.requestLeave({ ...form, reason: form.reason.trim() })
      showToast('Leave request sent.')
      onDone?.()
    } catch (reason) {
      setError(reason)
    } finally {
      setSaving(false)
    }
  }

  return (
    <Modal open={open} onClose={() => !saving && onClose()} title="Request leave" footer={null}>
      <form className="ui-form att-form" onSubmit={submit}>
        <Select id="leave-type" label="Type of leave" value={form.type} onChange={set('type')} error={firstError(error, 'type')} helperText={balance ? (balance.remaining === null ? 'No limit for this type.' : `${balance.remaining} day${balance.remaining === 1 ? '' : 's'} left this year.`) : undefined}>
          {types.map((type) => <option key={type.value} value={type.value}>{type.label}</option>)}
        </Select>
        <div className="att-form-row">
          <Input id="leave-start" label="From" type="date" required value={form.start_date} onChange={set('start_date')} error={firstError(error, 'start_date')} />
          <Input id="leave-end" label="To" type="date" required value={form.end_date} min={form.start_date} disabled={form.half_day} onChange={set('end_date')} error={firstError(error, 'end_date')} />
        </div>
        <label className="att-check"><input type="checkbox" checked={form.half_day} onChange={set('half_day')} /> Half day (a single date)</label>
        {firstError(error, 'half_day') && <p className="att-field-error">{firstError(error, 'half_day')}</p>}
        <Textarea id="leave-reason" label="Reason" required rows={3} maxLength={1000} value={form.reason} onChange={set('reason')} error={firstError(error, 'reason')} />
        <p className="att-muted">Weekly offs and company holidays are not counted against your balance.</p>
        {generalError(error) && <Alert variant="error">{generalError(error)}</Alert>}
        <div className="att-form-actions">
          <Button type="button" variant="secondary" onClick={onClose} disabled={saving}>Cancel</Button>
          <Button type="submit" loading={saving} loadingText="Sending…">Send request</Button>
        </div>
      </form>
    </Modal>
  )
}
