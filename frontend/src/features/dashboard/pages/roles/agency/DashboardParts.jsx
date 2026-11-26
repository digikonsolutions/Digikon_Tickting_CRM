import { Link } from 'react-router-dom'
import { Card } from '../../../../../components/ui'

/** One dashboard card: heading, a line of context, an optional link, then the content. */
export function Panel({ title, subtitle, link, children }) {
  return (
    <Card>
      <div className="adm-card-body">
        <div className="adm-card-head">
          <div>
            <h2>{title}</h2>
            {subtitle && <p>{subtitle}</p>}
          </div>
          {link && <Link className="adm-link" to={link.to}>{link.label}</Link>}
        </div>
        {children}
      </div>
    </Card>
  )
}

/** Linked key numbers in one aligned row; a number is coloured only when it needs action. */
export function StatStrip({ label, stats }) {
  return (
    <ul className="od-stats" aria-label={label}>
      {stats.map((stat) => (
        <li key={stat.label}>
          <Link className={stat.tone ? `adm-stat is-${stat.tone}` : 'adm-stat'} to={stat.to}>
            <span className="adm-stat-label">{stat.label}</span>
            <strong>{stat.value}</strong>
            <small>{stat.hint}</small>
          </Link>
        </li>
      ))}
    </ul>
  )
}
