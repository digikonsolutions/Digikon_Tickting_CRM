import { useCallback, useState } from 'react'
import { authService } from '../../../../auth/authService'
import { useAsync } from '../../../../hooks/useAsync'
import { Alert, Button, Card, EmptyState, Input, Modal, Skeleton, useToast } from '../../../../components/ui'
import { dateLabel, WEEKDAYS } from '../../attendanceFormat'

const firstError = (error, field) => error?.errors?.[field]?.[0]

function WeekdayPicks({ value, onChange, legend }) {
  const toggle = (day) => onChange(value.includes(day) ? value.filter((item) => item !== day) : [...value, day].sort())
  return (
    <fieldset className="att-fieldset">
      <legend className="ui-field-label">{legend}</legend>
      <div className="att-weekday-picks">
        {WEEKDAYS.map((name, index) => (
          <label key={name}><input type="checkbox" checked={value.includes(index + 1)} onChange={() => toggle(index + 1)} />{name}</label>
        ))}
      </div>
    </fieldset>
  )
}

function RulesForm({ settings, onSaved }) {
  const { showToast } = useToast()
  const [form, setForm] = useState(() => ({ ...settings, timezone: settings.timezone ?? '' }))
  const [error, setError] = useState(null)
  const [saving, setSaving] = useState(false)
  const num = (name) => (event) => setForm((current) => ({ ...current, [name]: event.target.value === '' ? '' : Number(event.target.value) }))
  const text = (name) => (event) => setForm((current) => ({ ...current, [name]: event.target.value }))
  const flag = (name) => (event) => setForm((current) => ({ ...current, [name]: event.target.checked }))

  async function submit(event) {
    event.preventDefault()
    setSaving(true)
    setError(null)
    try {
      await authService.saveAdminAttendanceSettings({ ...form, timezone: form.timezone || null })
      showToast('Attendance rules saved.')
      onSaved()
    } catch (reason) {
      setError(reason)
    } finally {
      setSaving(false)
    }
  }

  return (
    <Card title="Working rules" description="The default for everyone. An employee's own schedule can override the shift, the days and the grace period.">
      <form className="ui-form att-form" onSubmit={submit}>
        <Input id="set-tz" label="Default timezone" value={form.timezone} placeholder="Leave empty to use the app timezone" onChange={text('timezone')} error={firstError(error, 'timezone')} helperText="For example Asia/Karachi or Europe/London. Employees with a timezone on their profile use that." />
        <WeekdayPicks legend="Working days" value={form.workdays} onChange={(workdays) => setForm((current) => ({ ...current, workdays }))} />
        {firstError(error, 'workdays') && <p className="att-field-error">{firstError(error, 'workdays')}</p>}
        <div className="att-form-row">
          <Input id="set-start" label="Shift starts" type="time" value={form.start_time} onChange={text('start_time')} error={firstError(error, 'start_time')} />
          <Input id="set-end" label="Shift ends" type="time" value={form.end_time} onChange={text('end_time')} error={firstError(error, 'end_time')} />
          <Input id="set-expected" label="Expected working time (minutes)" type="number" min="60" max="960" value={form.expected_minutes} onChange={num('expected_minutes')} error={firstError(error, 'expected_minutes')} />
          <Input id="set-grace" label="Late grace period (minutes)" type="number" min="0" max="180" value={form.grace_minutes} onChange={num('grace_minutes')} error={firstError(error, 'grace_minutes')} helperText="Checking in within this time after the start is on time." />
          <Input id="set-half" label="Half-day line (minutes)" type="number" min="30" max="720" value={form.half_day_minutes} onChange={num('half_day_minutes')} error={firstError(error, 'half_day_minutes')} helperText="Working less than this is a half day." />
          <Input id="set-break" label="Break allowance (minutes)" type="number" min="0" max="480" value={form.break_allowed_minutes} onChange={num('break_allowed_minutes')} error={firstError(error, 'break_allowed_minutes')} helperText="Longer breaks are flagged, not blocked." />
        </div>
        <label className="att-check"><input type="checkbox" checked={form.overtime_enabled} onChange={flag('overtime_enabled')} /> Count overtime</label>
        {form.overtime_enabled && <Input id="set-ot" label="Overtime starts after (minutes beyond expected)" type="number" min="0" max="240" value={form.overtime_threshold_minutes} onChange={num('overtime_threshold_minutes')} error={firstError(error, 'overtime_threshold_minutes')} />}
        <div className="att-form-row">
          <Input id="set-close" label="Close a forgotten day after (hours past shift end)" type="number" min="1" max="24" value={form.auto_close_hours} onChange={num('auto_close_hours')} error={firstError(error, 'auto_close_hours')} helperText="The day is marked incomplete and counts no working hours until it is corrected. It always closes an hour before the next shift." />
          <Input id="set-window" label="Corrections allowed for the last (days)" type="number" min="1" max="90" value={form.correction_window_days} onChange={num('correction_window_days')} error={firstError(error, 'correction_window_days')} />
        </div>
        <label className="att-check"><input type="checkbox" checked={form.reminders_enabled} onChange={flag('reminders_enabled')} /> Send check-in and check-out reminders</label>
        {form.reminders_enabled && (
          <div className="att-form-row">
            <Input id="set-rin" label="Remind to check in after (minutes past start)" type="number" min="5" max="180" value={form.checkin_reminder_minutes} onChange={num('checkin_reminder_minutes')} error={firstError(error, 'checkin_reminder_minutes')} />
            <Input id="set-rout" label="Remind to check out after (minutes past end)" type="number" min="5" max="240" value={form.checkout_reminder_minutes} onChange={num('checkout_reminder_minutes')} error={firstError(error, 'checkout_reminder_minutes')} />
          </div>
        )}
        {error && !error.errors && <Alert variant="error">{error.message}</Alert>}
        <div className="att-form-actions"><Button type="submit" loading={saving} loadingText="Saving…">Save rules</Button></div>
      </form>
    </Card>
  )
}

function Holidays({ holidays, onChanged }) {
  const { showToast } = useToast()
  const [form, setForm] = useState({ date: '', name: '' })
  const [error, setError] = useState(null)
  const [busy, setBusy] = useState(false)

  async function add(event) {
    event.preventDefault()
    setBusy(true)
    setError(null)
    try {
      await authService.saveAdminHoliday(form)
      setForm({ date: '', name: '' })
      showToast('Holiday saved.')
      onChanged()
    } catch (reason) {
      setError(reason)
    } finally {
      setBusy(false)
    }
  }
  async function remove(holiday) {
    try {
      await authService.deleteAdminHoliday(holiday.id)
      showToast('Holiday removed.')
      onChanged()
    } catch (reason) {
      showToast(reason.message, 'error')
    }
  }

  return (
    <Card title="Company holidays" description="Nobody is expected to work, and nobody is marked absent, on these days.">
      <form className="att-form att-form-row att-holiday-form" onSubmit={add}>
        <Input id="hol-date" label="Date" type="date" required value={form.date} onChange={(event) => setForm((current) => ({ ...current, date: event.target.value }))} error={firstError(error, 'date')} />
        <Input id="hol-name" label="Name" required maxLength={120} value={form.name} onChange={(event) => setForm((current) => ({ ...current, name: event.target.value }))} error={firstError(error, 'name')} />
        <div className="att-form-actions"><Button type="submit" loading={busy} loadingText="Adding…">Add holiday</Button></div>
      </form>
      {holidays.length === 0 ? <EmptyState title="No holidays yet">Add the days your company is closed.</EmptyState> : (
        <ul className="att-list att-holidays">
          {holidays.map((holiday) => (
            <li key={holiday.id}>
              <span><strong>{holiday.name}</strong> · {dateLabel(holiday.date, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' })}</span>
              <button type="button" className="adm-link att-link-button" onClick={() => remove(holiday)} aria-label={`Remove ${holiday.name}`}>Remove</button>
            </li>
          ))}
        </ul>
      )}
    </Card>
  )
}

function ScheduleModal({ employee, schedule, defaults, onClose, onSaved }) {
  const { showToast } = useToast()
  const [form, setForm] = useState(() => ({
    timezone: schedule?.timezone ?? '', workdays: schedule?.workdays ?? [], start_time: schedule?.start_time ?? '', end_time: schedule?.end_time ?? '',
    expected_minutes: schedule?.expected_minutes ?? '', grace_minutes: schedule?.grace_minutes ?? '',
  }))
  const [error, setError] = useState(null)
  const [saving, setSaving] = useState(false)
  const text = (name) => (event) => setForm((current) => ({ ...current, [name]: event.target.value }))

  async function submit(event) {
    event.preventDefault()
    setSaving(true)
    setError(null)
    try {
      await authService.saveAdminSchedule(employee.id, {
        timezone: form.timezone || null, workdays: form.workdays.length ? form.workdays : null, start_time: form.start_time || null, end_time: form.end_time || null,
        expected_minutes: form.expected_minutes === '' ? null : Number(form.expected_minutes), grace_minutes: form.grace_minutes === '' ? null : Number(form.grace_minutes),
      })
      showToast('Schedule saved.')
      onSaved()
    } catch (reason) {
      setError(reason)
    } finally {
      setSaving(false)
    }
  }

  return (
    <Modal open onClose={() => !saving && onClose()} title={`Schedule for ${employee.name}`} footer={null}>
      <form className="ui-form att-form" onSubmit={submit}>
        <p className="att-muted">Leave a field empty to use the organisation's rule ({defaults.start_time}–{defaults.end_time}, {defaults.timezone ?? 'app timezone'}). Clear everything to remove the personal schedule.</p>
        <Input id="sch-tz" label="Timezone" value={form.timezone} placeholder={employee.profile_timezone ?? 'Use the default'} onChange={text('timezone')} error={firstError(error, 'timezone')} />
        <WeekdayPicks legend="Working days (none selected = default)" value={form.workdays} onChange={(workdays) => setForm((current) => ({ ...current, workdays }))} />
        <div className="att-form-row">
          <Input id="sch-start" label="Shift starts" type="time" value={form.start_time} onChange={text('start_time')} error={firstError(error, 'start_time')} />
          <Input id="sch-end" label="Shift ends" type="time" value={form.end_time} onChange={text('end_time')} error={firstError(error, 'end_time')} />
          <Input id="sch-exp" label="Expected minutes" type="number" min="60" max="960" value={form.expected_minutes} onChange={text('expected_minutes')} error={firstError(error, 'expected_minutes')} />
          <Input id="sch-grace" label="Grace (minutes)" type="number" min="0" max="180" value={form.grace_minutes} onChange={text('grace_minutes')} error={firstError(error, 'grace_minutes')} />
        </div>
        {error && !error.errors && <Alert variant="error">{error.message}</Alert>}
        <div className="att-form-actions">
          <Button type="button" variant="secondary" onClick={onClose} disabled={saving}>Cancel</Button>
          <Button type="submit" loading={saving} loadingText="Saving…">Save</Button>
        </div>
      </form>
    </Modal>
  )
}

function Schedules({ data, onChanged }) {
  const [editing, setEditing] = useState(null)
  const byUser = new Map(data.schedules.map((item) => [item.user_id, item]))
  return (
    <Card title="Employee schedules" description="Everyone follows the working rules unless they have a schedule of their own.">
      <div className="att-table-scroll" role="region" aria-label="Employee schedules" tabIndex={0}>
        <table className="att-table">
          <thead><tr><th scope="col">Employee</th><th scope="col">Schedule</th><th scope="col"><span className="sr-only">Edit</span></th></tr></thead>
          <tbody>
            {data.employees.map((employee) => {
              const own = byUser.get(employee.id)
              return (
                <tr key={employee.id}>
                  <th scope="row" data-label="Employee">{employee.name}</th>
                  <td data-label="Schedule">{own ? [own.start_time && own.end_time ? `${own.start_time}–${own.end_time}` : null, own.timezone, own.workdays ? own.workdays.map((day) => WEEKDAYS[day - 1]).join(' ') : null].filter(Boolean).join(' · ') || 'Personal schedule' : <span className="att-muted">Organisation default{employee.profile_timezone ? ` · ${employee.profile_timezone}` : ''}</span>}</td>
                  <td className="att-row-actions"><button type="button" className="adm-link att-link-button" onClick={() => setEditing(employee)} aria-label={`Edit the schedule of ${employee.name}`}>Edit</button></td>
                </tr>
              )
            })}
          </tbody>
        </table>
      </div>
      {editing && <ScheduleModal employee={editing} schedule={byUser.get(editing.id)} defaults={data.settings} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); onChanged() }} />}
    </Card>
  )
}

function Allowances() {
  const { showToast } = useToast()
  const [year, setYear] = useState(() => new Date().getFullYear())
  const load = useCallback(() => authService.getAdminAllowances(year), [year])
  const { data, error, reload } = useAsync(load)

  async function save(employee, type, value) {
    if (value === '' || Number.isNaN(Number(value))) return
    try {
      await authService.saveAdminAllowance({ user_id: employee.id, year, type, days: Number(value) })
      showToast(`${employee.name}: saved.`)
      reload()
    } catch (reason) {
      showToast(reason.message, 'error')
    }
  }

  return (
    <Card title="Leave allowances" description="Days per year. Changing a number overrides the default for that person and year.">
      <div className="att-form-row att-allow-year">
        <Input id="allow-year" label="Year" type="number" min="2020" max="2100" value={year} onChange={(event) => setYear(Number(event.target.value) || year)} />
      </div>
      {error && <Alert variant="error">{error.message}</Alert>}
      {!data && !error && <Skeleton variant="card" />}
      {data && (
        <div className="att-table-scroll" role="region" aria-label="Leave allowances" tabIndex={0}>
          <table className="att-table">
            <thead><tr><th scope="col">Employee</th>{data.types.map((type) => <th key={type.value} scope="col">{type.label}{type.default === null ? ' (no limit)' : ''}</th>)}</tr></thead>
            <tbody>
              {data.employees.map((employee) => (
                <tr key={`${employee.id}-${year}`}>
                  <th scope="row" data-label="Employee">{employee.name}</th>
                  {employee.balances.map((balance) => (
                    <td key={balance.type} data-label={balance.label}>
                      {balance.allowance === null && data.types.find((type) => type.value === balance.type)?.default === null ? <span className="att-muted">No limit</span> : (
                        <input className="att-allowance-input" type="number" min="0" max="366" step="0.5" defaultValue={balance.allowance ?? ''} aria-label={`${balance.label} days for ${employee.name}`} onBlur={(event) => { if (Number(event.target.value) !== balance.allowance) save(employee, balance.type, event.target.value) }} />
                      )}
                      <small> {balance.used} used</small>
                    </td>
                  ))}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Card>
  )
}

export function AdminAttendanceSettingsPage() {
  const load = useCallback(() => authService.getAdminAttendanceSettings(), [])
  const { data, error, reload } = useAsync(load)

  if (error && !data) return <Alert variant="error" title="Could not load settings">{error.message}</Alert>
  if (!data) return <Skeleton variant="card" className="att-skeleton-tall" />

  return (
    <div className="att-stack">
      <div className="att-settings-grid">
        <RulesForm key={JSON.stringify(data.settings)} settings={data.settings} onSaved={reload} />
        <div className="att-col">
          <Holidays holidays={data.holidays} onChanged={reload} />
        </div>
      </div>
      <Schedules data={data} onChanged={reload} />
      <Allowances />
    </div>
  )
}
