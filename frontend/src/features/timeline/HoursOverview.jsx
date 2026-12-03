import { formatHours, formatShortDate } from '../../lib/format'

const share = (part, whole) => (whole > 0 ? `${Math.max(0, Math.min(100, (part / whole) * 100))}%` : '0%')

// The one number that matters, large, and how the tickets use it: planned, given to tickets, remaining or over.
export function HoursOverview({ summary, project }) {
  const { projectTotal, inTickets, remaining, over, rows, entries } = summary
  const estimate = Number(project.estimated_hours)
  const difference = Math.round((projectTotal - estimate) * 100) / 100
  // When the tickets are over, the bar measures against them so the overshoot stays visible.
  const scale = Math.max(projectTotal, inTickets)

  return (
    <section className={`sch-overview${over ? ' is-over' : ''}`} aria-label="Project hours" aria-live="polite">
      <div className="sch-total">
        <span className="sch-label">Total project hours</span>
        <strong data-testid="total-hours">{formatHours(projectTotal)}</strong>
        <span className="sch-sub">
          {entries.length > 0 ? `${entries.length} planned ${entries.length === 1 ? 'day' : 'days'}` : 'No days planned yet'}
          {' · '}due {formatShortDate(project.due_date)}
        </span>
        <span className="sch-sub">
          {estimate > 0
            ? `Agency estimate ${formatHours(estimate)}${difference !== 0 && entries.length > 0 ? ` (${difference > 0 ? '+' : '−'}${formatHours(Math.abs(difference))})` : ''}`
            : 'The agency gave no estimate'}
        </span>
      </div>
      <div className="sch-split">
        <div className="sch-meter" role="img" aria-label={`${formatHours(inTickets)} of ${formatHours(projectTotal)} given to tickets${over ? `, ${formatHours(-remaining)} over` : ''}`}>
          {rows.map((row, index) => <i key={row.id} className={index % 2 ? 'is-alt' : ''} style={{ width: share(Number(row.value || 0), scale) }} title={`${row.key ?? row.title}: ${formatHours(row.value || 0)}`} />)}
          {over && <b style={{ left: share(projectTotal, scale) }} />}
        </div>
        <dl className="sch-figures">
          <div><dt>Given to tickets</dt><dd>{formatHours(inTickets)}</dd></div>
          <div className={over ? 'is-over' : remaining > 0 ? 'is-left' : ''}>
            <dt>{over ? 'Over the total' : 'Remaining'}</dt>
            <dd data-testid="remaining-hours">{formatHours(Math.abs(remaining))}</dd>
          </div>
        </dl>
        <p className="sch-sub">
          {over ? 'The tickets need more hours than the project has.'
            : rows.length === 0 ? 'No tickets yet: all of it is general project work.'
              : remaining > 0 ? 'Remaining hours stay as general project work until you give them to a ticket.'
                : 'Every hour is given to a ticket.'}
        </p>
      </div>
    </section>
  )
}
