import { Skeleton } from '../../../../../components/ui'

/** The owner dashboard while it loads: the same shape as the page (key numbers, then work and account columns). */
export function AgencyDashboardSkeleton() {
  return (
    <div aria-busy="true" aria-label="Loading dashboard" role="status" className="od-skeleton">
      <div className="od-kpis">{Array.from({ length: 5 }, (_, index) => <Skeleton key={index} variant="card" className="od-skeleton-kpi" />)}</div>
      <div className="od-layout">
        <div className="od-col-main"><Skeleton variant="card" className="od-skeleton-card" /><Skeleton variant="card" className="od-skeleton-card" /></div>
        <div className="od-col-side"><Skeleton variant="card" className="od-skeleton-card" /></div>
      </div>
    </div>
  )
}
