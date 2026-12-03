import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Button, Card, useToast } from '../../../components/ui'
import { dateLabel } from '../attendanceFormat'

/**
 * One quiet line under the punch controls: is this connection and browser one the team's rules expect? It says nothing
 * when no rule is switched on, and never shows an address.
 */
export function AccessLine({ access }) {
  if (!access?.enabled) return null
  const lines = []
  if (access.network.mode !== 'off' && access.network.status !== 'exempt') {
    lines.push(access.network.status === 'inside'
      ? { tone: 'ok', text: 'You are on an approved network.' }
      : { tone: 'warn', text: access.network.mode === 'block' ? 'You are not on an approved network, so checking in is switched off here.' : 'You are outside the approved networks. Your punch will be shown to your manager.' })
  }
  if (access.device.mode !== 'off' && access.device.status !== 'exempt') {
    lines.push(access.device.status === 'known'
      ? { tone: 'ok', text: 'This device is registered for you.' }
      : { tone: 'warn', text: access.device.mode === 'block' ? 'This device is not approved yet. Ask your lead to approve it.' : 'This device is new. It is registered when you punch, and your manager will see that.' })
  }
  const phone = access.phone
  if (phone && phone.mode !== 'off') {
    const blocked = phone.mode === 'block'
    const text = {
      ready: 'Your phone will ask you to unlock it when you check in or out.',
      exempt: 'You are excused from the phone check.',
      pending: blocked ? 'Your phone is waiting for approval, so checking in is switched off until then.' : 'Your phone is waiting for approval. Until then your manager sees punches as not verified.',
      none: blocked ? 'Set up your phone under “My phone” to check in.' : 'Set up your phone under “My phone”. Until then your manager sees punches as not verified.',
    }[phone.status]
    if (text) lines.push({ tone: phone.status === 'ready' || phone.status === 'exempt' ? 'ok' : 'warn', text })
  }
  if (lines.length === 0) return null
  return (
    <ul className="att-access-lines" aria-label="Where you are punching from">
      {lines.map((line) => <li key={line.text} className={`is-${line.tone}`}>{line.text}</li>)}
    </ul>
  )
}

/** The employee's registered browsers, with a way to remove one (a lost laptop, an old phone). Hidden when devices are not checked. */
export function DevicesCard({ access }) {
  const { showToast } = useToast()
  const [busy, setBusy] = useState(null)
  const load = useCallback(() => authService.listAttendanceDevices(), [])
  const { data, reload } = useAsync(load)
  if (!access?.enabled || access.device.mode === 'off' || !data) return null

  async function remove(device) {
    setBusy(device.id)
    try {
      await authService.removeAttendanceDevice(device.id)
      showToast(`${device.label} removed.`)
      await reload()
    } catch (reason) {
      showToast(reason.message)
    } finally {
      setBusy(null)
    }
  }

  return (
    <Card title="Your devices" description="Browsers you punch from. Remove one you no longer use. After that, a new browser waits for an administrator to approve it.">
      {data.devices.length === 0 ? <p className="att-muted">No device registered yet. The browser you check in from is registered automatically.</p> : (
        <ul className="att-devices">
          {data.devices.map((device) => (
            <li key={device.id}>
              <span className="att-devices-main">
                <strong>{device.label}{device.current ? ' · this device' : ''}</strong>
                <small className="att-muted">{device.approved ? 'Registered' : 'Waiting for approval'} · last used {dateLabel(String(device.last_seen_at).slice(0, 10), { month: 'short', day: 'numeric' })}</small>
              </span>
              <Button type="button" size="sm" variant="secondary" loading={busy === device.id} onClick={() => remove(device)}>Remove</Button>
            </li>
          ))}
        </ul>
      )}
    </Card>
  )
}
