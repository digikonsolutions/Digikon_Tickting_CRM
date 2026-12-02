import { useCallback, useState } from 'react'
import { authService } from '../../../../../auth/authService'
import { useAsync } from '../../../../../hooks/useAsync'
import { Button } from '../../../../../components/ui'
import { ApiErrorMessage } from '../../../../auth/components/ApiErrorMessage'
import { Panel } from './DashboardParts'

// The owner's own switch for the AI helpers (ticket drafts, chat, smart fill), with a plain list of what is sent while
// they are on. Hidden where the helpers are not offered to this agency at all.
export function AiHelperSwitch() {
  const load = useCallback(async () => {
    try {
      return (await authService.getAiSettings?.()) ?? null
    } catch {
      return null
    }
  }, [])
  const { data } = useAsync(load)
  const [saved, setSaved] = useState(null)
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState(null)
  const settings = saved ?? data

  if (!settings?.available) return null

  async function change(enabled) {
    setSaving(true)
    setError(null)
    try {
      setSaved(await authService.saveAiSettings(enabled))
    } catch (reason) {
      setError(reason)
    } finally {
      setSaving(false)
    }
  }

  return (
    <Panel title="AI helpers" subtitle={settings.enabled ? 'On for you and your clients.' : 'Off. Nobody in your agency can use them.'}>
      <div className="ai-switch">
        <p aria-live="polite" className="ai-switch-status">
          {settings.enabled
            ? 'Ticket drafts, chat and smart fill are available. You pick when to use them; nothing is created without a button press.'
            : 'Ticket drafts, chat and smart fill are switched off. The rest of the app works as before.'}
        </p>
        <Button type="button" variant={settings.enabled ? 'secondary' : 'primary'} loading={saving} loadingText="Saving…" onClick={() => change(!settings.enabled)}>
          {settings.enabled ? 'Turn off AI helpers' : 'Turn on AI helpers'}
        </Button>
        <ApiErrorMessage error={error} />
        <details className="ai-switch-sent">
          <summary>What is sent when they are on</summary>
          {settings.sent.map((group) => (
            <div key={group.what}>
              <strong>{group.what}</strong>
              <ul>{group.items.map((item) => <li key={item}>{item}</li>)}</ul>
            </div>
          ))}
          <strong>Never sent</strong>
          <ul>{settings.never.map((item) => <li key={item}>{item}</li>)}</ul>
        </details>
      </div>
    </Panel>
  )
}
