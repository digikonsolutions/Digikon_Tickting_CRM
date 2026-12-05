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
      const own = result.agency.ai_daily_limit
      setSaved(own === null ? `Saved: the standard ${result.agency.general_limit} AI requests a day.` : own === 0 ? 'Saved: the AI helper is off for this agency.' : `Saved: ${own} AI requests a day.`)
    } catch (reason) {
      setError(getErrorMessage(reason))
    } finally {
      setSaving(false)
    }
  }

  return (
    <Card title="AI helper limit" description="How many times a day this agency's owner and clients together can ask the AI helper, for example to fill in a ticket for them. Each request counts once.">
      <form className="ui-form" onSubmit={save}>
        <Input
          id="agency-ai-limit" label="AI requests per day" type="number" min="0" max="1000" placeholder={`${general} (standard)`}
          helperText={`Leave empty for the standard ${general} a day. Enter 0 to turn the AI helper off for this agency. The agency owner can also switch it off themselves.`}
          value={value} onChange={(event) => setValue(event.target.value)}
        />
        {error && <Alert variant="error">{error}</Alert>}
        {saved && <p role="status">{saved}</p>}
        <div className="ui-form-actions"><Button type="submit" loading={saving} loadingText="Saving…">Save</Button></div>
      </form>
    </Card>
  )
}
