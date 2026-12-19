import { Skeleton } from '../../../../components/ui'

/** Structured loading skeleton matching the redesigned ProjectDetailPage (KPI strip + 2-column workspace). */
export function ProjectDetailSkeleton() {
  return (
    <div className="pd-skeleton" aria-busy="true" aria-label="Loading project" role="status">
      <div className="pd-kpis">
        {Array.from({ length: 4 }, (_, index) => (
          <Skeleton key={index} variant="card" className="pd-skeleton-kpi" />
        ))}
      </div>
      <div className="pd-layout">
        <div className="pd-main">
          <Skeleton variant="card" className="pd-skeleton-main" />
        </div>
        <div className="pd-side">
          <Skeleton variant="card" className="pd-skeleton-side" />
          <Skeleton variant="card" className="pd-skeleton-side" />
        </div>
      </div>
    </div>
  )
}
