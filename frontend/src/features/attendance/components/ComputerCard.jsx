import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Alert, Badge, Button, Card, Input, Modal, useToast } from '../../../components/ui'
import { dateLabel } from '../attendanceFormat'
import { createPhoneKey, phoneCheckSupported, signWithPhone } from '../passkey'

const STATE = { approved: ['Approved', 'success'], pending: ['Waiting for approval', 'warning'] }
const day = (iso) => dateLabel(String(iso).slice(0, 10), { month: 'short', day: 'numeric' })
const firstError = (reason) => Object.values(reason.errors ?? {}).flat()[0] ?? reason.message
const MODE_TEXT = {
  block: 'Strict: you can only check in and start work from your registered work computer.',
  flag: 'You can work from any computer for now, but work started elsewhere is shown to an administrator.',
  reason: 'Work started from another computer is shown to an administrator.',
}

/** The employee's own work laptop or PC: register it, verify it for this browser, or remove it. */
export function ComputerCard({ onChanged }) {
  const { showToast } = useToast()
  const load = useCallback(() => authService.getMyComputers(), [])
  const { data, reload } = useAsync(load)
  const [setting, setSetting] = useState(false)
  const [busy, setBusy] = useState(null)
  if (!data?.computers) return null

  async function changed() {
    await reload()
    onChanged?.()
  }

  async function remove(computer) {
    if (!window.confirm(`Remove ${computer.label}? It stops working at once, and a new computer needs approval.`)) return
    setBusy(computer.id)
    try {
      await authService.removeComputer(computer.id)
      showToast('That computer is removed.')
      await changed()
    } catch (reason) {
      showToast(firstError(reason))
    } finally {
      setBusy(null)
    }
  }

  async function verify() {
    setBusy('verify')
    try {
      const step = await authService.getComputerChallenge('work_session')
      if (!step?.needed) {
        showToast('Nothing to verify yet: your computer must be approved first.')
        return
      }
      await authService.verifyComputer({ challenge_id: step.challenge_id, credential: await signWithPhone(step.options) })
      showToast('This browser is verified for work.')
      await changed()
    } catch (reason) {
      showToast(reason?.name === 'NotAllowedError' ? 'The unlock was not completed.' : firstError(reason))
    } finally {
      setBusy(null)
    }
  }

  const approved = data.computers.some((computer) => computer.state === 'approved')

  return (
    <Card title="My work computer" description="Check in and start work only from your registered laptop or PC, confirmed with its own unlock.">
      <div className="att-form">
        {data.mode === 'off' && !data.exemption && <Alert variant="info">The work computer rule is not switched on yet. You can register your computer now; it is used once an administrator switches the rule on.</Alert>}
        {MODE_TEXT[data.mode] && !data.exemption && <p className="att-muted">{MODE_TEXT[data.mode]}</p>}
        {data.exemption && <Alert variant="info">You are excused from the work computer rule{data.exemption.ends_on ? ` until ${day(data.exemption.ends_on)}` : ''}.</Alert>}
        {data.computers.length === 0 ? <p className="att-muted">No work computer registered yet.</p> : (
          <ul className="att-devices">
            {data.computers.map((computer) => (
              <li key={computer.id}>
                <span className="att-devices-main">
                  <strong>{computer.label} <Badge variant={STATE[computer.state]?.[1]}>{STATE[computer.state]?.[0]}</Badge></strong>
                  <small className="att-muted">Added {day(computer.added_at)}{computer.last_used_at ? ` · last used ${day(computer.last_used_at)}` : ''}</small>
                </span>
                <Button type="button" size="sm" variant="secondary" loading={busy === computer.id} onClick={() => remove(computer)}>Remove</Button>
              </li>
            ))}
          </ul>
        )}
        {approved && data.mode !== 'off' && (
          <p className={data.session ? 'att-muted' : undefined}>
            {data.session ? 'This browser is verified for work.' : 'This browser is not verified yet. Verify it to start work, or check in here.'}
          </p>
        )}
        <div className="att-quick">
          <Button type="button" variant="secondary" onClick={() => setSetting(true)}>{data.computers.length ? 'Register a new computer' : 'Register this computer'}</Button>
          {approved && data.mode !== 'off' && !data.session && <Button type="button" loading={busy === 'verify'} onClick={verify}>Verify this computer</Button>}
        </div>
      </div>
      {setting && <SetUp onClose={() => setSetting(false)} onDone={async () => { setSetting(false); showToast('Computer added. An administrator now has to approve it.'); await changed() }} />}
    </Card>
  )
}

function SetUp({ onClose, onDone }) {
  const [password, setPassword] = useState('')
  const [problem, setProblem] = useState(null)
  const [busy, setBusy] = useState(false)
  const supported = phoneCheckSupported()

  async function submit(event) {
    event.preventDefault()
    setBusy(true)
    setProblem(null)
    try {
      const step = await authService.getComputerSetupOptions(password)
      let credential
      try {
        credential = await createPhoneKey(step.options)
      } catch (failure) {
        setProblem(failure?.name === 'InvalidStateError' ? 'This computer is already registered.' : 'Set-up was not completed. Check that this computer has Windows Hello, Touch ID or a PIN set up, then try again.')
        return
      }
      await authService.saveComputer({ challenge_id: step.challenge_id, credential })
      await onDone()
    } catch (reason) {
      setProblem(firstError(reason))
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open onClose={() => !busy && onClose()} title="Register your work computer" footer={null}>
      <form className="ui-form att-form" onSubmit={submit}>
        <p>Do this on the laptop or PC you work on, in its own browser. A phone or tablet cannot be registered here.</p>
        <p className="att-muted">The computer creates a key and keeps it. Digikon receives only the public half. Your PIN, fingerprint or face never leaves the computer. An administrator has to approve it before it counts.</p>
        {!supported && <Alert variant="error">This browser cannot do this. Open the page in Chrome, Edge or Safari on your computer.</Alert>}
        <Input id="computer-password" label="Your password" type="password" autoComplete="current-password" required value={password} onChange={(event) => setPassword(event.target.value)} />
        {problem && <Alert variant="error">{problem}</Alert>}
        <div className="att-form-actions">
          <Button type="button" variant="secondary" onClick={onClose} disabled={busy}>Cancel</Button>
          <Button type="submit" loading={busy} loadingText="Waiting for your computer…" disabled={!supported || !password}>Continue</Button>
        </div>
      </form>
    </Modal>
  )
}
