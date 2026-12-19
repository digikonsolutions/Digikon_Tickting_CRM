import { useState } from 'react'
import { Button, Card, Select } from '../../../components/ui'
import { formatDateTime } from '../../../lib/format'
import { DATE_FORMAT_OPTIONS, getDateFormatPreference, localTimeZone, setDateFormatPreference } from '../../../lib/locale'

/**
 * How dates and times are written for this person, and the time zone they are shown in. The choice is kept in this
 * browser; saving reloads the page so every screen picks it up at once.
 */
export function RegionalFormatCard() {
  const [choice, setChoice] = useState(getDateFormatPreference)
  const saved = getDateFormatPreference()
  const zone = localTimeZone()

  function save() {
    setDateFormatPreference(choice)
    window.location.reload()
  }

  return (
    <Card className="ui-form-card" title="Date and time format" description="How dates, times and amounts are written across the workspace.">
      <div className="ui-form-stack">
        <Select id="date-format" label="Format" value={choice} onChange={(event) => setChoice(event.target.value)}>
          {DATE_FORMAT_OPTIONS.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
        </Select>
        <p className="ui-field-help">
          Now showing: <strong>{formatDateTime(new Date().toISOString())}</strong>
          {zone.id && <> · Times are in your computer&rsquo;s time zone, <strong>{zone.id}</strong>{zone.short ? ` (${zone.short})` : ''}.</>}
        </p>
        <div>
          <Button type="button" size="sm" disabled={choice === saved} onClick={save}>Save format</Button>
        </div>
      </div>
    </Card>
  )
}
