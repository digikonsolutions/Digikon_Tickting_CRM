import { useCallback, useEffect, useState } from 'react'
import { authService } from '../../auth/authService'
import { useAsync } from '../../hooks/useAsync'
import { Button, Input, Select } from '../../components/ui'
import { Problem } from './shared'
import { useAction } from './useAction'
import { appLocale } from '../../lib/locale'

const REFRESH_MS = 20_000
const time = (iso) => new Date(iso).toLocaleTimeString(appLocale(), { hour: '2-digit', minute: '2-digit' })
const length = (minutes) => (minutes < 60 ? `${minutes} minutes` : `${minutes / 60} hour${minutes === 60 ? '' : 's'}`)

// "In a meeting" or "working outside the app", for a while. Shown only while checked in.
export function WorkStatus() {
  const load = useCallback(() => authService.getWorkStatus(), [])
  const { data, reload } = useAsync(load)
  const { act, busy, error } = useAction(reload)
  const [form, setForm] = useState({ kind: 'meeting', minutes: '30', note: '' })
  const set = (key) => (event) => setForm((current) => ({ ...current, [key]: event.target.value }))

  // Checking in or out happens elsewhere on the page, so this looks again now and then.
  useEffect(() => {
    const timer = window.setInterval(reload, REFRESH_MS)
    window.addEventListener('focus', reload)
    return () => { window.clearInterval(timer); window.removeEventListener('focus', reload) }
  }, [reload])

  if (!data?.checked_in) return null

  return (
    <section className="ss-details ss-stack" aria-label="My status">
      <Problem error={error} />
      {data.current ? (
        <div className="ss-row ss-row-center">
          <strong>{data.current.label} until {time(data.current.until)}</strong>
          <Button type="button" size="sm" variant="secondary" disabled={busy} onClick={() => act(() => authService.clearWorkStatus())}>I am back</Button>
        </div>
      ) : (
        <form className="ss-row" onSubmit={(event) => { event.preventDefault(); act(() => authService.setWorkStatus({ kind: form.kind, minutes: Number(form.minutes), note: form.note.trim() || null })) }}>
          <Select id="ws-kind" label="Away from the screen?" value={form.kind} onChange={set('kind')}>
            {data.kinds.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
          </Select>
          <Select id="ws-minutes" label="For" value={form.minutes} onChange={set('minutes')}>
            {data.minutes.map((minutes) => <option key={minutes} value={minutes}>{length(minutes)}</option>)}
          </Select>
          <Input id="ws-note" label="Note (optional, administrators only)" maxLength={150} value={form.note} onChange={set('note')} />
          <Button type="submit" size="sm" disabled={busy}>Set status</Button>
        </form>
      )}
    </section>
  )
}
