import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Alert, Badge, Button, Card, EmptyState, Skeleton, Tabs, useToast } from '../../../components/ui'
import { dateLabel, CORRECTION_KINDS, timeLabel, todayIn } from '../attendanceFormat'
import { ProgressBar } from '../components/AttendanceParts'
import { CorrectionModal, LeaveModal } from '../components/RequestModals'

const REQUEST_STATUS = { pending: ['Pending', 'warning'], approved: ['Approved', 'success'], rejected: ['Rejected', 'danger'], cancelled: ['Cancelled', 'slate'] }
export const RequestStatus = ({ status }) => <Badge variant={REQUEST_STATUS[status]?.[1] ?? 'slate'}>{REQUEST_STATUS[status]?.[0] ?? status}</Badge>

export function AttendanceRequestsPage() {
  const { showToast } = useToast()
  const [tab, setTab] = useState('leave')
  const [modal, setModal] = useState(null)
  const [busy, setBusy] = useState(null)
  const zone = Intl.DateTimeFormat().resolvedOptions().timeZone

  const load = useCallback(async () => {
    const [leave, corrections, today] = await Promise.all([authService.getLeave(), authService.listAttendanceCorrections(), authService.getAttendanceToday()])
    return { leave, corrections: corrections.corrections, today }
  }, [])
  const { data, error, reload } = useAsync(load)

  async function cancel(kind, id) {
    setBusy(`${kind}-${id}`)
    try {
      await (kind === 'leave' ? authService.cancelLeave(id) : authService.cancelAttendanceCorrection(id))
      showToast('Request cancelled.')
      reload()
    } catch (reason) {
      showToast(reason.message, 'error')
    } finally {
      setBusy(null)
    }
  }

  if (error && !data) return <Alert variant="error" title="Could not load your requests">{error.message}</Alert>
  if (!data) return <Skeleton variant="card" className="att-skeleton-tall" />

  const { leave, corrections, today } = data
  const tz = today.timezone
  const pendingLeave = leave.requests.filter((item) => item.status === 'pending').length
  const pendingCorrections = corrections.filter((item) => item.status === 'pending').length
  const tabs = [{ id: 'leave', label: 'Leave', count: pendingLeave || undefined }, { id: 'corrections', label: 'Corrections', count: pendingCorrections || undefined }]
  const kindLabel = (kind) => CORRECTION_KINDS.find((item) => item.value === kind)?.label ?? kind

  return (
    <div className="att-stack">
      <Tabs tabs={tabs} activeTab={tab} onChange={setTab} label="Request type" />

      {tab === 'leave' && (
        <>
          <div className="att-balances" aria-label={`Leave balances for ${leave.year}`}>
            {leave.balances.map((row) => (
              <Card key={row.type} className="att-balance">
                <span className="att-balance-label">{row.label}</span>
                <strong>{row.remaining === null ? 'No limit' : `${row.remaining} left`}</strong>
                {row.allowance !== null && <ProgressBar value={row.used + row.pending} max={row.allowance} label={`${row.label} used`} tone={row.remaining === 0 ? 'bad' : 'good'} />}
                <small>{row.used} used{row.pending ? ` · ${row.pending} pending` : ''}{row.allowance !== null ? ` · ${row.allowance} a year` : ''}</small>
              </Card>
            ))}
          </div>
          <Card title="Leave requests" description="Your requests and what was decided" footer={<Button type="button" onClick={() => setModal('leave')}>Request leave</Button>}>
            {leave.requests.length === 0 ? <EmptyState title="No leave requests yet">Request time off and track it here.</EmptyState> : (
              <ul className="att-requests">
                {leave.requests.map((item) => (
                  <li key={item.id}>
                    <div className="att-request-main">
                      <strong>{item.type_label} · {item.days} day{item.days === 1 ? '' : 's'}</strong>
                      <span>{item.start_date === item.end_date ? dateLabel(item.start_date) : `${dateLabel(item.start_date)} – ${dateLabel(item.end_date)}`}{item.half_day ? ' (half day)' : ''}</span>
                      <p>{item.reason}</p>
                      {item.review_note && <p className="att-review-note">{item.reviewed_by ?? 'Administrator'}: {item.review_note}</p>}
                    </div>
                    <div className="att-request-side">
                      <RequestStatus status={item.status} />
                      {item.status === 'pending' && <Button type="button" size="sm" variant="secondary" loading={busy === `leave-${item.id}`} onClick={() => cancel('leave', item.id)}>Cancel</Button>}
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </Card>
        </>
      )}

      {tab === 'corrections' && (
        <Card title="Attendance corrections" description="Ask for a missed or wrong day to be fixed" footer={<Button type="button" onClick={() => setModal('correction')}>Request a correction</Button>}>
          {corrections.length === 0 ? <EmptyState title="No corrections yet">If you forget to check in or out, request a correction here.</EmptyState> : (
            <ul className="att-requests">
              {corrections.map((item) => (
                <li key={item.id}>
                  <div className="att-request-main">
                    <strong>{dateLabel(item.work_date, { weekday: 'long', month: 'long', day: 'numeric' })}</strong>
                    <span>{kindLabel(item.kind)} · {timeLabel(item.requested_check_in, tz)} – {item.requested_check_out ? timeLabel(item.requested_check_out, tz) : 'open'}</span>
                    <p>{item.reason}</p>
                    {item.before && <p className="att-muted">Before: {timeLabel(item.before.check_in_at, tz)} – {item.before.check_out_at ? timeLabel(item.before.check_out_at, tz) : 'no check-out'}</p>}
                    {item.status === 'approved' && item.after && <p className="att-muted">Applied to your attendance.</p>}
                    {item.review_note && <p className="att-review-note">{item.reviewed_by ?? 'Administrator'}: {item.review_note}</p>}
                  </div>
                  <div className="att-request-side">
                    <RequestStatus status={item.status} />
                    {item.status === 'pending' && <Button type="button" size="sm" variant="secondary" loading={busy === `correction-${item.id}`} onClick={() => cancel('correction', item.id)}>Cancel</Button>}
                  </div>
                </li>
              ))}
            </ul>
          )}
        </Card>
      )}

      {modal === 'leave' && <LeaveModal open types={leave.types} balances={leave.balances} today={todayIn(zone)} onClose={() => setModal(null)} onDone={() => { setModal(null); reload() }} />}
      {modal === 'correction' && <CorrectionModal open schedule={today.schedule} timezone={tz} today={today.work_date} onClose={() => setModal(null)} onDone={() => { setModal(null); setTab('corrections'); reload() }} />}
    </div>
  )
}
