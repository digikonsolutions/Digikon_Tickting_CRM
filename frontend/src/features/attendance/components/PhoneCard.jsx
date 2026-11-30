import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Alert, Badge, Button, Card, Input, Modal, useToast } from '../../../components/ui'
import { dateLabel } from '../attendanceFormat'
import { createPhoneKey, phoneCheckSupported } from '../passkey'

const STATE = { approved: ['Approved', 'success'], pending: ['Waiting for approval', 'warning'] }
const day = (iso) => dateLabel(String(iso).slice(0, 10), { month: 'short', day: 'numeric' })
const firstError = (reason) => Object.values(reason.errors ?? {}).flat()[0] ?? reason.message

/** The employee's own phone for attendance: set it up, follow its approval, or report it lost. */
export function PhoneCard({ onChanged }) {
  const { showToast } = useToast()
  const load = useCallback(() => authService.getMyPhones(), [])
  const { data, reload } = useAsync(load)
  const [setting, setSetting] = useState(false)
  const [busy, setBusy] = useState(null)
  if (!data?.phones) return null

  async function changed() {
    await reload()
    onChanged?.()
  }

  async function lost(phone) {
    if (!window.confirm(`Switch off ${phone.label}? It stops working at once, and a new phone needs approval.`)) return
    setBusy(phone.id)
    try {
      await authService.reportPhoneLost(phone.id)
      showToast('That phone is switched off.')
      await changed()
    } catch (reason) {
      showToast(firstError(reason))
    } finally {
      setBusy(null)
    }
  }

  return (
    <Card title="My phone" description="Confirm attendance with your phone's fingerprint, face or screen lock.">
      <div className="att-form">
        {data.mode === 'off' && !data.exemption && <Alert variant="info">The phone check is not switched on yet, so check-in does not ask for your phone. You can set it up now; it is used once an administrator switches the check on.</Alert>}
        {data.exemption && <Alert variant="info">You are excused from the phone check{data.exemption.ends_on ? ` until ${day(data.exemption.ends_on)}` : ''}.</Alert>}
        {data.phones.length === 0 ? <p className="att-muted">No phone set up yet.</p> : (
          <ul className="att-devices">
            {data.phones.map((phone) => (
              <li key={phone.id}>
                <span className="att-devices-main">
                  <strong>{phone.label} <Badge variant={STATE[phone.state]?.[1]}>{STATE[phone.state]?.[0]}</Badge></strong>
                  <small className="att-muted">Added {day(phone.added_at)}{phone.last_used_at ? ` · last used ${day(phone.last_used_at)}` : ''}{phone.synced ? ' · saved to your phone account' : ''}</small>
                </span>
                <Button type="button" size="sm" variant="secondary" loading={busy === phone.id} onClick={() => lost(phone)}>I lost this phone</Button>
              </li>
            ))}
          </ul>
        )}
        <div className="att-quick">
          <Button type="button" variant="secondary" onClick={() => setSetting(true)}>{data.phones.length ? 'Set up a new phone' : 'Set up this phone'}</Button>
        </div>
      </div>
      {setting && <SetUpPhone phonesOnly={data.phones_only} onClose={() => setSetting(false)} onDone={async () => { setSetting(false); showToast('Phone added. An administrator now has to approve it.'); await changed() }} />}
    </Card>
  )
}

function SetUpPhone({ phonesOnly, onClose, onDone }) {
  const [password, setPassword] = useState('')
  const [problem, setProblem] = useState(null)
  const [busy, setBusy] = useState(false)
  const supported = phoneCheckSupported()

  async function submit(event) {
    event.preventDefault()
    setBusy(true)
    setProblem(null)
    try {
      const step = await authService.getPhoneSetupOptions(password)
      let credential
      try {
        credential = await createPhoneKey(step.options)
      } catch (failure) {
        setProblem(failure?.name === 'InvalidStateError' ? 'This phone is already set up.' : 'Set-up was not completed. Check that your phone has a screen lock, then try again.')
        return
      }
      await authService.savePhone({ challenge_id: step.challenge_id, credential })
      await onDone()
    } catch (reason) {
      setProblem(firstError(reason))
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open onClose={() => !busy && onClose()} title="Set up your phone" footer={null}>
      <form className="ui-form att-form" onSubmit={submit}>
        {phonesOnly && <p>Do this on the phone you will use, in its own browser.</p>}
        <p className="att-muted">Your phone creates a key and keeps it. Digikon receives only the public half and the kind of phone. Your fingerprint, face or PIN never leaves the phone. An administrator has to approve the phone before it counts.</p>
        {!supported && <Alert variant="error">This browser cannot do this. Open the page in Chrome or Safari on your phone.</Alert>}
        <Input id="phone-password" label="Your password" type="password" autoComplete="current-password" required value={password} onChange={(event) => setPassword(event.target.value)} />
        {problem && <Alert variant="error">{problem}</Alert>}
        <div className="att-form-actions">
          <Button type="button" variant="secondary" onClick={onClose} disabled={busy}>Cancel</Button>
          <Button type="submit" loading={busy} loadingText="Waiting for your phone…" disabled={!supported || !password}>Continue</Button>
        </div>
      </form>
    </Modal>
  )
}
