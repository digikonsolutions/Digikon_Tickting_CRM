import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../../../auth/authService'
import { useAsync } from '../../../../../hooks/useAsync'
import { Alert, Button, DropdownMenu, Icon, PageHeader } from '../../../../../components/ui'
import { AgencyStatusModal } from '../../../../admin/agencies/AgencyStatusModal'
import {
  AttentionCard, ContractsCard, DashboardSkeleton, DirectoryCard, RecentProjectsCard, SupportActivityCard,
} from './AdminDashboardCards'
import { DeliveryCard, HoursCard, KpiTiles, QuickActions } from './AdminOverviewParts'
import { useUrgentCounts } from '../../../../admin/pages/useUrgentCounts'
import './adminDashboard.css'
import './adminOverview.css'

const NEW_ITEMS = [
  { label: 'Employee', to: '/admin/employees/new' },
  { label: 'Agency owner', to: '/admin/agency-owners/new' },
]

const timeLabel = (iso) => (iso ? new Date(iso).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }) : '')

// One request feeds the whole page. Order: the numbers, how projects are delivered and hours booked, recent projects with
// what needs attention, contracts and support, and last the employee and agency lists behind tabs.
export const AdminDashboard = () => {
  const [filter, setFilter] = useState('all')
  const [agencyAction, setAgencyAction] = useState(null)
  // The chips narrow only the capacity list, so they re-request with a filter. The previous data stays on
  // screen while that is in flight (useAsync keeps it), so the page never flashes back to a skeleton.
  const load = useCallback(() => authService.getAdminDashboard({ employeeFilter: filter }), [filter])
  const { data, error, isLoading, reload } = useAsync(load)
  const urgent = useUrgentCounts(true)
  const refreshing = isLoading && Boolean(data)

  return (
    <section className="page dashboard admin-dashboard">
      <PageHeader
        eyebrow="Administration"
        title="Workspace overview"
        subtitle={<span aria-live="polite">{data ? `Last updated ${timeLabel(data.generated_at)}` : 'Support, projects and people at a glance.'}</span>}
        action={(
          <div className="adm-header-actions">
            <Link className="ui-button ui-button-secondary ui-button-md" to="/admin/reports">Reports</Link>
            <Button type="button" variant="secondary" loading={refreshing} loadingText="Refreshing…" onClick={reload}>Refresh</Button>
            <DropdownMenu label="Create new" triggerLabel="New" triggerIcon={<Icon name="plus" size={17} />} items={NEW_ITEMS} />
          </div>
        )}
      />

      {error && !data && (
        <Alert variant="error" title="Could not load the dashboard">
          {error.message}
          <div className="ui-retry"><Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></div>
        </Alert>
      )}
      {error && data && (
        <Alert variant="warning" title="Could not refresh">
          Showing the last data we loaded. {error.message}
          <div className="ui-retry"><Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></div>
        </Alert>
      )}

      {!data && !error && <DashboardSkeleton />}

      {data && (
        <>
          <KpiTiles data={data} />
          <div className="ad-duo">
            <DeliveryCard work={data.work_summary} agencies={data.agency_rows ?? []} />
            <HoursCard days={data.scheduled_hours} budget={data.weekly_budget_hours} employees={data.employees} people={data.employee_capacity ?? []} />
          </div>
          <div className="ad-trio">
            <RecentProjectsCard projects={data.recent_projects ?? []} />
            <AttentionCard items={data.attention} urgent={urgent} />
            <QuickActions />
          </div>
          <div className="ad-duo">
            <ContractsCard contracts={data.contracts} />
            {data.support && <SupportActivityCard support={data.support} />}
          </div>
          <DirectoryCard data={data} filter={filter} onFilter={setFilter} busy={refreshing} onToggle={setAgencyAction} />
        </>
      )}

      <AgencyStatusModal key={agencyAction?.id ?? 'none'} agency={agencyAction} onClose={() => setAgencyAction(null)} onDone={reload} />
    </section>
  )
}