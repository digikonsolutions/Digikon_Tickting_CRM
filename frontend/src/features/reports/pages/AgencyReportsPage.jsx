import { useCallback } from 'react'
import { authService } from '../../../auth/authService'
import { useAuth } from '../../../auth/useAuth'
import { useAsync } from '../../../hooks/useAsync'
import { DownloadMenu, PageHeader, Tabs } from '../../../components/ui'
import { ReportFilterBar } from '../components/ReportFilterBar'
import { OverviewTab } from '../components/OverviewTab'
import { EmployeesTab } from '../components/EmployeesTab'
import { ProjectsTab } from '../components/ProjectsTab'
import { TicketsTab } from '../components/TicketsTab'
import { ReportInsights } from '../components/ReportInsights'
import '../components/reportInsights.css'
import { loadFilterOptions } from '../loadFilterOptions'
import { useReportFilters } from '../useReportFilters'
import { ROLES } from '../../../auth/roles'
import { HelperResultsCard } from '../../dashboard/pages/roles/agency/HelperResultsCard'

const AGENCY_TABS = [
  { id: 'overview', label: 'Overview' },
  { id: 'employees', label: 'Employees' },
  { id: 'projects', label: 'Projects' },
  { id: 'tickets', label: 'Tickets' },
]

const EMPTY_OPTIONS = { agencies: [], employees: [], clients: [] }

const TAB_STATUSES = {
  overview: [],
  employees: ['scheduled', 'in_progress', 'completed', 'cancelled'],
  projects: ['scheduled', 'in_progress', 'completed', 'cancelled'],
  tickets: ['todo', 'in_progress', 'in_review', 'blocked', 'waiting_on_client', 'changes_requested', 'done', 'cancelled'],
}

export function AgencyReportsPage() {
  const { user } = useAuth()

  const filters = useReportFilters({
    initialTab: 'overview',
    allowedTabs: AGENCY_TABS.map((t) => t.id),
  })

  // A stable loader: useAsync re-runs whenever the function changes, so an inline arrow would refetch on every render.
  const loadOptions = useCallback(() => loadFilterOptions('agency', user?.role), [user?.role])
  const { data: filterOptions } = useAsync(loadOptions)

  const loadReportData = useCallback(
    () => authService.getReport('agency', filters.tab, filters.apiParams),
    [filters.tab, filters.apiParams]
  )
  const {
    data: reportData,
    error: reportError,
    isLoading,
    reload: reloadReport,
  } = useAsync(loadReportData)

  // The Download menu shows its own progress and errors.
  function handleExport() {
    return authService.downloadReport('agency', filters.tab, filters.apiParams)
  }

  function handlePrint() {
    window.print()
  }

  return (
    <div className="rp-page">
      <div className="rp-page-head">
        <PageHeader
          eyebrow="Analytics"
          title="Reports"
          subtitle="View project delivery trends, employee allocation, and ticket throughput."
        />
        <div className="rp-header-actions">
          <DownloadMenu
            onPdf={handlePrint}
            onCsv={handleExport}
            pdfHint="This report as it is on screen"
            csvHint={`The ${filters.tab} rows, with your filters`}
          />
        </div>
      </div>

      <Tabs
        tabs={AGENCY_TABS}
        activeTab={filters.tab}
        onChange={filters.setTab}
        label="Report sections"
      />

      <ReportFilterBar
        filters={filters}
        scope="agency"
        role={user?.role}
        tabStatuses={TAB_STATUSES[filters.tab] ?? []}
        filterOptions={filterOptions ?? EMPTY_OPTIONS}
      />

      {/* Live announcement region for screen readers */}
      <div className="rp-sr-only" aria-live="polite" aria-atomic="true">
        {isLoading
          ? `Loading ${filters.tab} report data…`
          : `${filters.tab} report loaded. ${reportData?.pagination?.total !== undefined ? `${reportData.pagination.total} records.` : ''}`}
      </div>

      {/* Report tab container */}
      <div id="rp-tab-panel" role="tabpanel" aria-label={`${filters.tab} report`}>
        <ReportInsights tab={filters.tab} params={filters.apiParams} />
        {filters.tab === 'overview' && (
          <OverviewTab
            data={reportData}
            isLoading={isLoading}
            error={reportError}
            onRetry={reloadReport}
            scope="agency"
          />
        )}
        {/* How the AI helpers did: an owner's report, so it lives here rather than on the dashboard. */}
        {filters.tab === 'overview' && user?.role === ROLES.AGENCY_OWNER && <div className="rp-helper-results"><HelperResultsCard /></div>}
        {filters.tab === 'employees' && (
          <EmployeesTab
            data={reportData}
            isLoading={isLoading}
            error={reportError}
            onRetry={reloadReport}
            filters={filters}
            scope="agency"
          />
        )}
        {filters.tab === 'projects' && (
          <ProjectsTab
            data={reportData}
            isLoading={isLoading}
            error={reportError}
            onRetry={reloadReport}
            filters={filters}
            scope="agency"
          />
        )}
        {filters.tab === 'tickets' && (
          <TicketsTab
            data={reportData}
            isLoading={isLoading}
            error={reportError}
            onRetry={reloadReport}
            filters={filters}
            scope="agency"
          />
        )}
      </div>
    </div>
  )
}
