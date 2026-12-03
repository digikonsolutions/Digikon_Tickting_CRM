import { formatDuration } from '../../historyData'
import { SiteIcon } from '../SiteIcon'
import './workHistory.css'

// The most visited sites as one compact list: time spent, drawn and written.
export function SiteBars({ sites, empty = 'No browsing recorded in this period.' }) {
  if (sites.length === 0) return <p className="wh-empty">{empty}</p>
  const most = Math.max(1, ...sites.map((site) => site.seconds))
  return (
    <ul className="wh-sites" aria-label="Most visited sites">
      {sites.map((site) => (
        <li key={site.domain}>
          <SiteIcon domain={site.domain} size="sm" />
          <span className="wh-site-name">{site.domain}</span>
          <span className="wh-bar" aria-hidden="true"><i style={{ width: `${(site.seconds / most) * 100}%` }} /></span>
          <span className="wh-site-time">{formatDuration(site.seconds)} · {site.visits} visit{site.visits === 1 ? '' : 's'}</span>
        </li>
      ))}
    </ul>
  )
}
