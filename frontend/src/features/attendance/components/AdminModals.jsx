import { useState } from 'react'
import { authService } from '../../../auth/authService'
import { Alert, Button, Input, Modal, Textarea, useToast } from '../../../components/ui'
import { dateLabel, timeInputValue } from '../attendanceFormat'

const firstError = (error, field) => error?.errors?.[field]?.[0]

/** An administrator sets a day's times directly. A reason is required and kept in the audit trail. */
export function AdminRecordModal({ open, onClose, onDone, employee, date, record, timezone, today }) {
  const { showToast } = useToast()
  const [form, setForm] = useState(() => ({
    work_date: date,
    check_in: timeInputValue(record?.check_in_at, timezone),
    check_out: timeInputValue(record?.check_out_at, timezone),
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
      await authService.saveAdminAttendanceRecord({
        user_id: employee.id, work_date: form.work_date, check_in: form.check_in, check_out: form.check_out || null,
        check_out_next_day: form.next_day, reason: form.reason.trim(),
      })
      showToast('Attendance saved.')
      onDone?.()
    } catch (reason) {
      setError(reason)
    } finally {
      setSaving(false)
    }
  }

  async function remove() {
    if (form.reason.trim().length < 5) { setError({ errors: { reason: ['Say why you are removing this day (at least 5 characters).'] } }); return }
    setSaving(true)
    try {
      await authService.deleteAdminAttendanceRecord({ user_id: employee.id, work_date: form.work_date, reason: form.reason.trim() })
      showToast('Record removed.')
      onDone?.()
    } catch (reason) {
      setError(reason)
    } finally {
      setSaving(false)
    }
  }

  return (
    <Modal open={open} onClose={() => !saving && onClose()} title={record ? 'Edit attendance' : 'Add attendance'} footer={null}>
      <form className="ui-form att-form" onSubmit={submit}>
        <p className="att-muted"><strong>{employee.name}</strong> · times are in {timezone}.</p>
        <Input id="rec-date" label="Day" type="date" required value={form.work_date} max={today} disabled={Boolean(record)} onChange={set('work_date')} error={firstError(error, 'work_date')} helperText={form.work_date ? dateLabel(form.work_date, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' }) : undefined} />
        <div className="att-form-row">
          <Input id="rec-in" label="Checked in" type="time" required value={form.check_in} onChange={set('check_in')} error={firstError(error, 'check_in')} />
          <Input id="rec-out" label="Checked out" type="time" value={form.check_out} onChange={set('check_out')} error={firstError(error, 'check_out')} helperText="Leave empty if the day is still open." />
        </div>
        <label className="att-check"><input type="checkbox" checked={form.next_day} onChange={set('next_day')} /> Finished after midnight (the next day)</label>
        <Textarea id="rec-reason" label="Reason (kept in the audit trail)" required rows={3} maxLength={500} value={form.reason} onChange={set('reason')} error={firstError(error, 'reason')} />
        {error && !error.errors && <Alert variant="error">{error.message}</Alert>}
        <div className="att-form-actions">
          {record && <Button type="button" variant="danger" onClick={remove} disabled={saving}>Remove record</Button>}
          <Button type="button" variant="secondary" onClick={onClose} disabled={saving}>Cancel</Button>
          <Button type="submit" loading={saving} loadingText="Saving…">Save</Button>
        </div>
      </form>
    </Modal>
  )
}

/** Approve or reject a request. A rejection needs a reason the employee will read. */
export function ReviewModal({ open, onClose, onDone, title, decision, summary, run }) {
  const { showToast } = useToast()
  const [note, setNote] = useState('')
  const [error, setError] = useState(null)
  const [saving, setSaving] = useState(false)
  const approving = decision === 'approve'

  async function submit(event) {
    event.preventDefault()
    setSaving(true)
    setError(null)
    try {
      await run(decision, note.trim() || undefined)
      showToast(approving ? 'Approved.' : 'Rejected.')
      onDone?.()
    } catch (reason) {
      setError(reason)
    } finally {
      setSaving(false)
    }
  }

  return (
    <Modal open={open} onClose={() => !saving && onClose()} title={`${approving ? 'Approve' : 'Reject'} ${title}`} footer={null}>
      <form className="ui-form att-form" onSubmit={submit}>
        {summary}
        <Textarea id="review-note" label={approving ? 'Note to the employee (optional)' : 'Reason (the employee will read this)'} required={!approving} rows={3} maxLength={500} value={note} onChange={(event) => setNote(event.target.value)} error={firstError(error, 'note')} />
        {error && !error.errors?.note && <Alert variant="error">{Object.values(error.errors ?? {}).flat()[0] ?? error.message}</Alert>}
        <div className="att-form-actions">
          <Button type="button" variant="secondary" onClick={onClose} disabled={saving}>Cancel</Button>
          <Button type="submit" variant={approving ? 'primary' : 'danger'} loading={saving} loadingText="Saving…">{approving ? 'Approve' : 'Reject'}</Button>
        </div>
      </form>
    </Modal>
  )
}
