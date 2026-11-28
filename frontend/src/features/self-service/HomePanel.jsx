import { useCallback } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../auth/authService'
import { useAsync } from '../../hooks/useAsync'
import { Card, RelativeTime } from '../../components/ui'
import { StatusChip } from './shared'

const TO_ANSWER = [
  ['notices', 'Notices to read', '/my-work/notices'],
  ['questions', 'Questions to explain', '/my-work/notices'],
  ['requests', 'Requests needing your answer', '/my-work/help'],
  ['policies', 'Policies to confirm', '/my-work/announcements'],
]

// The top of the employee's home page: what is waiting for them, their open requests and the latest announcements.
// It stays out of the way when there is nothing, and when the server cannot answer.
export function HomePanel() {
  const load = useCallback(() => authService.getMyHome(), [])
  const { data } = useAsync(load)
  if (!data?.to_answer) return null
  const waiting = TO_ANSWER.filter(([key]) => data.to_answer[key] > 0)

  return (
    <>
      {waiting.length > 0 && (
        <section aria-label="Things to answer">
          <ul className="ss-todo">
            {waiting.map(([key, label, to]) => <li key={key}><Link to={to}><strong>{data.to_answer[key]}</strong><span>{label}</span></Link></li>)}
          </ul>
        </section>
      )}
      {(data.open_requests.length > 0 || data.announcements.length > 0) && (
        <div className="ss-grid">
          {data.open_requests.length > 0 && (
            <Card title="My open requests">
              <ul className="ss-list">
                {data.open_requests.map((row) => (
                  <li key={row.id}>
                    <Link className="ss-main" to={`/my-work/help/${row.id}`}><strong>{row.subject}</strong><span className="ss-muted">{row.type_label}</span></Link>
                    <StatusChip status={row.status} />
                  </li>
                ))}
              </ul>
            </Card>
          )}
          {data.announcements.length > 0 && (
            <Card title="Announcements">
              <ul className="ss-list">
                {data.announcements.map((item) => (
                  <li key={item.id}>
                    <Link className="ss-main" to="/my-work/announcements"><strong>{item.title}</strong><span className="ss-muted">{item.kind === 'policy' ? 'Policy' : 'Announcement'} · <RelativeTime date={item.published_at} /></span></Link>
                  </li>
                ))}
              </ul>
            </Card>
          )}
        </div>
      )}
    </>
  )
}
