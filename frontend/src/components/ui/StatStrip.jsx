import { Link } from 'react-router-dom'

/** Linked key numbers in one aligned row; a number is coloured only when it needs action (tone warning or danger). */
export function StatStrip({ label, stats }) {
  return (
    <ul className="ui-stat-strip" aria-label={label}>
      {stats.map((stat) => (
        <li key={stat.label}>
          <Link className={stat.tone ? `ui-stat is-${stat.tone}` : 'ui-stat'} to={stat.to}>
            <span className="ui-stat-label">{stat.label}</span>
            <strong>{stat.value}</strong>
            <small>{stat.hint}</small>
          </Link>
        </li>
      ))}
    </ul>
  )
}
