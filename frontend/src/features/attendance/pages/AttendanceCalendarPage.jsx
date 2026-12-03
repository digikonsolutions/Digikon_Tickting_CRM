import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Alert, Button, Card, Skeleton } from '../../../components/ui'
import { monthRange, todayIn } from '../attendanceFormat'
import { MonthCalendar, StatusLegend, SummaryTiles } from '../components/AttendanceParts'
import { DayDetail } from '../components/DayDetail'
import { CorrectionModal } from '../components/RequestModals'

export function AttendanceCalendarPage() {
  const [month, setMonth] = useState(null)
  const [selected, setSelected] = useState(null)
  const [correcting, setCorrecting] = useState(null)

  const load = useCallback(async () => {
    const response = await authService.getAttendanceDays(month ? monthRange(month) : undefined)
    return response
  }, [month])
  const { data, error, isLoading, reload } = useAsync(load)

  if (error && !data) {
    return (
      <Alert variant="error" title="Could not load the calendar">
        {error.message}
        <div className="ui-retry"><Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></div>
      </Alert>
    )
  }
  if (!data) return <Skeleton variant="card" className="att-skeleton-tall" />

  const shown = month ?? data.from.slice(0, 7)
  const today = data.today ?? todayIn(data.schedule.timezone)
  const day = data.days.find((item) => item.date === selected) ?? null
  const withinWindow = (item) => !item.is_future && item.date >= new Date(Date.parse(today) - data.schedule.correction_window_days * 86400000).toISOString().slice(0, 10)

  return (
    <div className="att-stack">
      <SummaryTiles summary={data.summary} />
      <Card>
        <MonthCalendar month={shown} days={data.days} today={today} selected={selected} onSelect={setSelected} onMonth={(next) => { setMonth(next); setSelected(null) }} loading={isLoading} />
        <StatusLegend />
      </Card>

      <DayDetail
        day={day}
        timezone={data.schedule.timezone}
        onClose={() => setSelected(null)}
        canCorrect={Boolean(day) && withinWindow(day)}
        onCorrect={(item) => { setSelected(null); setCorrecting(item) }}
      />
      {correcting && (
        <CorrectionModal
          open
          initial={{ work_date: correcting.date, kind: correcting.record ? 'wrong_times' : 'missed_day', check_in_at: correcting.record?.check_in_at, check_out_at: correcting.record?.check_out_at }}
          schedule={data.schedule}
          timezone={data.schedule.timezone}
          today={today}
          onClose={() => setCorrecting(null)}
          onDone={() => { setCorrecting(null); reload() }}
        />
      )}
    </div>
  )
}
