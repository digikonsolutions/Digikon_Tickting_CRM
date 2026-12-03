import { useState } from 'react'
import { authService, getErrorMessage } from '../../../auth/authService'
import { Alert, Button, Card, Input } from '../../../components/ui'

// How many AI uses a day this agency's plan includes. Empty means the general limit. Administrators only.
export function AgencyAiLimit({ agencyId, limit, general }) {
  const [value, setValue] = useState(limit === null || limit === undefined ? '' : String(limit))
  const [saved, setSaved] = useState(null)
  const [error, setError] = useState(null)
  const [saving, setSaving] = useState(false)

  async function save(event) {
    event.preventDefault()
    if (saving) return
    setSaving(true)
    setError(null)
    setSaved(null)
    try {
      const result = await authService.setAgencyAiLimit(agencyId, value.trim() === '' ? null : Number(value))
      setSaved(result.agency.ai_daily_limit === null ? `Back to the general limit (${result.agency.general_limit} a day).` : `Saved: ${result.agency.ai_daily_limit} uses a day.`)
    } catch (reason) {
      setError(getErrorMessage(reason))
    } finally {
      setSaving(false)
    }
  }

  return (
    <Card title="AI uses a day" description={`What this agency's plan includes. Empty uses the general limit (${general} a day). Its owner can still switch the AI helpers off.`}>
      <form className="ui-form" onSubmit={save}>
        <Input id="agency-ai-limit" label="Uses a day" type="number" min="0" max="1000" value={value} onChange={(event) => setValue(event.target.value)} />
        {error && <Alert variant="error">{error}</Alert>}
        {saved && <p role="status">{saved}</p>}
        <div className="ui-form-actions"><Button type="submit" loading={saving} loadingText="Saving…">Save</Button></div>
      </form>
    </Card>
  )
}
