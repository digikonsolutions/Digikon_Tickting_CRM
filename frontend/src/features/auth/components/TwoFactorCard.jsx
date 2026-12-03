import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Alert, Button, Card, Input, useToast } from '../../../components/ui'
import { ApiErrorMessage } from './ApiErrorMessage'

/** An administrator's second sign-in step: a code from an authenticator app. */
export function TwoFactorCard() {
  const { showToast } = useToast()
  const { data, error, reload } = useAsync(useCallback(() => authService.getTwoFactor(), []))
  const [password, setPassword] = useState('')
  const [code, setCode] = useState('')
  const [setup, setSetup] = useState(null)
  const [recovery, setRecovery] = useState(null)
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)

  async function run(event, action) {
    event.preventDefault()
    setBusy(true)
    setFailure(null)
    try {
      await action()
      setPassword('')
      setCode('')
    } catch (reason) {
      setFailure(reason)
    } finally {
      setBusy(false)
    }
  }

  const start = (event) => run(event, async () => setSetup(await authService.startTwoFactor(password)))
  const confirm = (event) => run(event, async () => {
    const result = await authService.confirmTwoFactor(code.trim())
    setSetup(null)
    setRecovery(result.recovery_codes)
    await reload()
  })
  const stop = (event) => run(event, async () => {
    await authService.stopTwoFactor(password, code.trim())
    setRecovery(null)
    showToast('The second step is off.')
    await reload()
  })

  return (
    <Card className="ui-form-card" title="Second sign-in step" description="Besides your password, signing in asks for a code from an authenticator app on your phone.">
      <ApiErrorMessage error={error ?? failure} />
      {recovery && (
        <Alert variant="warning" title="Keep these recovery codes somewhere safe">
          <p>Each works once if you do not have your phone. They are not shown again.</p>
          <ul>{recovery.map((item) => <li key={item}><code>{item}</code></li>)}</ul>
        </Alert>
      )}
      {data && !data.enabled && !setup && (
        <form className="ui-form" onSubmit={start} noValidate>
          <Input label="Your password" type="password" autoComplete="current-password" value={password} onChange={(event) => setPassword(event.target.value)} />
          <div><Button type="submit" loading={busy} disabled={!password}>Set up the second step</Button></div>
        </form>
      )}
      {setup && (
        <form className="ui-form" onSubmit={confirm} noValidate>
          <p>In your authenticator app add an account with this key, or <a className="inline-link" href={setup.uri}>open it on this device</a>:</p>
          <p><code style={{ overflowWrap: 'anywhere' }}>{setup.secret}</code></p>
          <Input label="Code the app shows" inputMode="numeric" autoComplete="one-time-code" maxLength={20} value={code} onChange={(event) => setCode(event.target.value)} />
          <div><Button type="submit" loading={busy} disabled={!code.trim()}>Turn it on</Button></div>
        </form>
      )}
      {data?.enabled && (
        <form className="ui-form" onSubmit={stop} noValidate>
          <p>The second step is on. Recovery codes left: {data.recovery_left}.</p>
          <Input label="Your password" type="password" autoComplete="current-password" value={password} onChange={(event) => setPassword(event.target.value)} />
          <Input label="Code from the app, or a recovery code" autoComplete="one-time-code" maxLength={20} value={code} onChange={(event) => setCode(event.target.value)} />
          <div><Button type="submit" variant="secondary" loading={busy} disabled={!password || !code.trim()}>Turn it off</Button></div>
        </form>
      )}
    </Card>
  )
}
