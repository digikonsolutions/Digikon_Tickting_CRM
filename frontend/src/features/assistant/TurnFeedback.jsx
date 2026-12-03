import { useState } from 'react'
import { authService } from '../../auth/authService'

/** "Was this helpful?" under a typed answer. Pressing the chosen thumb again takes the rating back. */
export function TurnFeedback({ turn }) {
  const [rating, setRating] = useState(null)
  const [failed, setFailed] = useState(false)

  if (!turn) return null

  async function rate(value) {
    const next = rating === value ? 'none' : value
    setFailed(false)
    try {
      const saved = await authService.rateAssistantTurn(turn, next)
      setRating(saved.rating ?? null)
    } catch {
      setFailed(true)
    }
  }

  return (
    <div className="as-feedback" role="group" aria-label="Was this answer helpful?">
      <span className="as-muted">Helpful?</span>
      <button type="button" className="as-chip" aria-pressed={rating === 'up'} onClick={() => rate('up')}>Yes</button>
      <button type="button" className="as-chip" aria-pressed={rating === 'down'} onClick={() => rate('down')}>No</button>
      {rating === 'down' && <span className="as-muted">Thanks, we will look at it.</span>}
      {failed && <span className="as-error" role="alert">Could not save that.</span>}
    </div>
  )
}
