import { useId } from 'react'
import { Link } from 'react-router-dom'
import { Card } from './Card'

/**
 * The standard dashboard card: a header with title, one line of context and an optional "View all" link or action,
 * then the content. Every dashboard block uses this, so all cards share one header, padding and border.
 */
export function Panel({ title, subtitle, link, action, children, className = '', ...props }) {
  const titleId = useId()
  return (
    <Card
      className={`ui-panel ${className}`.trim()}
      aria-labelledby={titleId}
      header={(
        <div className="ui-panel-head">
          <div>
            <h2 id={titleId}>{title}</h2>
            {subtitle && <p>{subtitle}</p>}
          </div>
          {(link || action) && (
            <div className="ui-panel-tools">
              {action}
              {link && <Link className="ui-link" to={link.to}>{link.label}</Link>}
            </div>
          )}
        </div>
      )}
      {...props}
    >
      {children}
    </Card>
  )
}
