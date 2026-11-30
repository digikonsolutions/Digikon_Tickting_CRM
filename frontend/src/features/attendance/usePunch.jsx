import { useCallback, useState } from 'react'
import { authService } from '../../auth/authService'
import { PunchPrompt } from './components/PunchPrompt'
import { clearUnsent } from './unsent'

/**
 * Runs an attendance action. When the server answers that it needs a reason or an end-of-day note, a small form asks for it
 * and repeats the action with the answer. Anything else goes to `onError`.
 *
 * @returns {{ busy: string|null, run: (action: string) => Promise<void>, prompt: import('react').ReactNode }}
 */
export function usePunch({ onDone, onError }) {
  const [busy, setBusy] = useState(null)
  const [asking, setAsking] = useState(null)

  const run = useCallback(async (action, extra = {}) => {
    setBusy(action)
    try {
      const next = await authService.attendanceAction(action, extra)
      setAsking(null)
      clearUnsent()
      onDone(next, action)
    } catch (reason) {
      const errors = reason.errors ?? {}
      const field = errors.reason ? 'reason' : errors.day_note ? 'day_note' : errors.confirm_long_day ? 'confirm_long_day' : null
      if (field) {
        setAsking({ action, field, message: errors[field][0], extra })
      } else {
        setAsking(null)
        onError(reason, action)
      }
    } finally {
      setBusy(null)
    }
  }, [onDone, onError])

  const prompt = asking
    ? <PunchPrompt key={`${asking.action}-${asking.field}`} prompt={asking} busy={busy} onClose={() => setAsking(null)} onSubmit={(value) => run(asking.action, { ...asking.extra, [asking.field]: value })} />
    : null

  return { busy, run, prompt }
}
