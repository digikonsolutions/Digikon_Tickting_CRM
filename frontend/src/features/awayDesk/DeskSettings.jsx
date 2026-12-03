import { useId, useState } from 'react'
import { authService, getErrorMessage } from '../../auth/authService'
import { Alert, Button, Card } from '../../components/ui'

const DAYS = [[1, 'Mon'], [2, 'Tue'], [3, 'Wed'], [4, 'Thu'], [5, 'Fri'], [6, 'Sat'], [7, 'Sun']]

const browserTimezone = () => Intl.DateTimeFormat().resolvedOptions().timeZone

function Check({ label, checked, onChange }) {
  return (
    <label className="desk-check">
      <input type="checkbox" checked={checked} onChange={(event) => onChange(event.target.checked)} />
      <span>{label}</span>
    </label>
  )
}

/** The owner's switch and hours. Until first saved, the browser's timezone is proposed. */
export function DeskSettings({ settings, onSaved }) {
  const [form, setForm] = useState(() => ({
    enabled: settings.enabled, away_now: settings.away_now, email_urgent: settings.email_urgent, work_days: settings.work_days,
    work_start: settings.work_start, work_end: settings.work_end, timezone: settings.saved ? settings.timezone : browserTimezone() || settings.timezone,
  }))
  const [state, setState] = useState({ busy: false, error: null, saved: false })
  const fromId = useId()
  const toId = useId()
  const set = (changes) => { setForm((current) => ({ ...current, ...changes })); setState((s) => ({ ...s, saved: false })) }
  const otherZone = browserTimezone() && browserTimezone() !== form.timezone

  async function save(event) {
    event.preventDefault()
    setState({ busy: true, error: null, saved: false })
    try {
      await authService.saveDeskSettings(form)
      setState({ busy: false, error: null, saved: true })
      await onSaved()
    } catch (error) {
      setState({ busy: false, error: getErrorMessage(error), saved: false })
    }
  }

  return (
    <Card title="Away settings" description="When you are away, the assistant replies to your clients. It uses no AI and changes no work.">
      <form className="desk-settings" onSubmit={save}>
        <Check label="Switch on client messages" checked={form.enabled} onChange={(enabled) => set({ enabled })} />
        <Check label="I am away now" checked={form.away_now} onChange={(away_now) => set({ away_now })} />
        <fieldset>
          <legend>My working days (outside these hours I am away)</legend>
          <div className="desk-days">
            {DAYS.map(([day, name]) => (
              <Check
                key={day}
                label={name}
                checked={form.work_days.includes(day)}
                onChange={(on) => set({ work_days: on ? [...form.work_days, day].sort() : form.work_days.filter((d) => d !== day) })}
              />
            ))}
          </div>
        </fieldset>
        <div className="desk-hours">
          <label htmlFor={fromId}>From</label>
          <input id={fromId} className="ui-input" type="time" required value={form.work_start} onChange={(event) => set({ work_start: event.target.value })} />
          <label htmlFor={toId}>To</label>
          <input id={toId} className="ui-input" type="time" required value={form.work_end} onChange={(event) => set({ work_end: event.target.value })} />
        </div>
        <p className="desk-note">
          Times are in {form.timezone}.{' '}
          {otherZone && <button type="button" className="inline-link" onClick={() => set({ timezone: browserTimezone() })}>Use {browserTimezone()}</button>}
        </p>
        <Check label="Also email me when a message is urgent" checked={form.email_urgent} onChange={(email_urgent) => set({ email_urgent })} />
        {state.error && <Alert variant="error">{state.error}</Alert>}
        {state.saved && <Alert variant="success">Saved.</Alert>}
        <div><Button type="submit" disabled={state.busy}>{state.busy ? 'Saving…' : 'Save settings'}</Button></div>
      </form>
    </Card>
  )
}
