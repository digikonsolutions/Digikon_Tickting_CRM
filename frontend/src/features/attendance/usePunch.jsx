import { useCallback, useState } from 'react'
import { authService } from '../../auth/authService'
import { announceTimerChanged } from '../time/timeEvents'
import { PunchPrompt } from './components/PunchPrompt'
import { confirmWithComputer, confirmWithPhone } from './passkey'
import { clearUnsent } from './unsent'

// A phone confirmation lasts two minutes on the server. Typing a note can take longer, so an older one is redone.
const PROOF_FRESH_MS = 100_000

/**
 * Runs an attendance action: first the phone check when the rules want it, then the punch. When the server answers that
 * it needs a reason or an end-of-day note, a small form asks for it and repeats the action with the answer. Anything
 * else goes to `onError`.
 *
 * @returns {{ busy: string|null, run: (action: string) => Promise<void>, prompt: import('react').ReactNode }}
 */
export function usePunch({ onDone, onError }) {
  const [busy, setBusy] = useState(null)
  const [asking, setAsking] = useState(null)

  const run = useCallback(async (action, extra = {}) => {
    setBusy(action)
    const { skipPhone, provedAt, ...sent } = extra
    let at = provedAt
    try {
      if (sent.phone && Date.now() - at > PROOF_FRESH_MS) delete sent.phone
      if (!sent.phone && !skipPhone) {
        const check = await confirmWithPhone(action)
        if (check.failed) {
          setAsking({ action, field: 'phone', message: check.failed, mode: check.mode, extra: sent })
          return
        }
        if (check.proof) {
          sent.phone = check.proof
          at = Date.now()
        }
      }
      if (!sent.computer) {
        const check = await confirmWithComputer(action)
        if (check.failed && check.mode === 'block') {
          // Strict: nothing is sent, because the server would refuse it anyway.
          setAsking(null)
          onError({ message: check.failed }, action)
          return
        }
        if (check.proof) sent.computer = check.proof
      }
      const next = await authService.attendanceAction(action, sent)
      setAsking(null)
      clearUnsent()
      // Checking out stops a running ticket timer on the server, so the header timer must look again now.
      announceTimerChanged()
      onDone(next, action)
    } catch (reason) {
      const errors = reason.errors ?? {}
      const field = errors.reason ? 'reason' : errors.day_note ? 'day_note' : errors.confirm_long_day ? 'confirm_long_day' : null
      if (field) {
        setAsking({ action, field, message: errors[field][0], extra: { ...sent, ...(skipPhone ? { skipPhone } : {}), ...(sent.phone ? { provedAt: at } : {}) } })
      } else {
        setAsking(null)
        onError(reason, action)
      }
    } finally {
      setBusy(null)
    }
  }, [onDone, onError])

  const answer = (value) => {
    const { action, field, extra } = asking
    if (field !== 'phone') return run(action, { ...extra, [field]: value })
    setAsking(null)
    return run(action, value === 'skip' ? { ...extra, skipPhone: true } : extra)
  }

  const prompt = asking
    ? <PunchPrompt key={`${asking.action}-${asking.field}`} prompt={asking} busy={busy} onClose={() => setAsking(null)} onSubmit={answer} />
    : null

  return { busy, run, prompt }
}
