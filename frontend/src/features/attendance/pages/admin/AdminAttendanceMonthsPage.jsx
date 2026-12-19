import { useCallback, useState } from 'react'
import { authService } from '../../../../auth/authService'
import { useAsync } from '../../../../hooks/useAsync'
import { Alert, Badge, Button, Card, Input, Skeleton, useToast } from '../../../../components/ui'
import { appLocale } from '../../../../lib/locale'
import { formatMoney } from '../../../../lib/format'

const monthName = (month) => new Date(`${month}-01T00:00:00`).toLocaleDateString(appLocale(), { month: 'long', year: 'numeric' })

/**
 * The salary invoices of one closed month: who has one, who is held for review, who has no salary recorded, and
 * issuing what is missing.
 */
function Invoices({ month, initial = null }) {
  const [data, setData] = useState(initial)
  const [busy, setBusy] = useState(false)
  const [problem, setProblem] = useState(null)

  async function run(call) {
    setBusy(true)
    setProblem(null)
    try {
      setData(await call())
    } catch (failure) {
      setProblem(failure.message)
    } finally {
      setBusy(false)
    }
  }

  if (!data) {
    return (
      <div>
        <Button type="button" size="sm" variant="secondary" loading={busy} onClick={() => run(() => authService.getMonthInvoices(month))}>Salary invoices</Button>
        {problem && <small role="alert">{problem}</small>}
      </div>
    )
  }

  return (
    <div className="att-invoices">
      {data.invoices.length === 0 ? <small>No invoices yet.</small> : (
        <ul>
          {data.invoices.map((invoice) => (
            <li key={invoice.id}><a className="adm-link" href={authService.adminInvoiceUrl(invoice.id)}>{invoice.number}</a> {invoice.employee} · {formatMoney(invoice.net, invoice.currency)}</li>
          ))}
        </ul>
      )}
      {data.held?.length > 0 && (
        <Alert variant="warning" title="Held for review: no check-in all month">
          <p>No invoice was sent to these people. If their attendance is missing, reopen the month, add it and close again. If the figure is right, issue it.</p>
          <ul>
            {data.held.map((person) => (
              <li key={person.employee_id}>
                {person.employee} · {person.absent_days} absent day{person.absent_days === 1 ? '' : 's'} · {formatMoney(person.net, person.currency)}{' '}
                <Button type="button" size="sm" variant="secondary" loading={busy} aria-label={`Issue the invoice for ${person.employee} as calculated`} onClick={() => run(() => authService.issueMonthInvoices(month, [person.employee_id]))}>Issue as calculated</Button>
              </li>
            ))}
          </ul>
        </Alert>
      )}
      {data.without_salary.length > 0 && <small>No salary recorded (add it on the employee&apos;s Letters tab): {data.without_salary.join(', ')}.</small>}
      {data.not_started?.length > 0 && <small>Not invoiced, with no joining date and no check-in (add a joining date on the employee&apos;s Employment tab, then issue missing invoices): {data.not_started.join(', ')}.</small>}
      <div><Button type="button" size="sm" variant="ghost" loading={busy} onClick={() => run(() => authService.issueMonthInvoices(month))}>Issue missing invoices</Button></div>
      {problem && <small role="alert">{problem}</small>}
    </div>
  )
}

/** Month close for payroll: a closed month cannot change, and its CSV and PDF stay as they were at closing. */
export function AdminAttendanceMonthsPage() {
  const { showToast } = useToast()
  const load = useCallback(() => authService.listAttendanceMonths(), [])
  const { data, error, reload } = useAsync(load)
  const [busy, setBusy] = useState(null)
  const [problem, setProblem] = useState(null)
  const [reopening, setReopening] = useState(null)
  const [reason, setReason] = useState('')
  // The invoices of the month just closed are shown straight away, so held ones are not missed.
  const [justClosed, setJustClosed] = useState(null)

  async function close(month) {
    setJustClosed(null)
    await authService.closeAttendanceMonth(month)
    // The month is closed even if this second read fails; the list stays one click away.
    const invoices = await authService.getMonthInvoices(month).catch(() => null)
    setJustClosed({ month, invoices })
  }

  async function act(month, call, done) {
    setBusy(month)
    setProblem(null)
    try {
      await call()
      showToast(done)
      setReopening(null)
      setReason('')
      await reload()
    } catch (failure) {
      setProblem(Object.values(failure.errors ?? {}).flat()[0] ?? failure.message)
    } finally {
      setBusy(null)
    }
  }

  if (error && !data) return <Alert variant="error" title="Could not load the months">{error.message}</Alert>
  if (!data) return <Skeleton variant="card" className="att-skeleton-tall" />

  return (
    <div className="att-stack">
      {problem && <Alert variant="error">{problem}</Alert>}
      <Card title="Months" description="Close a month once everything in it is decided. Check the columns of the payroll file with whoever runs payroll before relying on it.">
        <ul className="att-audit">
          {data.months.map((item) => (
            <li key={item.month}>
              <div className="att-month-row">
                <strong>{monthName(item.month)}</strong>
                {item.closed ? <Badge variant="success">Closed</Badge> : <Badge variant="slate">Open</Badge>}
                <span className="att-month-actions">
                  {item.closed ? (
                    <>
                      <a className="ui-button ui-button-secondary ui-button-sm" href={authService.attendanceMonthExportUrl(item.month, 'csv')}>CSV</a>
                      <a className="ui-button ui-button-secondary ui-button-sm" href={authService.attendanceMonthExportUrl(item.month, 'pdf')}>PDF</a>
                      <Button type="button" size="sm" variant="ghost" onClick={() => { setReopening(item.month); setReason('') }}>Reopen…</Button>
                    </>
                  ) : (
                    <Button type="button" size="sm" loading={busy === item.month} loadingText="Closing…" disabled={item.blockers.includes('The month has not ended yet.')} onClick={() => act(item.month, () => close(item.month), `${monthName(item.month)} closed.`)}>Close month</Button>
                  )}
                </span>
              </div>
              {item.closed && item.closed_by && <small>Closed by {item.closed_by}</small>}
              {item.closed && <Invoices month={item.month} initial={justClosed?.month === item.month ? justClosed.invoices : null} />}
              {!item.closed && item.reopen_reason && <small>Reopened: {item.reopen_reason}</small>}
              {!item.closed && item.blockers.length > 0 && <small>{item.blockers.join(' ')}</small>}
              {reopening === item.month && (
                <form className="ui-form" onSubmit={(event) => { event.preventDefault(); act(item.month, () => authService.reopenAttendanceMonth(item.month, reason.trim()), 'Month reopened.') }}>
                  <Input id={`reopen-${item.month}`} label="Why is it being reopened?" maxLength={500} value={reason} onChange={(event) => setReason(event.target.value)} />
                  <div className="att-quick">
                    <Button type="submit" size="sm" variant="danger" loading={busy === item.month} disabled={reason.trim().length < 5}>Reopen month</Button>
                    <Button type="button" size="sm" variant="ghost" onClick={() => setReopening(null)}>Cancel</Button>
                  </div>
                </form>
              )}
            </li>
          ))}
        </ul>
      </Card>
    </div>
  )
}
