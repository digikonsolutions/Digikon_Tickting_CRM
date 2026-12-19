import { useCallback } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../auth/authService'
import { useAsync } from '../../hooks/useAsync'
import { Badge, Card, PageHeader, Skeleton } from '../../components/ui'
import { formatDate } from '../../lib/format'
import { Problem } from './shared'
import { SalarySection } from './SalarySection'
import { appLocale } from '../../lib/locale'

const TYPE_LABELS = { payslip: 'Payslip', contract: 'Contract', experience_letter: 'Experience letter', nda: 'NDA', degree: 'Degree', cv: 'CV', cnic_front: 'CNIC (front)', cnic_back: 'CNIC (back)', other: 'Document' }
const month = (period) => (period ? new Date(`${period}-01T00:00:00`).toLocaleDateString(appLocale(), { month: 'long', year: 'numeric' }) : '')
const size = (bytes) => (bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`)

function useLoaded(call) {
  const load = useCallback(() => call(), [call])
  return useAsync(load)
}

const myDocuments = () => authService.listMyDocuments()
const myTeam = () => authService.getMyTeam()
const myData = () => authService.getMyData()

export function MyDocumentsPage() {
  const { data, error } = useLoaded(myDocuments)
  const payslips = data?.documents.filter((d) => d.type === 'payslip') ?? []
  const others = data?.documents.filter((d) => d.type !== 'payslip') ?? []
  const list = (rows) => (
    <ul className="ss-list">
      {rows.map((doc) => (
        <li key={doc.id}>
          <span className="ss-main">
            <strong>{doc.type === 'payslip' ? month(doc.period) : doc.name}</strong>
            <span className="ss-muted">{TYPE_LABELS[doc.type] ?? doc.type} · {size(doc.size_bytes)}</span>
          </span>
          <a className="ui-button ui-button-secondary ui-button-sm" href={authService.myDocumentUrl(doc.id)}>Download</a>
        </li>
      ))}
    </ul>
  )
  return (
    <section className="page ss-page">
      <PageHeader eyebrow="Company" title="Pay and documents" subtitle="Your salary from attendance, invoices, payslips, contract and letters." action={<Link className="ui-button ui-button-secondary" to="/my-work/help">Ask for a letter</Link>} />
      <SalarySection />
      <h2 className="ss-heading">Documents</h2>
      <Problem error={error} />
      {!data && !error && <Skeleton variant="card" />}
      {data && (
        <div className="ss-grid">
          <Card title="Payslips">{payslips.length ? list(payslips) : <p className="ss-muted">No payslips have been added yet.</p>}</Card>
          <Card title="Contract and letters">{others.length ? list(others) : <p className="ss-muted">Nothing has been shared with you yet.</p>}</Card>
        </div>
      )}
    </section>
  )
}

export function TeamPage() {
  const { data, error } = useLoaded(myTeam)
  return (
    <section className="page ss-page">
      <PageHeader eyebrow="Company" title="Team" subtitle="Holidays, who is away in the next two weeks, and whom to contact." />
      <Problem error={error} />
      {!data && !error && <Skeleton variant="card" />}
      {data && (
        <div className="ss-grid">
          <Card title="Holidays">
            {data.holidays.length ? (
              <ul className="ss-list">{data.holidays.map((h) => <li key={h.date}><span className="ss-main"><strong>{h.name}</strong></span><span>{formatDate(h.date)}</span></li>)}</ul>
            ) : <p className="ss-muted">No holidays are listed.</p>}
          </Card>
          <Card title="Who is away">
            {data.away.length ? (
              <ul className="ss-list">
                {data.away.map((row, index) => (
                  <li key={`${row.name}-${row.from}-${index}`}>
                    <span className="ss-main"><strong>{row.name}</strong></span>
                    <span>{formatDate(row.from)}{row.to !== row.from ? ` to ${formatDate(row.to)}` : ''}</span>
                    {row.half_day && <Badge variant="slate">Half day</Badge>}
                  </li>
                ))}
              </ul>
            ) : <p className="ss-muted">Nobody is away.</p>}
          </Card>
          <Card title="Busy right now">
            {data.busy?.length ? (
              <ul className="ss-list">{data.busy.map((row) => <li key={`${row.name}-${row.until}`}><span className="ss-main"><strong>{row.name}</strong><span className="ss-muted">{row.label}</span></span><span>until {new Date(row.until).toLocaleTimeString(appLocale(), { hour: '2-digit', minute: '2-digit' })}</span></li>)}</ul>
            ) : <p className="ss-muted">Nobody has set a status.</p>}
          </Card>
          <Card title="Whom to contact">
            <ul className="ss-list">{data.contacts.map((c) => <li key={c.email}><span className="ss-main"><strong>{c.name}</strong><span className="ss-muted">{c.role}</span></span><a href={`mailto:${c.email}`}>{c.email}</a></li>)}</ul>
          </Card>
        </div>
      )}
    </section>
  )
}

export function MyDataPage() {
  const { data, error } = useLoaded(myData)
  return (
    <section className="page ss-page">
      <PageHeader eyebrow="Me" title="My data" subtitle="Your work activity notice and your records." />
      <Problem error={error} />
      {!data && !error && <Skeleton variant="card" />}
      {data && (
        <>
          <p>{data.consent ? `You accepted version ${data.consent.version} of the work activity notice on ${formatDate(data.consent.accepted_at.slice(0, 10))}.` : `You have not accepted the current notice (version ${data.policy.version}).`}</p>
          {/* Closed until asked for: the details are there for whoever wants them, not on show. */}
          <details className="ss-details">
            <summary>What is stored about me</summary>
            <ul className="ss-list">
              {data.stored.map((row) => (
                <li key={row.label}>
                  <span className="ss-main"><strong>{row.label}</strong>{row.oldest && <span className="ss-muted">{formatDate(row.oldest)} to {formatDate(row.newest)}</span>}</span>
                  <strong>{row.count}</strong>
                </li>
              ))}
            </ul>
          </details>
          <details className="ss-details">
            <summary>Read the {data.policy.title.toLowerCase()}</summary>
            <div className="ss-stack">
              <p className="ss-text">{data.policy.summary}</p>
              <dl className="ss-stack">{data.policy.categories.map((c) => <div key={c.key}><dt><strong>{c.label}</strong></dt><dd className="ss-text">{c.description}</dd></div>)}</dl>
              <p className="ss-text"><strong>Never recorded:</strong> {data.policy.not_collected.join('; ')}.</p>
              <p className="ss-text"><strong>Who can see it:</strong> {data.policy.viewers}</p>
              <p className="ss-text"><strong>How long:</strong> {data.policy.retention}</p>
            </div>
          </details>
          <p className="ss-muted">To correct something or ask a question, <Link to="/my-work/help">send a request</Link>.</p>
        </>
      )}
    </section>
  )
}
