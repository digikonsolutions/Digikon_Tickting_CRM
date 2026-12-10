import { useState } from 'react'
import { authService, getErrorMessage } from '../../../auth/authService'
import { Alert, Button, Card, Input } from '../../../components/ui'

// The name employees see for this agency, so they never learn who the client is. Administrators only.
export function AgencyStaffAlias({ agencyId, alias, shown }) {
  const [value, setValue] = useState(alias ?? '')
  const [current, setCurrent] = useState(shown)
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
      const result = await authService.setAgencyStaffAlias(agencyId, value.trim() === '' ? null : value.trim())
      setCurrent(result.agency.shown_to_staff)
      setSaved(`Saved: employees now see “${result.agency.shown_to_staff}”.`)
    } catch (reason) {
      setError(getErrorMessage(reason))
    } finally {
      setSaving(false)
    }
  }

  return (
    <Card title="Name shown to employees" description="Employees see this instead of the agency's real name, and never its owner's or clients' names, emails or phone numbers. The agency's account manager and administrators still see the real name.">
      <form className="ui-form" onSubmit={save}>
        <Input
          id="agency-staff-alias" label="Alias" maxLength={80} placeholder={current}
          helperText="Leave empty to use “Client” and the ticket prefix. Do not use the real name."
          value={value} onChange={(event) => setValue(event.target.value)}
        />
        {error && <Alert variant="error">{error}</Alert>}
        {saved && <p role="status">{saved}</p>}
        <div className="ui-form-actions"><Button type="submit" loading={saving} loadingText="Saving…">Save</Button></div>
      </form>
    </Card>
  )
}
