import { useCallback, useState } from 'react'
import { Link, useParams, useSearchParams } from 'react-router-dom'
import { authService } from '../../../../auth/authService'
import { useAsync } from '../../../../hooks/useAsync'
import { Alert, Avatar, Button, Card, EmptyState, Skeleton } from '../../../../components/ui'
import { dateLabel, STATUS, timeLabel, todayIn, WEEKDAYS } from '../../attendanceFormat'
import { MonthCalendar, StatusLegend, SummaryTiles } from '../../components/AttendanceParts'
import { AdminRecordModal } from '../../components/AdminModals'
import { DayDetail } from '../../components/DayDetail'
import '../../attendance.css'
import { appLocale } from '../../../../lib/locale'

const ACTION_TEXT = { admin_edit: 'Edited by an administrator', correction_approved: 'Correction approved', admin_delete: 'Record removed' }

/** One employee's month for an administrator: totals, the calendar, and every manual change with its reason. */
export function AdminAttendanceEmployeePage() {
  const { id } = useParams()
  const [params, setParams] = useSearchParams()
  const [selected, setSelected] = useState(null)
  const [editing, setEditing] = useState(null)
  const month = /^\d{4}-\d{2}$/.test(params.get('month') ?? '') ? params.get('month') : null

  const load = useCallback(() => authService.getAdminAttendanceMonth(id, month ?? undefined), [id, month])
  const { data, error, reload } = useAsync(load)

  if (error && !data) {
    return (
      <section className="page att-admin">
        <Alert variant="error" title="Could not load this employee">{error.message}</Alert>
        <Link className="ui-button ui-button-secondary ui-button-md" to="/admin/attendance">Back to attendance</Link>
      </section>
    )
  }
  if (!data) return <section className="page att-admin"><Skeleton variant="card" className="att-skeleton-tall" /></section>

  const tz = data.schedule.timezone
  const today = todayIn(tz)
  const day = data.days.find((item) => item.date === selected) ?? null
  const editable = (item) => item && !item.is_future

  return (
    <section className="page att-admin">
      <header className="att-emp-head">
        <Avatar name={data.employee.name} src={data.employee.photo_url} size="lg" />
        <div>
          <h1>{data.employee.name}</h1>
          <p className="att-muted">{data.employee.email}</p>
          <p className="att-muted">Shift {data.schedule.start_time}–{data.schedule.end_time} · {tz} · {data.schedule.workdays.map((d) => WEEKDAYS[d - 1]).join(', ')}</p>
        </div>
        <Link className="ui-button ui-button-secondary ui-button-md" to="/admin/attendance/settings">Change schedule</Link>
      </header>

      <SummaryTiles summary={data.summary} />

      <Card>
        <MonthCalendar month={data.month} days={data.days} today={today} selected={selected} onSelect={setSelected} onMonth={(next) => { setParams({ month: next }); setSelected(null) }} />
        <StatusLegend />
      </Card>

      <Card title="Changes made by hand" description="Corrections and administrator edits this month, with the reason given.">
        {data.audits.length === 0 ? <EmptyState title="No manual changes">Everything this month is exactly as the employee recorded it.</EmptyState> : (
          <ul className="att-audit">
            {data.audits.map((audit) => (
              <li key={audit.id}>
                <strong>{dateLabel(audit.work_date)} · {ACTION_TEXT[audit.action] ?? audit.action}</strong>
                <span>{audit.before ? `${timeLabel(audit.before.check_in_at, tz)} – ${audit.before.check_out_at ? timeLabel(audit.before.check_out_at, tz) : 'open'}` : 'No record'} → {audit.after ? `${timeLabel(audit.after.check_in_at, tz)} – ${audit.after.check_out_at ? timeLabel(audit.after.check_out_at, tz) : 'open'}` : 'removed'}</span>
                {audit.reason && <span>{audit.reason}</span>}
                <small>{audit.actor ?? 'System'} · {new Date(audit.created_at).toLocaleString(appLocale())}</small>
              </li>
            ))}
          </ul>
        )}
      </Card>

      {data.time_changes?.length > 0 && (
        <Card title="Ticket time changed afterwards" description="What an entry said before it was edited or removed this month.">
          <ul className="att-audit">
            {data.time_changes.map((change) => (
              <li key={change.id}>
                <strong>{dateLabel(change.before.entry_date)} · {change.action === 'deleted' ? 'Removed' : 'Edited'}</strong>
                <span>{change.before.minutes} min → {change.after ? `${change.after.minutes} min${change.after.entry_date !== change.before.entry_date ? ` on ${dateLabel(change.after.entry_date)}` : ''}` : 'removed'}</span>
                <small>{change.actor ?? 'Someone'}</small>
              </li>
            ))}
          </ul>
        </Card>
      )}

      <DayDetail
        day={day}
        timezone={tz}
        onClose={() => setSelected(null)}
        canCorrect={false}
        extra={editable(day) ? (
          <Button type="button" variant="secondary" onClick={() => { setEditing(day); setSelected(null) }}>{day.record ? 'Edit this day' : 'Add attendance for this day'}</Button>
        ) : null}
      />
      {editing && (
        <AdminRecordModal open employee={data.employee} date={editing.date} record={editing.record} timezone={tz} today={today} onClose={() => setEditing(null)} onDone={() => { setEditing(null); reload() }} />
      )}
      <p className="att-fine">{Object.values(STATUS).length} statuses · times in {tz}</p>
    </section>
  )
}
