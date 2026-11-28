import { useEffect } from 'react'
import { authService } from '../../../auth/authService'
import { Alert, Button } from '../../../components/ui'
import { useAsync } from '../../../hooks/useAsync'
import '../../self-service/selfService.css'

const WAITING_MS = 15_000
const CONNECTED_MS = 60_000

const load = () => authService.getBrowserTrackingStatus()

/**
 * Employee only. Where the company requires the browser extension, says so before work is refused: how to connect it,
 * and where to get it. Shows nothing when the extension is not required or is connected.
 */
export function ExtensionNotice() {
  // A failed check shows nothing: the server still decides when work is started.
  const { data: status, reload: check } = useAsync(load)

  const required = status?.extension_required === true
  const ready = required && status.consented && status.extension_connected
  // Asked once; repeated only where it is a requirement, more often while something is missing.
  const wait = !required ? null : ready ? CONNECTED_MS : WAITING_MS

  useEffect(() => {
    window.addEventListener('focus', check)
    return () => window.removeEventListener('focus', check)
  }, [check])

  useEffect(() => {
    if (wait === null) return undefined
    const timer = window.setInterval(check, wait)
    return () => window.clearInterval(timer)
  }, [check, wait])

  if (!required || ready) return null

  return (
    <Alert variant="warning" className="ext-notice" title={status.consented ? 'Connect the browser extension to start work' : 'Accept the work activity notice to start work'}>
      {status.consented ? (
        <>
          On your computer, open Chrome or Edge with the Digikon extension installed and stay signed in. It connects within
          half a minute. Until then you cannot start a ticket, a project or a timer.
        </>
      ) : 'Sign out and sign in again to see the notice. Until you accept it you cannot start a ticket, a project or a timer.'}
      <div className="ui-retry">
        {status.consented && status.extension_install_url && (
          <a href={status.extension_install_url} target="_blank" rel="noreferrer">Install the extension</a>
        )}{' '}
        <Button type="button" size="sm" variant="secondary" onClick={check}>Check again</Button>
      </div>
    </Alert>
  )
}
