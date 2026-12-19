import { jumpTo } from './jumpTo'
import { useCallback } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../../../auth/authService'
import { useAsync } from '../../../../../hooks/useAsync'
import { Button, Panel } from '../../../../../components/ui'
import './todayCard.css'

// "Today": the tickets that need this person, those waiting on them opened first. The server reads them from the
// tickets by plain rules; no AI is involved.
export function TodayCard() {
  const load = useCallback(async () => (await authService.getDailySummary?.()) ?? null, [])
  const { data, error, reload } = useAsync(load)

  if (error) {
    return (
      <Panel title="Today" subtitle="Could not load today’s tickets.">
        <div><Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></div>
      </Panel>
    )
  }
  if (!data?.sections) return null

  // The morning brief: the first things waiting on this person, each one tap away.
  const start = data.sections.filter((section) => section.waiting_on_you).flatMap((section) => section.items.map((item) => ({ ...item, section: section.title }))).slice(0, 3)

  return (
    <Panel title="Today" subtitle={data.headline}>
      {start.length > 0 && (
        <div className="today-brief">
          <strong>Start here</strong>
          <ol aria-label="Start here">
            {start.map((item) => (
              <li key={item.link + item.title}>
                <span>{item.title}<small>{item.section}{item.detail ? ` · ${item.detail}` : ''}</small></span>
                <Link className="ui-button ui-button-secondary ui-button-sm" to={item.link} onClick={() => jumpTo(item.link)} aria-label={`Open ${item.ref ? `${item.ref}: ` : ''}${item.title}`}>Open</Link>
              </li>
            ))}
          </ol>
        </div>
      )}
      {data.sections.length > 0 && (
        <div className="today-sections">
          {data.sections.map((section) => (
            <details key={section.key} className={`today-section is-${section.severity}`} open={section.waiting_on_you}>
              <summary><span>{section.title}</span> <strong>{section.count}</strong></summary>
              <ul aria-label={section.title}>
                {section.items.map((item) => (
                  <li key={item.link + item.title}>
                    <Link to={item.link}>{item.ref ? `${item.ref}: ${item.title}` : item.title}</Link>
                    <small>{item.detail}</small>
                  </li>
                ))}
              </ul>
              {section.count > section.items.length && <p>And {section.count - section.items.length} more.</p>}
            </details>
          ))}
        </div>
      )}
    </Panel>
  )
}
