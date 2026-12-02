import { useCallback } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'

// Where each set-up card sits on the Attendance page. The page scrolls to it.
export const COMPUTER_ANCHOR = 'work-computer'
export const PHONE_ANCHOR = 'my-phone'

function deviceRow({ key, label, hint, device, anchor }) {
  const off = device.mode === 'off'
  const to = `/my-work/attendance#${anchor}`
  const later = off ? ' It is not required yet.' : ''
  switch (device.status) {
    case 'ready':
      return { key, label, tone: 'ok', state: 'Connected', text: `${label} is approved.${key === 'computer' && !off && !device.session ? ' Check in on it to start work.' : ''}` }
    case 'exempt':
      return { key, label, tone: 'ok', state: 'Excused', text: 'An administrator excused you from this check.' }
    case 'pending':
      return { key, label, tone: 'warn', state: 'Waiting for approval', text: 'An administrator has to approve it. You do not need to do anything else.' }
    default:
      return { key, label, tone: off ? 'muted' : 'warn', state: 'Not set up', text: `${hint}${later}`, action: { to, label: 'Turn it on' } }
  }
}

/**
 * Employee home: which of the devices that confirm attendance and work are connected, with one button to the place that
 * sets up the missing one. A device the company does not check yet is still listed, quietly, so it can be set up early.
 */
export function DeviceStatus({ access }) {
  const loadExtension = useCallback(() => authService.getBrowserTrackingStatus().catch(() => null), [])
  const { data: tracking } = useAsync(loadExtension)

  const rows = []
  if (access?.computer) rows.push(deviceRow({ key: 'computer', label: 'Work computer', hint: 'Register your laptop or PC with its own unlock (Windows Hello, Touch ID or PIN). Do it on that computer.', device: access.computer, anchor: COMPUTER_ANCHOR }))
  if (access?.phone) rows.push(deviceRow({ key: 'phone', label: 'Phone', hint: 'Register your phone with its fingerprint, face or screen lock. Do it on the phone.', device: access.phone, anchor: PHONE_ANCHOR }))
  if (tracking?.extension_required) {
    rows.push(tracking.extension_connected && tracking.consented
      ? { key: 'extension', label: 'Browser extension', tone: 'ok', state: 'Connected', text: 'Your work browser is connected.' }
      : {
        key: 'extension', label: 'Browser extension', tone: 'warn', state: tracking.consented ? 'Not connected' : 'Notice not accepted',
        text: tracking.consented ? 'Open Chrome or Edge with the Digikon extension installed and stay signed in.' : 'Sign out and in again to accept the work activity notice.',
        link: tracking.consented && tracking.extension_install_url ? { href: tracking.extension_install_url, label: 'Install the extension' } : null,
      })
  }
  if (rows.length === 0) return null

  const missing = rows.filter((row) => row.tone === 'warn').length

  return (
    <section className="att-devstatus" aria-label="My devices">
      <header>
        <h2>My devices</h2>
        <span className={`att-devstatus-sum ${missing ? 'is-warn' : 'is-ok'}`}>{missing ? `${missing} to fix` : 'All set'}</span>
      </header>
      <ul>
        {rows.map((row) => (
          <li key={row.key} className={`is-${row.tone}`}>
            <span className="att-devstatus-main">
              <strong>{row.label}</strong>
              <small>{row.text}</small>
            </span>
            <span className="att-devstatus-state">{row.state}</span>
            {row.action && <Link className="ui-button ui-button-primary ui-button-sm" to={row.action.to}>{row.action.label}</Link>}
            {row.link && <a className="ui-button ui-button-secondary ui-button-sm" href={row.link.href} target="_blank" rel="noreferrer">{row.link.label}</a>}
          </li>
        ))}
      </ul>
    </section>
  )
}
