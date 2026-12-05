import { useCallback, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Button, EmptyState, Icon, Skeleton } from '../../../components/ui'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { announceDepartmentsChanged } from '../components/TeamShell'
import '../team.css'

const FILTERS = [['all', 'All'], ['unread', 'Unread'], ['mentions', 'Mentions']]
const KINDS = {
  mention: ['chat', 'Mention'], assigned: ['user', 'Assigned'], blocked: ['alert', 'Blocked'], review: ['check', 'Review'], update: ['info', 'Update'],
}

const ago = (iso) => {
  const minutes = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 60000))
  if (minutes < 1) return 'just now'
  if (minutes < 60) return `${minutes} min ago`
  if (minutes < 1440) return `${Math.round(minutes / 60)} h ago`
  return `${Math.round(minutes / 1440)} d ago`
}

/** The Team inbox: what needs the person's attention on team work, newest first. */
export function TeamInboxPage() {
  const [filter, setFilter] = useState('all')
  const { data, error, isLoading, reload } = useAsync(useCallback(() => authService.getTeamInbox(filter), [filter]))
  const navigate = useNavigate()
  const [busy, setBusy] = useState(false)

  const open = async (item) => {
    if (!item.read) {
      try { await authService.markNotificationRead(item.id) } catch { /* Opening the task matters more than the mark. */ }
      announceDepartmentsChanged()
    }
    if (item.url) navigate(item.url)
  }
  const readAll = async () => {
    setBusy(true)
    try {
      await authService.readAllTeamInbox()
      announceDepartmentsChanged()
      reload()
    } finally {
      setBusy(false)
    }
  }

  return (
    <section className="team-page tinbox">
      <header className="tinbox-head">
        <div>
          <h1>Inbox</h1>
          <p className="team-meta">Mentions, assignments and tasks that need you.</p>
        </div>
        <Button type="button" variant="secondary" size="sm" loading={busy} disabled={!data?.unread} onClick={readAll}>Mark all as read{data?.unread ? ` (${data.unread})` : ''}</Button>
      </header>
      <div className="team-actions team-segment" role="group" aria-label="Show">
        {FILTERS.map(([key, label]) => <Button key={key} type="button" size="sm" variant={filter === key ? 'primary' : 'secondary'} aria-pressed={filter === key} onClick={() => setFilter(key)}>{label}</Button>)}
      </div>
      {isLoading && !data && <Skeleton />}
      <ApiErrorMessage error={error} />
      {data && data.items.length === 0 && <EmptyState title={filter === 'all' ? 'You are all caught up' : 'Nothing here'}>{filter === 'all' ? 'Mentions and assignments will arrive here.' : 'Try another filter.'}</EmptyState>}
      {data && data.items.length > 0 && (
        <ul className="tinbox-list">
          {data.items.map((item) => {
            const [icon, label] = KINDS[item.kind] ?? KINDS.update
            return (
              <li key={item.id}>
                <button type="button" className={`tinbox-item${item.read ? '' : ' is-unread'}`} onClick={() => open(item)}>
                  <span className={`tinbox-icon is-${item.kind}`}><Icon name={icon} size={18} /></span>
                  <span className="tinbox-text">
                    <b>{item.title}</b>
                    {item.body && <span>{item.body}</span>}
                    <small>{label}{item.actor ? ` · ${item.actor}` : ''} · {ago(item.at)}</small>
                  </span>
                  {!item.read && <i className="tinbox-dot" aria-label="Unread" />}
                </button>
              </li>
            )
          })}
        </ul>
      )}
    </section>
  )
}
