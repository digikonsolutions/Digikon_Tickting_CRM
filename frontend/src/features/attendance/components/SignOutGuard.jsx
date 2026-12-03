import { useCallback, useEffect, useRef, useState } from 'react'
import { authService } from '../../../auth/authService'
import { Button, Modal } from '../../../components/ui'
import { usePunch } from '../usePunch'
import '../attendance.css'

const OPEN = ['working', 'on_break']

/**
 * Stands between an employee and signing out. Signing out does not check anyone out, so while a day is open (or a
 * ticket timer is running) they choose what happens to it. With nothing open it signs out straight away.
 */
export function SignOutGuard({ onSignOut, onClose }) {
  const [open, setOpen] = useState(null)
  const [error, setError] = useState(null)
  const [stopping, setStopping] = useState(false)
  const leave = useRef(onSignOut)
  useEffect(() => { leave.current = onSignOut }, [onSignOut])

  useEffect(() => {
    const check = { current: true }
    // A failed check never traps anyone: it counts as nothing open.
    Promise.all([
      authService.getAttendanceToday().catch(() => null),
      authService.getActiveTimer().catch(() => null),
    ]).then(([day, timer]) => {
      if (!check.current) return
      const checkedIn = OPEN.includes(day?.state)
      const running = Boolean(timer?.entry)
      if (checkedIn || running) setOpen({ checkedIn, running })
      else leave.current()
    })
    return () => { check.current = false }
  }, [])

  const onDone = useCallback(() => leave.current(), [])
  const onError = useCallback((reason) => setError(Object.values(reason.errors ?? {}).flat()[0] ?? reason.message), [])
  const { busy, run, prompt } = usePunch({ onDone, onError })

  async function stopTimer() {
    setStopping(true)
    setError(null)
    try {
      await authService.stopTimer()
      leave.current()
    } catch (reason) {
      onError(reason)
      setStopping(false)
    }
  }

  if (!open) return null
  if (prompt) return prompt
  const working = Boolean(busy) || stopping

  return (
    <Modal open onClose={() => !working && onClose()} title={open.checkedIn ? 'You are still checked in' : 'A timer is still running'} footer={null}>
      <div className="att-form">
        {open.checkedIn
          ? <p>Signing out does not check you out. A day without a check-out counts <strong>no working hours</strong> until it is corrected.{open.running && ' Checking out also stops your running timer.'}</p>
          : <p>Signing out does not stop your running timer. It keeps counting until you stop it.</p>}
        {error && <p className="ui-field-error" role="alert">{error}</p>}
        <div className="att-form-actions">
          <Button type="button" variant="ghost" onClick={onClose} disabled={working}>Cancel</Button>
          <Button type="button" variant="secondary" onClick={() => leave.current()} disabled={working}>{open.checkedIn ? 'Sign out, stay checked in' : 'Sign out, keep it running'}</Button>
          {open.checkedIn
            ? <Button type="button" loading={busy === 'check-out'} loadingText="Checking out…" disabled={working} onClick={() => { setError(null); run('check-out') }}>Check out and sign out</Button>
            : <Button type="button" loading={stopping} loadingText="Stopping…" disabled={working} onClick={stopTimer}>Stop timer and sign out</Button>}
        </div>
      </div>
    </Modal>
  )
}
