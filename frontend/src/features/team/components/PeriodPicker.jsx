import { Input, Select } from '../../../components/ui'
import { formatDate, formatDateRange } from '../../../lib/format'

/** A day, a week or a month, counted around the chosen date. `shown` is what the server answered for. */
export function PeriodPicker({ period, date, shown, onChange }) {
  return (
    <div className="team-period">
      <Select label="Period" value={period} onChange={(event) => onChange({ period: event.target.value, date })}>
        <option value="day">Day</option>
        <option value="week">Week</option>
        <option value="month">Month</option>
      </Select>
      <Input label="Date" type="date" value={date} onChange={(event) => event.target.value && onChange({ period, date: event.target.value })} />
      {shown?.from && <span className="team-meta">{shown.from === shown.to ? formatDate(shown.from) : formatDateRange(shown.from, shown.to)}</span>}
    </div>
  )
}
