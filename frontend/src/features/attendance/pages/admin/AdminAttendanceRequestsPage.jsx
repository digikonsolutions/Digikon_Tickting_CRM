import { useCallback, useState } from 'react'
import { useOutletContext, useSearchParams } from 'react-router-dom'
import { authService } from '../../../../auth/authService'
import { useAsync } from '../../../../hooks/useAsync'
import { Alert, Avatar, Badge, Button, Card, EmptyState, FilterChips, Skeleton, Tabs, useToast } from '../../../../components/ui'
import { CORRECTION_KINDS, dateLabel, minutesLabel, timeLabel } from '../../attendanceFormat'
import { ReviewModal } from '../../components/AdminModals'

const STATUS_FILTERS = [
  { value: 'pending', label: 'Waiting' },
  { value: 'approved', label: 'Approved' },
  { value: 'rejected', label: 'Rejected' },
  { value: '', label: 'All' },
]
const BADGE = { pending: 'warning', approved: 'success', rejected: 'danger', cancelled: 'slate' }

function Person({ employee, when }) {
  return (
    <div className="att-person">
      <Avatar name={employee.name ?? '?'} size="sm" />
      <span>{employee.name}<small className="att-muted"> · {when}</small></span>
    </div>
  )
}

/** Corrections, leave and extra hours waiting for a decision, with the facts needed to decide in one place. */
export function AdminAttendanceRequestsPage() {
  const { pending, refreshPending } = useOutletContext()
  const { showToast } = useToast()
  const [params, setParams] = useSearchParams()
  const tab = ['leave', 'extra'].includes(params.get('tab')) ? params.get('tab') : 'corrections'
  const [status, setStatus] = useState('pending')
  const [review, setReview] = useState(null)
  const [busy, setBusy] = useState(null)

  const load = useCallback(async () => {
    const [corrections, leave, extra] = await Promise.all([authService.listAdminAttendanceCorrections(status), authService.listAdminLeave(status), authService.listAdminExtraHours(status)])
    return { corrections: corrections.corrections, leave: leave.requests, extra: extra.extra }
  }, [status])
  const { data, error, isLoading, reload } = useAsync(load)
  const done = () => { setReview(null); reload(); refreshPending() }

  async function cancelLeave(item) {
    setBusy(item.id)
    try {
      await authService.cancelAdminLeave(item.id)
      showToast('Leave cancelled.')
      done()
    } catch (reason) {
      showToast(reason.message, 'error')
    } finally {
      setBusy(null)
    }
  }

  const tabs = [
    { id: 'corrections', label: 'Corrections', count: pending.corrections || undefined },
    { id: 'leave', label: 'Leave', count: pending.leave || undefined },
    { id: 'extra', label: 'Extra hours', count: pending.extra || undefined },
  ]
  const kindLabel = (kind) => CORRECTION_KINDS.find((item) => item.value === kind)?.label ?? kind

  return (
    <div className="att-stack">
      <Card>
        <div className="att-filters">
          <Tabs tabs={tabs} activeTab={tab} onChange={(id) => setParams(id === 'corrections' ? {} : { tab: id })} label="Request type" />
          <FilterChips label="Show" options={STATUS_FILTERS} value={status} onChange={setStatus} />
        </div>
      </Card>

      {error && <Alert variant="error" title="Could not load requests">{error.message}</Alert>}
      {!data && !error && <Skeleton variant="card" className="att-skeleton-tall" />}

      {data && tab === 'corrections' && (
        <Card aria-busy={isLoading}>
          {data.corrections.length === 0 ? <EmptyState title="Nothing here">{status === 'pending' ? 'No corrections are waiting for you.' : 'No corrections match.'}</EmptyState> : (
            <ul className="att-requests">
              {data.corrections.map((item) => (
                <li key={item.id}>
                  <div className="att-request-main">
                    <Person employee={item.employee} when={`asked ${dateLabel(item.created_at.slice(0, 10))}`} />
                    <strong>{dateLabel(item.work_date, { weekday: 'long', month: 'long', day: 'numeric' })} · {kindLabel(item.kind)}</strong>
                    <div className="att-compare">
                      <div><strong>Before</strong>{item.before ? `${timeLabel(item.before.check_in_at, item.timezone)} – ${item.before.check_out_at ? timeLabel(item.before.check_out_at, item.timezone) : 'no check-out'} (${item.before.status})` : 'No record'}</div>
                      <div><strong>Requested</strong>{timeLabel(item.requested_check_in, item.timezone)} – {item.requested_check_out ? timeLabel(item.requested_check_out, item.timezone) : 'open'}</div>
                    </div>
                    <p>{item.reason}</p>
                    {item.review_note && <p className="att-review-note">{item.reviewed_by}: {item.review_note}</p>}
                  </div>
                  <div className="att-request-side">
                    <Badge variant={BADGE[item.status] ?? 'slate'}>{item.status}</Badge>
                    {item.status === 'pending' && (
                      <>
                        <Button type="button" size="sm" onClick={() => setReview({ kind: 'correction', item, decision: 'approve' })}>Approve</Button>
                        <Button type="button" size="sm" variant="secondary" onClick={() => setReview({ kind: 'correction', item, decision: 'reject' })}>Reject</Button>
                      </>
                    )}
                  </div>
                </li>
              ))}
            </ul>
          )}
          <p className="att-fine">Times are in each employee's own timezone.</p>
        </Card>
      )}

      {data && tab === 'leave' && (
        <Card aria-busy={isLoading}>
          {data.leave.length === 0 ? <EmptyState title="Nothing here">{status === 'pending' ? 'No leave requests are waiting for you.' : 'No leave requests match.'}</EmptyState> : (
            <ul className="att-requests">
              {data.leave.map((item) => (
                <li key={item.id}>
                  <div className="att-request-main">
                    <Person employee={item.employee} when={`asked ${dateLabel(item.created_at.slice(0, 10))}`} />
                    <strong>{item.type_label} · {item.days} day{item.days === 1 ? '' : 's'}</strong>
                    <span>{item.start_date === item.end_date ? dateLabel(item.start_date) : `${dateLabel(item.start_date)} – ${dateLabel(item.end_date)}`}{item.half_day ? ' (half day)' : ''}</span>
                    <p>{item.reason}</p>
                    {item.review_note && <p className="att-review-note">{item.reviewed_by}: {item.review_note}</p>}
                    {item.work_date_requested && <p><strong>Asks to work on {dateLabel(item.work_date_requested)}:</strong> {item.work_request_note}</p>}
                  </div>
                  <div className="att-request-side">
                    <Badge variant={BADGE[item.status] ?? 'slate'}>{item.status}</Badge>
                    {item.work_date_requested && (
                      <>
                        <Button type="button" size="sm" onClick={() => setReview({ kind: 'work', item, decision: 'approve' })}>Let them work</Button>
                        <Button type="button" size="sm" variant="secondary" onClick={() => setReview({ kind: 'work', item, decision: 'reject' })}>Keep the leave</Button>
                      </>
                    )}
                    {item.status === 'pending' && (
                      <>
                        <Button type="button" size="sm" onClick={() => setReview({ kind: 'leave', item, decision: 'approve' })}>Approve</Button>
                        <Button type="button" size="sm" variant="secondary" onClick={() => setReview({ kind: 'leave', item, decision: 'reject' })}>Reject</Button>
                      </>
                    )}
                    {item.status === 'approved' && <Button type="button" size="sm" variant="ghost" loading={busy === item.id} onClick={() => cancelLeave(item)}>Cancel leave</Button>}
                  </div>
                </li>
              ))}
            </ul>
          )}
        </Card>
      )}

      {data && tab === 'extra' && (
        <Card aria-busy={isLoading}>
          {data.extra.length === 0 ? <EmptyState title="Nothing here">{status === 'pending' ? 'No overtime or day-off work is waiting for you.' : 'No extra hours match.'}</EmptyState> : (
            <ul className="att-requests">
              {data.extra.map((item) => (
                <li key={item.id}>
                  <div className="att-request-main">
                    <Person employee={item.employee} when={dateLabel(item.work_date, { weekday: 'long', month: 'long', day: 'numeric' })} />
                    <strong>{minutesLabel(item.extra_minutes)} {item.kind === 'day_off' ? 'work on a day off' : 'overtime'}</strong>
                    <span>{timeLabel(item.check_in_at, item.timezone)} – {timeLabel(item.check_out_at, item.timezone)} · {minutesLabel(item.worked_minutes)} worked</span>
                    {item.note && <p className="att-review-note">{item.reviewed_by}: {item.note}</p>}
                  </div>
                  <div className="att-request-side">
                    <Badge variant={BADGE[item.status] ?? 'slate'}>{item.status}</Badge>
                    {item.status === 'pending' && (
                      <>
                        <Button type="button" size="sm" onClick={() => setReview({ kind: 'extra', item, decision: 'approve' })}>Approve</Button>
                        <Button type="button" size="sm" variant="secondary" onClick={() => setReview({ kind: 'extra', item, decision: 'reject' })}>Reject</Button>
                      </>
                    )}
                  </div>
                </li>
              ))}
            </ul>
          )}
          <p className="att-fine">Times are in each employee's own timezone.</p>
        </Card>
      )}

      {review && (
        <ReviewModal
          open
          decision={review.decision}
          title={review.kind === 'work' ? `work on a leave day for ${review.item.employee.name}` : review.kind === 'leave' ? `leave for ${review.item.employee.name}` : review.kind === 'extra' ? `extra hours for ${review.item.employee.name}` : `the correction for ${review.item.employee.name}`}
          summary={review.kind === 'work'
            ? <p className="att-muted">Takes {dateLabel(review.item.work_date_requested)} out of the leave. The other days stay approved.</p>
            : review.kind === 'extra'
            ? <p className="att-muted">{minutesLabel(review.item.extra_minutes)} {review.item.kind === 'day_off' ? 'of work on a day off' : 'of overtime'} on {dateLabel(review.item.work_date)}.</p>
            : review.kind === 'leave'
            ? <p className="att-muted">{review.item.type_label}, {review.item.days} day(s), {dateLabel(review.item.start_date)}{review.item.start_date !== review.item.end_date ? ` – ${dateLabel(review.item.end_date)}` : ''}.</p>
            : <p className="att-muted">{dateLabel(review.item.work_date)}: {timeLabel(review.item.requested_check_in, review.item.timezone)} – {review.item.requested_check_out ? timeLabel(review.item.requested_check_out, review.item.timezone) : 'open'}{review.item.requested_check_out ? ` (${minutesLabel((new Date(review.item.requested_check_out) - new Date(review.item.requested_check_in)) / 60000)} on site, before breaks)` : ''}.</p>}
          run={async (decision, note) => {
            const { kind, item } = review
            if (kind === 'work') return authService.decideLeaveWork(item.id, decision, note)
            if (kind === 'leave') return authService.reviewAdminLeave(item.id, decision, note)
            if (kind === 'extra') return authService.reviewAdminExtraHours(item.id, decision, note)
            try {
              return await authService.reviewAdminAttendanceCorrection(item.id, decision, note)
            } catch (reason) {
              // The day was edited after the request: replacing that edit needs a second yes.
              if (!reason.errors?.overwrite || !window.confirm(reason.errors.overwrite[0])) throw reason
              return authService.reviewAdminAttendanceCorrection(item.id, decision, note, true)
            }
          }}
          onClose={() => setReview(null)}
          onDone={done}
        />
      )}
    </div>
  )
}
