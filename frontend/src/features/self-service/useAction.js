import { useState } from 'react'

/** Runs one change at a time, keeps its error, and reloads afterwards. Returns whether it worked. */
export function useAction(reload) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)
  async function act(call) {
    setBusy(true)
    setError(null)
    try {
      await call()
      await reload?.()
      return true
    } catch (reason) {
      setError(reason)
      return false
    } finally {
      setBusy(false)
    }
  }
  return { act, busy, error }
}
