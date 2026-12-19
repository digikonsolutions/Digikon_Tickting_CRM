import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Button, Icon } from '../../../components/ui'
import { formatShortDate } from '../../../lib/format'

function ago(iso) {
  const minutes = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 60000))
  if (minutes < 1) return 'just now'
  if (minutes < 60) return `${minutes} min ago`
  if (minutes < 1440) return `${Math.round(minutes / 60)} h ago`
  return formatShortDate(iso)
}

/** How the person was told: the app's inbox and, if they allow it, email. */
function deliveredVia(item) {
  const who = item.to_name ?? 'The employee'
  const channels = item.channels ?? []
  if (channels.length === 0) return `Notifications are off for ${who}, so nothing reached them.`
  const parts = [channels.includes('database') && 'in their app inbox', channels.includes('mail') && 'by email'].filter(Boolean)
  return `Sent to ${who} ${parts.join(' and ')}.`
}

/**
 * "Needs your decision": the few projects (or, on the Tickets page, tickets) where the owner is the next step, each with the button that does it, and
 * "Recent activity": what was applied lately, with Undo while it can still be taken back.
 */
export function ProjectDecisions({ feed, onApply, onUndo }) {
  const [undoing, setUndoing] = useState(null)
  if (!feed) return null
  const { decisions, activity } = feed
  if (decisions.length === 0 && activity.length === 0) return null

  async function undo(item) {
    setUndoing(item.id)
    try { await onUndo(item) } finally { setUndoing(null) }
  }

  return (
    <section className="apd" aria-label="Decisions and activity">
      <div className="apd-col">
        <h2>Needs your decision{decisions.length > 0 && <span className="apd-count">{decisions.length}</span>}</h2>
        {decisions.length === 0
          ? <p className="apd-empty"><Icon name="check" size={14} /> Nothing is waiting on you.</p>
          : (
            <ul className="apd-list">
              {decisions.map((item) => {
                const action = item.next_action
                const isTicket = item.ticket_id !== undefined
                const to = isTicket ? `/tickets/${item.ticket_key}` : `/agency/projects/${item.project_id}`
                const target = isTicket
                  ? { id: item.ticket_id, project_id: item.project_id, key: item.ticket_key, title: item.ticket_title }
                  : { id: item.project_id, title: item.project_title }
                return (
                  <li key={isTicket ? `t${item.ticket_id}` : item.project_id}>
                    <span className="apd-what">
                      <Link to={to}>{isTicket ? `${item.ticket_key} ${item.ticket_title}` : item.project_title}</Link>
                      <small>{isTicket && item.project_title ? `${item.project_title} · ` : ''}{action.detail}{item.due_date ? ` · due ${formatShortDate(item.due_date)}` : ''}</small>
                    </span>
                    {action.kind === 'apply'
                      ? <Button type="button" size="sm" variant="secondary" onClick={() => onApply(target, action)}>{action.label}</Button>
                      : <Link className="ui-button ui-button-secondary ui-button-sm" to={action.to}>{action.label}</Link>}
                  </li>
                )
              })}
            </ul>
          )}
      </div>
      <div className="apd-col">
        <h2>Recent activity</h2>
        {activity.length === 0
          ? <p className="apd-empty">Nothing has been sent yet.</p>
          : (
            <ul className="apd-list">
              {activity.map((item) => (
                <li key={item.id} className={item.undone ? 'is-undone' : undefined}>
                  <span className="apd-what">
                    <span>{item.text}{item.project_title && <> {item.type === 'ask_ticket_update' ? 'in' : 'on'} <Link to={`/agency/projects/${item.project_id}`}>{item.project_title}</Link></>}</span>
                    <small>{item.undone ? 'Taken back' : `${ago(item.at)}${item.auto ? ' · automatic' : item.by ? ` by ${item.by}` : ''}`}</small>
                    {item.note && (
                      <details className="apd-note">
                        <summary>See the note</summary>
                        <blockquote>{item.note}</blockquote>
                        <p>{deliveredVia(item)}</p>
                      </details>
                    )}
                  </span>
                  {item.can_undo && <Button type="button" size="sm" variant="ghost" loading={undoing === item.id} onClick={() => undo(item)}>Undo</Button>}
                </li>
              ))}
            </ul>
          )}
      </div>
    </section>
  )
}