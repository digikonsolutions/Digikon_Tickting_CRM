import { useCallback, useMemo, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Alert, Button, Card, EmptyState, FilterChips, Input, Skeleton } from '../../../components/ui'
import { addDays, dateLabel, minutesLabel, monthRange, shiftMonth, timeLabel, todayIn, weekStart } from '../attendanceFormat'
import { StatusPill, SummaryTiles } from '../components/AttendanceParts'
import { DayDetail } from '../components/DayDetail'
import { CorrectionModal } from '../components/RequestModals'

const STATUS_FILTERS = [
  { value: '', label: 'All days' },
  { value: 'present', label: 'Present' },
  { value: 'late', label: 'Late' },
  { value: 'half_day', label: 'Half day' },
  { value: 'incomplete', label: 'Incomplete' },
  { value: 'absent', label: 'Absent' },
  { value: 'on_leave', label: 'On leave' },
]

export function AttendanceHistoryPage() {
  const zone = Intl.DateTimeFormat().resolvedOptions().timeZone
  const today = todayIn(zone)
  const [preset, setPreset] = useState('month')
  const [custom, setCustom] = useState({ from: addDays(today, -13), to: today })
  const [status, setStatus] = useState('')
  const [selected, setSelected] = useState(null)
  const [correcting, setCorrecting] = useState(null)

  const range = useMemo(() => {
    if (preset === 'week') return { from: weekStart(today), to: addDays(weekStart(today), 6) }
    if (preset === 'last7') return { from: addDays(today, -6), to: today }
    if (preset === 'last-month') return monthRange(shiftMonth(today.slice(0, 7), -1))
    if (preset === 'custom') return custom
    return monthRange(today.slice(0, 7))
  }, [preset, custom, today])

  const load = useCallback(() => authService.getAttendanceDays(range), [range])
  const { data, error, isLoading, reload } = useAsync(load)

  const rows = useMemo(() => (data?.days ?? [])
    .filter((day) => !day.is_future && (day.status !== null || day.is_today))
    .filter((day) => !status || day.status === status || (status === 'late' && day.record?.is_late))
    .reverse(), [data, status])

  const tz = data?.schedule.timezone
  const presets = [
    { value: 'week', label: 'This week' }, { value: 'last7', label: 'Last 7 days' }, { value: 'month', label: 'This month' },
    { value: 'last-month', label: 'Last month' }, { value: 'custom', label: 'Custom' },
  ]
  const day = data?.days.find((item) => item.date === selected) ?? null

  return (
    <div className="att-stack">
      <Card>
        <div className="att-filters">
          <FilterChips label="Period" options={presets} value={preset} onChange={setPreset} />
          {preset === 'custom' && (
            <div className="att-form-row att-range">
              <Input id="hist-from" label="From" type="date" value={custom.from} max={custom.to} onChange={(event) => setCustom((current) => ({ ...current, from: event.target.value }))} />
              <Input id="hist-to" label="To" type="date" value={custom.to} min={custom.from} onChange={(event) => setCustom((current) => ({ ...current, to: event.target.value }))} />
            </div>
          )}
          <FilterChips label="Status" options={STATUS_FILTERS} value={status} onChange={setStatus} />
        </div>
      </Card>

      {error && <Alert variant="error" title="Could not load your history">{error.message} <Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></Alert>}
      {!data && !error && <Skeleton variant="card" className="att-skeleton-tall" />}
      {data && <SummaryTiles summary={data.summary} />}

      {data && (
        <Card className="att-table-card" aria-busy={isLoading}>
          {rows.length === 0 ? (
            <EmptyState title="No days to show">Nothing matches this period and filter.</EmptyState>
          ) : (
            <div className="att-table-scroll" role="region" aria-label="Attendance history" tabIndex={0}>
              <table className="att-table">
                <thead>
                  <tr><th scope="col">Date</th><th scope="col">Status</th><th scope="col">In</th><th scope="col">Out</th><th scope="col">Breaks</th><th scope="col">Working</th><th scope="col">Overtime</th><th scope="col"><span className="sr-only">Details</span></th></tr>
                </thead>
                <tbody>
                  {rows.map((item) => (
                    <tr key={item.date} className={item.is_today ? 'is-today' : ''}>
                      <th scope="row" data-label="Date">{dateLabel(item.date)}{item.is_today && <small> · today</small>}</th>
                      <td data-label="Status"><StatusPill status={item.status} late={item.record?.is_late} /></td>
                      <td data-label="In">{timeLabel(item.record?.check_in_at, tz)}</td>
                      <td data-label="Out">{item.record?.check_out_at ? timeLabel(item.record.check_out_at, tz) : item.record ? 'Open' : '–'}</td>
                      <td data-label="Breaks">{item.record ? minutesLabel(item.record.break_minutes) : '–'}</td>
                      <td data-label="Working"><strong>{item.record ? minutesLabel(item.record.worked_minutes) : '–'}</strong></td>
                      <td data-label="Overtime">{item.record?.overtime_minutes ? minutesLabel(item.record.overtime_minutes) : '–'}</td>
                      <td className="att-row-actions"><button type="button" className="adm-link att-link-button" onClick={() => setSelected(item.date)} aria-label={`Details for ${dateLabel(item.date)}`}>Details</button></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Card>
      )}

      <DayDetail day={day} timezone={tz} onClose={() => setSelected(null)} canCorrect={Boolean(day) && !day.is_future} onCorrect={(item) => { setSelected(null); setCorrecting(item) }} />
      {correcting && data && (
        <CorrectionModal open initial={{ work_date: correcting.date, kind: correcting.record ? 'wrong_times' : 'missed_day', check_in_at: correcting.record?.check_in_at, check_out_at: correcting.record?.check_out_at }} schedule={data.schedule} timezone={tz} today={data.today} onClose={() => setCorrecting(null)} onDone={() => { setCorrecting(null); reload() }} />
      )}
    </div>
  )
}
