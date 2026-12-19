import { useState } from 'react'
import { Alert, Button } from '../../../components/ui'
import { clearUnsent, readUnsent, UNSENT_ACTIONS } from '../unsent'
import { appLocale } from '../../../lib/locale'

/**
 * A punch that never reached the server stays here, with the time it was tried, until it is sent or dismissed. It shows
 * only while the server still offers that action: if it did arrive, there is nothing to repeat.
 */
export function UnsentPunch({ today, busy, onRetry }) {
  const [, setDismissed] = useState(0)
  const unsent = readUnsent()
  const action = unsent && UNSENT_ACTIONS[unsent.action]
  if (!action || !today.next_actions?.includes(action.next) || unsent.date !== today.work_date) return null

  return (
    <Alert variant="warning" title={`Your ${action.label} did not reach the server`}>
      You tried at {new Date(unsent.at).toLocaleTimeString(appLocale(), { hour: '2-digit', minute: '2-digit' })}. Sending it again records the time the server receives it. If the earlier time matters, ask for a correction afterwards.
      <div className="ui-retry">
        <Button type="button" size="sm" disabled={Boolean(busy)} onClick={() => onRetry(unsent.action)}>Send it now</Button>{' '}
        <Button type="button" size="sm" variant="ghost" onClick={() => { clearUnsent(); setDismissed((n) => n + 1) }}>Dismiss</Button>
      </div>
    </Alert>
  )
}
