import { KpiCard, Meter } from '../../../../components/ui'
import { formatDate, formatDateRange, formatHours, formatHoursOf } from '../../../../lib/format'
import { isWaitingOnViewer } from '../../../../lib/ticketStatus'

/**
 * Four scannable KPIs across the top of the project page: ticket progress, hours budget,
 * schedule dates, and items waiting on the viewer.
 */
export function ProjectSummaryStrip({
  project,
  tickets,
  role,
  scheduleState,
  hoursTotal,
  projectTicketHours,
  expectedDelivery,
  onSelectWaiting,
  onOpenTimeline,
}) {
  const nonCancelled = tickets.filter((ticket) => ticket.status !== 'cancelled')
  const doneCount = nonCancelled.filter((ticket) => ticket.status === 'done').length
  const openCount = nonCancelled.length - doneCount
  const waitingCount = nonCancelled.filter(
    (ticket) => ticket.status === 'waiting_on_client' || ticket.status === 'in_review' || isWaitingOnViewer(ticket.waiting_on, role),
  ).length

  const loggedHours = project.hours?.logged ?? nonCancelled.reduce((sum, ticket) => sum + Number(ticket.logged_hours ?? 0), 0)
  const hoursValue = hoursTotal
    ? formatHoursOf(projectTicketHours, hoursTotal, { between: ' / ', alone: '' })
    : formatHours(loggedHours)
  const hoursSubtext = hoursTotal
    ? `${formatHours(loggedHours)} logged · ${Math.round(Math.min(100, (projectTicketHours / hoursTotal) * 100))}% in tickets`
    : 'No hours are planned for this project yet.'

  const datesValue = scheduleState === 'confirmed'
    ? formatDateRange(project.start_date, project.due_date)
    : scheduleState === 'awaiting'
      ? 'Awaiting schedule'
      : 'To be confirmed'

  const datesSubtext = expectedDelivery
    ? `Expected delivery ${formatDate(expectedDelivery)}`
    : project.due_date
      ? `Target due ${formatDate(project.due_date)}`
      : 'No target date yet'

  const waitingCard = (
    <KpiCard
      title="Waiting on you"
      icon="inbox"
      value={waitingCount}
      subtext={waitingCount > 0 ? 'Review or answer tickets' : 'Nothing needs your input'}
      tone={waitingCount > 0 ? 'warning' : 'teal'}
    />
  )

  return (
    <ul className="pd-kpis" aria-label="Project at a glance">
      <li>
        <KpiCard
          title="Tickets"
          icon="ticket"
          value={nonCancelled.length > 0 ? `${doneCount} / ${nonCancelled.length}` : '0'}
          subtext={nonCancelled.length > 0 ? `${openCount} open · ${doneCount} done` : 'No tickets yet'}
          tone="teal"
        />
      </li>
      <li>
        <KpiCard
          title="Project hours"
          icon="clock"
          value={hoursValue}
          subtext={hoursSubtext}
          tone="teal"
        >
          {hoursTotal && (
            <div className="pd-kpi-meter">
              <Meter
                value={projectTicketHours}
                max={hoursTotal}
                label="Ticket hours versus project hours"
              />
            </div>
          )}
        </KpiCard>
      </li>
      <li>
        <button type="button" className="pd-kpi-btn" onClick={onOpenTimeline}>
          <KpiCard
            title="Schedule"
            icon="calendar"
            value={datesValue}
            subtext={datesSubtext}
            tone="teal"
          />
        </button>
      </li>
      <li>
        {waitingCount > 0
          ? <button type="button" className="pd-kpi-btn" onClick={onSelectWaiting}>{waitingCard}</button>
          : waitingCard}
      </li>
    </ul>
  )
}
