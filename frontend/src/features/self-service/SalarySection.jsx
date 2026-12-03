import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../auth/authService'
import { useAsync } from '../../hooks/useAsync'
import { Alert, Badge, Button, Card, Skeleton } from '../../components/ui'
import { formatDate, formatHours } from '../../lib/format'
import { Problem } from './shared'

const monthName = (month) => new Date(`${month}-01T00:00:00`).toLocaleDateString(undefined, { month: 'long', year: 'numeric' })
const money = (currency, value) => `${currency} ${Number(value).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
// Per state of a month without an invoice: badge text, badge colour, and what happens next.
const STATE = {
  in_progress: ['This month so far', 'info', 'An estimate. The final invoice appears when the month is closed.'],
  waiting_for_close: ['Waiting for month close', 'warning', 'An estimate. The final invoice appears when the month is closed.'],
  held: ['Invoice on hold', 'warning', 'No check-in is recorded for this month, so no invoice was issued. An administrator has to review it.'],
  not_issued: ['Invoice not issued yet', 'warning', 'The month is closed. An administrator still has to issue your invoice.'],
}

/** One month's calculation: what is paid, what was deducted and why, and the attendance it came from. */
function Statement({ data, show, final = false }) {
  const amount = (value) => (show ? money(data.currency, value) : '••••••')
  const facts = data.attendance
  return (
    <div className="ss-stack">
      <table className="ss-pay">
        <tbody>
          <tr><th scope="row">Monthly salary<span className="ss-muted"> · {data.working_days} working days, {amount(data.daily_rate)} a day</span></th><td>{amount(data.monthly_salary)}</td></tr>
          {data.deductions.map((line) => (
            <tr key={line.key}><th scope="row">{line.label}<span className="ss-muted"> · {line.days} day{line.days === 1 ? '' : 's'}</span></th><td>− {amount(line.amount)}</td></tr>
          ))}
          <tr className="is-total"><th scope="row">{final ? 'Net salary' : data.state === 'in_progress' ? 'Net so far, if nothing else changes' : 'Net salary (not final yet)'}</th><td>{amount(data.net)}</td></tr>
        </tbody>
      </table>
      <p className="ss-muted">
        {formatDate(data.period.from)} to {formatDate(data.period.to)} · {facts.present} day{facts.present === 1 ? '' : 's'} attended · {facts.late} late (not deducted) · {facts.paid_leave} paid leave · {formatHours(facts.worked_minutes / 60)} worked
        {facts.overtime_minutes > 0 && ` · ${formatHours(facts.overtime_minutes / 60)} approved extra time (not paid)`}
      </p>
      {data.incomplete_days.length > 0 && (
        <Alert variant="warning">No check-out on {data.incomplete_days.map((d) => formatDate(d)).join(', ')}. <Link to="/my-work/attendance/requests">Request a correction</Link> so the day counts properly.</Alert>
      )}
    </div>
  )
}

/** Salary from attendance: the running month, and the invoices issued when a month is closed. Amounts start hidden. */
export function SalarySection() {
  const load = useCallback(() => authService.getMyPay(), [])
  const { data, error } = useAsync(load)
  const [show, setShow] = useState(false)

  if (error) return <Problem error={error} />
  if (!data) return <Skeleton variant="card" />
  if (!data.months || !data.invoices) return null

  return (
    <div className="ss-stack">
      <div className="ss-row">
        <h2 className="ss-heading">Salary</h2>
        {(data.months.length > 0 || data.invoices.length > 0) && <Button type="button" size="sm" variant="secondary" aria-pressed={show} onClick={() => setShow((v) => !v)}>{show ? 'Hide amounts' : 'Show amounts'}</Button>}
      </div>
      {!data.salary_on_record && <Alert variant="info">Your salary is not recorded yet, so nothing can be calculated. <Link to="/my-work/help">Ask an administrator</Link>.</Alert>}
      {data.salary_on_record && !data.started && <Alert variant="info">Your salary report starts with your first day of attendance.</Alert>}
      {data.months.map((month) => (
        <Card key={month.month} title={monthName(month.month)}>
          <div className="ss-stack">
            <div className="ss-row"><Badge variant={STATE[month.state]?.[1]}>{STATE[month.state]?.[0]}</Badge><span className="ss-muted">{STATE[month.state]?.[2]}</span></div>
            <Statement data={month} show={show} />
          </div>
        </Card>
      ))}
      {data.invoices.map((invoice) => (
        <Card key={invoice.id} title={`Salary invoice, ${monthName(invoice.month)}`}>
          <div className="ss-stack">
            <div className="ss-row">
              <Badge variant="success">Final</Badge>
              <span className="ss-muted">{invoice.number} · issued {formatDate(invoice.issued_at.slice(0, 10))}</span>
              <a className="ui-button ui-button-primary ui-button-sm ss-push" href={authService.myInvoiceUrl(invoice.id)}>Download PDF</a>
            </div>
            <Statement data={invoice.statement} show={show} final />
          </div>
        </Card>
      ))}
    </div>
  )
}
