import { jumpTo } from './jumpTo'
import { useCallback } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../../../auth/authService'
import { useAsync } from '../../../../../hooks/useAsync'
import { Badge, Button, Icon, Meter, Panel, TicketKey } from '../../../../../components/ui'
import { formatDate, formatDateRange, formatMoney, pluralize } from '../../../../../lib/format'
import { UpgradeLink } from '../../../../agency/components/UpgradeLink'

const hours = (value) => `${Number(value).toFixed(Number(value) % 1 === 0 ? 0 : 1)} h`
const SEVERITY = { danger: ['Urgent', 'danger'], warning: ['Soon', 'warning'], info: ['Info', 'info'] }
const TYPE_ICON = { tickets_waiting: 'ticket', overdue_projects: 'briefcase', due_soon_projects: 'calendar', no_employee: 'users', employee_at_capacity: 'users', employee_near_capacity: 'users', contract_ends_soon: 'file', rush_quotes: 'alert', support_quotes: 'file', support_waiting: 'chat' }
const WAITING_SHOWN = 5

/**
 * The owner's one inbox: account alerts (loudest first), then the tickets waiting on them, then what to keep an eye on.
 * Replaces the separate "Needs attention" and "Today" cards, which listed overlapping work in two styles.
 */
export function NeedsActionCard({ items, onRequest }) {
  const load = useCallback(async () => (await authService.getDailySummary?.()) ?? null, [])
  const today = useAsync(load)
  const sections = today.data?.sections ?? []
  const waitingSections = sections.filter((section) => section.waiting_on_you)
  const waiting = waitingSections.flatMap((section) => section.items.map((item) => ({ ...item, section: section.title })))
  const waitingCount = waitingSections.reduce((sum, section) => sum + section.count, 0)
  const watch = sections.filter((section) => !section.waiting_on_you)
  const alerts = [...items].sort((a, b) => rank(a.severity) - rank(b.severity))
  const urgent = alerts.filter((item) => item.severity === 'danger').length
  const clear = alerts.length === 0 && waitingCount === 0 && watch.length === 0 && !today.error

  const summary = clear
    ? 'No items need action.'
    : [
      alerts.length > 0 && `${alerts.length} ${pluralize(alerts.length, 'alert')}${urgent > 0 ? ` (${urgent} urgent)` : ''}`,
      waitingCount > 0 && `${waitingCount} waiting on you`,
    ].filter(Boolean).join(' · ') || 'Nothing is waiting on you.'

  return (
    <Panel title="Needs action" subtitle={summary} link={waitingCount > WAITING_SHOWN ? { to: '/agency/tickets?waiting=you', label: 'View all' } : undefined}>
      {clear ? (
        <p className="od-clear"><Icon name="check" size={16} /> Projects, tickets, hours and your plan are on track.</p>
      ) : (
        <div className="od-inbox">
          {alerts.length > 0 && (
            <section aria-label="Alerts">
              <h3 className="od-group-label">Alerts</h3>
              <ul className="od-list" aria-label="Items that need attention">
                {alerts.map((item) => {
                  const [label, variant] = SEVERITY[item.severity] ?? SEVERITY.info
                  return (
                    <li key={item.type} className={`od-row is-${item.severity}`}>
                      <span className="od-row-icon" aria-hidden="true"><Icon name={TYPE_ICON[item.type] ?? 'info'} size={16} /></span>
                      <span className="od-row-text">{item.label}</span>
                      <Badge variant={variant}>{label}</Badge>
                      {item.action.href
                        ? <PayLink href={item.action.href} size="sm">{item.action.label}</PayLink>
                        : item.action.to
                        ? <Link className="ui-button ui-button-sm ui-button-secondary" to={item.action.to}>{item.action.label}</Link>
                        : <Button type="button" size="sm" variant="secondary" onClick={() => onRequest(item.action.request)}>{item.action.label}</Button>}
                    </li>
                  )
                })}
              </ul>
            </section>
          )}

          {waiting.length > 0 && (
            <section aria-label="Waiting on you">
              <h3 className="od-group-label">Waiting on you <span className="od-count">{waitingCount}</span></h3>
              <ul className="od-list" aria-label="Tickets waiting on you">
                {waiting.slice(0, WAITING_SHOWN).map((item) => (
                  <li key={item.link + item.title} className="od-row">
                    <span className="od-row-key">{item.ref ? <TicketKey ticketKey={item.ref} /> : <Icon name="ticket" size={16} />}</span>
                    <span className="od-row-text">
                      <Link to={item.link}>{item.title}</Link>
                      <small>{item.section}{item.detail ? ` · ${item.detail}` : ''}</small>
                    </span>
                    <Link className="ui-button ui-button-sm ui-button-secondary" to={item.link} onClick={() => jumpTo(item.link)} aria-label={`Open ${item.ref ? `${item.ref}: ` : ''}${item.title}`}>Open</Link>
                  </li>
                ))}
              </ul>
            </section>
          )}

          {watch.length > 0 && (
            <section aria-label="Keep an eye on">
              <h3 className="od-group-label">Keep an eye on</h3>
              <div className="od-watch">
                {watch.map((section) => (
                  <details key={section.key} className="od-watch-group">
                    <summary><span className={`od-dot is-${section.severity}`} aria-hidden="true" />{section.title}<span className="od-count">{section.count}</span></summary>
                    <ul aria-label={section.title}>
                      {section.items.map((item) => (
                        <li key={item.link + item.title}>
                          {item.ref && <TicketKey ticketKey={item.ref} />}
                          <Link to={item.link}>{item.title}</Link>
                          {item.detail && <small>{item.detail}</small>}
                        </li>
                      ))}
                    </ul>
                    {section.count > section.items.length && <p>And {section.count - section.items.length} more.</p>}
                  </details>
                ))}
              </div>
            </section>
          )}

          {today.error && (
            <p className="od-inline-error" role="alert">Could not load the tickets waiting on you. <button type="button" className="inline-link" onClick={today.reload}>Try again</button></p>
          )}
        </div>
      )}
    </Panel>
  )
}

const rank = (severity) => ({ danger: 0, warning: 1 }[severity] ?? 2)

/** The plan's own checkout page (Whop), in a new tab: the agency pays there itself, no request needed. */
function PayLink({ href, size = 'sm', primary = true, children }) {
  return (
    <a className={`ui-button ui-button-${primary ? 'primary' : 'secondary'} ui-button-${size}`} href={href} target="_blank" rel="noopener noreferrer">
      {children}
      <Icon name="external" size={14} />
      <span className="sr-only"> (opens the secure checkout in a new tab)</span>
    </a>
  )
}

// When the contract ends, in words, and whether that is worth colour: only inside the last 30 days.
function renewal(contract) {
  const days = contract.days_remaining
  const date = contract.renews_on ?? contract.ends_on
  const verb = contract.renews_on ? 'Renews' : 'Ends'
  if (days == null) return { text: 'No end date', tone: null }
  if (days < 0) return { text: `Ended ${formatDate(date)} · ${pluralize(-days, 'day')} ago`, tone: 'danger' }
  return { text: `${verb} ${formatDate(date)} · ${days} ${pluralize(days, 'day')} left`, tone: days <= 7 ? 'danger' : days <= 30 ? 'warning' : null }
}

/** Plan & usage: the plan, included hours, seats and renewal in one compact card. The full contract stays one click away. */
export function PlanUsageCard({ dashboard, onRequest }) {
  const { contract, limits, seats } = dashboard
  const h = limits.hours
  const percent = h.allowed ? Math.min(100, Math.round((h.used / h.allowed) * 100)) : null
  const ends = contract ? renewal(contract) : null
  const facts = contract && [
    ['Starts', contract.starts_on && formatDate(contract.starts_on)], ['Ends', contract.ends_on && formatDate(contract.ends_on)],
    ['Auto renew', contract.auto_renew == null ? null : contract.auto_renew ? 'Yes' : 'No'], ['Payment terms', contract.payment_terms],
    ['Price', contract.price != null ? formatMoney(contract.price, contract.currency) : null],
  ]

  return (
    <Panel title="Plan & usage" subtitle={contract ? contract.plan_name ?? 'Contract' : 'No contract on file'}>
      <div className="od-plan" id="plan" tabIndex={-1} aria-label="Your contract">
        {contract?.status && (
          <div className="od-plan-row">
            <span>Status</span>
            <Badge variant={contract.status === 'active' ? 'success' : 'warning'}>{String(contract.status).replace(/^./, (first) => first.toUpperCase())}</Badge>
          </div>
        )}
        {ends && (
          <div className="od-plan-row">
            <span>Term</span>
            <strong className={ends.tone ? `is-${ends.tone}` : undefined}>{ends.text}</strong>
          </div>
        )}
        {!contract && <p className="od-plan-note">Your plan has not been set up yet, so no seat or hour limits apply.</p>}

        <div className="od-plan-meter">
          {percent != null ? (
            <>
              <div className="od-plan-row"><span>Included hours</span><strong>{hours(h.used)} / {hours(h.allowed)}</strong></div>
              <Meter value={h.used} max={h.allowed} label="Included hours used this period" />
              <small>{percent}% used · {hours(h.remaining)} left · {formatDateRange(h.period_start, h.period_end)}</small>
            </>
          ) : (
            <div className="od-plan-row"><span>Hours this month</span><strong>{hours(h.used)} <small>no limit</small></strong></div>
          )}
        </div>
        <div className="od-plan-row"><span>Employee seats</span><strong>{seats.seats != null ? `${seats.used} / ${seats.seats}` : seats.used}</strong></div>

        <div className="od-plan-actions">
          {h.allowed != null && <Button type="button" variant="secondary" size="sm" onClick={() => onRequest('more_hours')}>Request more hours</Button>}
          {contract && (contract.payment_url
            ? <PayLink href={contract.payment_url} primary={Boolean(ends?.tone || contract.hours_used_up)}>Pay to renew</PayLink>
            : <Button type="button" size="sm" variant={ends?.tone ? 'primary' : 'secondary'} onClick={() => onRequest('renewal')}>Request renewal</Button>)}
        </div>
        {contract?.upgrade && (
          <div className="od-plan-upgrade">
            <p className="od-plan-note">
              Need more? <strong>{contract.upgrade.name}</strong>
              {contract.upgrade.employees != null && ` includes ${contract.upgrade.employees} ${pluralize(contract.upgrade.employees, 'employee')}`}.
            </p>
            <UpgradeLink upgrade={contract.upgrade} primary={Boolean(h.reached || limits.employees?.reached || limits.client_accounts?.reached)} />
          </div>
        )}
        {(contract?.payment_url || contract?.upgrade) && <p className="od-plan-note">Pay securely through Whop. Your plan changes once the payment goes through.</p>}

        {contract && (
          <details className="od-details">
            <summary>Contract details</summary>
            <dl className="od-facts">{facts.map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value ?? <span className="od-muted">—</span>}</dd></div>)}</dl>
            {contract.features?.length > 0 && <ul className="od-includes">{contract.features.map((item) => <li key={item}>{item}</li>)}</ul>}
            {contract.document_available && <a className="ui-button ui-button-secondary ui-button-sm od-download" href={authService.agencyContractDocumentUrl()}><Icon name="download" size={16} /> Download contract</a>}
          </details>
        )}
      </div>
    </Panel>
  )
}
