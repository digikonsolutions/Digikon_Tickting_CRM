import { Link } from 'react-router-dom'
import { authService } from '../../../../../auth/authService'
import { Badge, Button, Icon } from '../../../../../components/ui'
import { formatDate, formatDateRange, pluralize } from '../../../../../lib/format'

const hours = (value) => `${Number(value).toFixed(Number(value) % 1 === 0 ? 0 : 1)} h`
const SEVERITY = { danger: { label: 'Urgent', icon: 'alert' }, warning: { label: 'Soon', icon: 'clock' }, info: { label: 'Info', icon: 'info' } }
const TYPE_ICON = { tickets_waiting: 'ticket', overdue_projects: 'briefcase', due_soon_projects: 'calendar', no_employee: 'users', employee_at_capacity: 'users', employee_near_capacity: 'users', contract_ends_soon: 'file', rush_quotes: 'alert', support_quotes: 'file', support_waiting: 'chat' }

/** Everything that wants the owner's action, loudest first: red for urgent, amber for soon. */
export function UrgentCard({ items, onRequest }) {
  const urgent = items.filter((item) => item.severity === 'danger').length
  const tone = urgent > 0 ? 'danger' : items.length > 0 ? 'warning' : 'clear'
  const headline = urgent > 0
    ? `${urgent} urgent ${pluralize(urgent, 'thing')} to act on`
    : items.length > 0 ? `${items.length} ${pluralize(items.length, 'thing')} to look at soon` : 'You’re all caught up'

  return (
    <section className={`od-urgent is-${tone}`} aria-label="Needs attention">
      <header>
        <span className="od-urgent-mark" aria-hidden="true"><Icon name={tone === 'clear' ? 'check' : 'alert'} size={20} /></span>
        <div>
          <p className="od-kicker">Needs attention</p>
          <h2>{headline}</h2>
        </div>
      </header>
      {items.length === 0 ? (
        <p className="od-urgent-clear">Projects, tickets, hours and your plan are all on track.</p>
      ) : (
        <ul aria-label="Items that need attention">
          {items.map((item) => {
            const severity = SEVERITY[item.severity] ?? SEVERITY.info
            return (
              <li key={item.type} className={`od-attention is-${item.severity}`}>
                <span className="od-attention-icon" aria-hidden="true"><Icon name={TYPE_ICON[item.type] ?? severity.icon} size={16} /></span>
                <span className="od-attention-text"><span className="od-severity">{severity.label}</span>{item.label}</span>
                {item.action.to
                  ? <Link className={`ui-button ui-button-sm ${item.severity === 'danger' ? 'ui-button-danger' : 'ui-button-secondary'}`} to={item.action.to}>{item.action.label}</Link>
                  : <Button type="button" size="sm" variant={item.severity === 'danger' ? 'danger' : 'secondary'} onClick={() => onRequest(item.action.request)}>{item.action.label}</Button>}
              </li>
            )
          })}
        </ul>
      )}
    </section>
  )
}

// How the end of the contract reads: the number to show, its words and how loud it is.
function countdown(contract) {
  const days = contract.days_remaining
  if (days == null) return { value: '∞', label: 'No end date', tone: 'ok' }
  const renewing = Boolean(contract.renews_on)
  if (days < 0) return { value: -days, label: `${pluralize(-days, 'day')} since it ended`, tone: 'danger' }
  return { value: days, label: `${pluralize(days, 'day')} until it ${renewing ? 'renews' : 'ends'}`, tone: days <= 7 ? 'danger' : days <= 30 ? 'warning' : 'ok' }
}

/** The contract, always in view: plan, time left, included hours, seats and what the owner can do about it. */
export function ContractCard({ dashboard, onRequest }) {
  const { contract, limits, seats } = dashboard
  const h = limits.hours
  const percent = h.allowed ? Math.min(100, Math.round((h.used / h.allowed) * 100)) : null
  const left = contract ? countdown(contract) : null
  const ends = contract?.renews_on ?? contract?.ends_on
  const facts = contract && [
    ['Starts', contract.starts_on && formatDate(contract.starts_on)], ['Ends', contract.ends_on && formatDate(contract.ends_on)],
    ['Auto renew', contract.auto_renew == null ? null : contract.auto_renew ? 'Yes' : 'No'], ['Payment terms', contract.payment_terms],
    ['Price', contract.price != null ? `${contract.price} ${contract.currency ?? ''}`.trim() : null],
  ]

  return (
    <section className={`od-contract${left ? ` is-${left.tone}` : ' is-none'}`} aria-label="Your contract">
      <header>
        <div>
          <p className="od-kicker">Your contract</p>
          <h2>{contract ? contract.plan_name ?? 'Contract' : 'No contract on file'}</h2>
        </div>
        {contract?.status && <Badge variant={contract.status === 'active' ? 'success' : 'warning'}>{String(contract.status).replace(/^./, (first) => first.toUpperCase())}</Badge>}
      </header>

      {left ? (
        <p className="od-countdown">
          <strong>{left.value}</strong>
          <span>{left.label}{ends ? <small>{formatDate(ends)}</small> : null}</span>
        </p>
      ) : (
        <p className="od-contract-note">Your plan has not been set up yet, so no seat or hour limits apply.</p>
      )}

      <div className="od-contract-hours">
        {percent != null ? (
          <>
            <p><strong>{hours(h.used)} used · {hours(h.remaining)} left</strong><span>{percent}%</span></p>
            <div className={`adm-minibar agd-monthbar${percent >= 100 ? ' is-hot' : percent >= 80 ? ' is-warm' : ''}`} role="progressbar" aria-label="Included hours used this period" aria-valuemin="0" aria-valuemax={h.allowed} aria-valuenow={h.used}><span style={{ width: `${percent}%` }} /></div>
            <small>{hours(h.allowed)} included · {formatDateRange(h.period_start, h.period_end)}</small>
          </>
        ) : (
          <p><strong>{hours(h.used)} booked this month</strong><span>No hour limit</span></p>
        )}
        <p className="od-seats">Employee seats: <strong>{seats.seats != null ? `${seats.used} of ${seats.seats}` : seats.used}</strong> assigned</p>
      </div>

      <div className="agd-contract-actions">
        {contract && <Button type="button" size="sm" variant={left && left.tone !== 'ok' ? 'primary' : 'secondary'} onClick={() => onRequest('renewal')}>Request renewal</Button>}
        {h.allowed != null && <Button type="button" variant="secondary" size="sm" onClick={() => onRequest('more_hours')}>Request more hours</Button>}
        {contract?.document_available && <a className="ui-button ui-button-secondary ui-button-sm" href={authService.agencyContractDocumentUrl()}><Icon name="download" size={16} /> Download</a>}
      </div>

      {contract && (
        <details className="od-details">
          <summary>Contract details</summary>
          <dl className="agd-facts">{facts.map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value ?? <span className="adm-muted">—</span>}</dd></div>)}</dl>
          {contract.features?.length > 0 && <ul className="agd-includes">{contract.features.map((item) => <li key={item}>{item}</li>)}</ul>}
        </details>
      )}
    </section>
  )
}
