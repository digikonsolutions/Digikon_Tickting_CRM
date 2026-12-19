import { Skeleton } from '../../../../components/ui'

/** Structured loading skeleton matching TicketPage (header + stepper + 2-column workspace). */
export function TicketDetailSkeleton() {
  return (
    <div className="td-skeleton" aria-busy="true" aria-label="Loading ticket" role="status">
      <Skeleton variant="card" className="td-skeleton-header" />
      <Skeleton variant="card" className="td-skeleton-stepper" />
      <div className="td-layout">
        <div className="td-main">
          <Skeleton variant="card" className="td-skeleton-main" />
        </div>
        <div className="td-side">
          <Skeleton variant="card" className="td-skeleton-side" />
        </div>
      </div>
    </div>
  )
}
