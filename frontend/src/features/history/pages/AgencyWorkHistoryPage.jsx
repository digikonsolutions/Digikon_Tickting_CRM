import { useCallback } from 'react'
import { useSearchParams } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Alert, Button, EmptyState, Input, PageHeader, Select, Skeleton, Tabs } from '../../../components/ui'
import { todayStr } from '../../../lib/format'
import { ActivityTab, BrowsingTab, ReportTab, SnapshotsTab } from '../components/agency/HistoryTabs'
import { SharingNotice } from '../components/agency/SharingNotice'
import { rangeFor } from '../historyData'
import '../components/agency/workHistory.css'

const TABS = [{ id: 'report', label: 'Report' }, { id: 'browsing', label: 'Browsing' }, { id: 'snapshots', label: 'Snapshots' }, { id: 'activity', label: 'Work activity' }]
const PERIODS = [['today', 'Today'], ['yesterday', 'Yesterday'], ['7d', 'Last 7 days'], ['30d', 'Last 30 days'], ['custom', 'Custom dates']]

// The agency owner's view of their employees' work: a report, then browsing, snapshots and work activity. Read only.
// The period, employee and tab are kept in the address, so a view can be bookmarked or linked from the dashboard.
export function AgencyWorkHistoryPage() {
  const [params, setParams] = useSearchParams()
  const tab = TABS.some((item) => item.id === params.get('tab')) ? params.get('tab') : 'report'
  const period = PERIODS.some(([value]) => value === params.get('period')) ? params.get('period') : '7d'
  const employeeId = params.get('employee') ?? ''
  const range = rangeFor(period, { from: params.get('from') || todayStr(), to: params.get('to') || todayStr() })
  const valid = range.from <= range.to
  const filters = { from: range.from, to: range.to, employee_id: employeeId }
  const set = (patch) => setParams((current) => {
    const next = new URLSearchParams(current)
    Object.entries(patch).forEach(([key, value]) => (value ? next.set(key, value) : next.delete(key)))
    return next
  }, { replace: true })

  // The list of people comes without the employee filter, so the picker always offers everyone.
  const loadPeople = useCallback(() => authService.getAgencyMonitoring('overview', { from: range.from, to: range.from }), [range.from])
  const people = useAsync(loadPeople)
  const loadReport = useCallback(
    () => (tab === 'report' && valid ? authService.getAgencyMonitoring('overview', { from: range.from, to: range.to, employee_id: employeeId }) : Promise.resolve(null)),
    [tab, valid, range.from, range.to, employeeId],
  )
  const report = useAsync(loadReport)
  const employees = people.data?.employees ?? []
  const chosen = employeeId ? employees.filter((person) => String(person.id) === employeeId) : employees
  const error = people.error ?? report.error

  return (
    <section className="page wh-page">
      <PageHeader
        eyebrow="Agency workspace"
        title="Work history"
        subtitle="What your assigned employees worked on since they joined your agency."
        action={tab === 'report' && report.data ? <Button type="button" variant="secondary" onClick={() => window.print()}>Print report</Button> : null}
      />

      {error && <Alert variant="error" title="Could not load work history">{error.message}<div className="ui-retry"><Button type="button" size="sm" variant="secondary" onClick={() => { people.reload(); report.reload() }}>Try again</Button></div></Alert>}
      {!people.data && !error && <Skeleton variant="card" />}

      {people.data && employees.length === 0 && <EmptyState title="No employees assigned">Work history appears here once an employee is assigned to your agency.</EmptyState>}

      {employees.length > 0 && (
        <>
          <div className="wh-filters">
            <Select label="Employee" value={employeeId} onChange={(event) => set({ employee: event.target.value })}>
              <option value="">Everyone</option>{employees.map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
            </Select>
            <Select label="Period" value={period} onChange={(event) => set({ period: event.target.value === '7d' ? '' : event.target.value })}>
              {PERIODS.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
            </Select>
            {period === 'custom' && (
              <>
                <Input label="From" type="date" value={range.from} max={range.to} onChange={(event) => set({ from: event.target.value })} />
                <Input label="To" type="date" value={range.to} min={range.from} max={todayStr()} onChange={(event) => set({ to: event.target.value })} />
              </>
            )}
          </div>
          <SharingNotice employees={chosen} />
          <Tabs tabs={TABS} activeTab={tab} onChange={(next) => set({ tab: next === 'report' ? '' : next })} label="Work history sections" />
          <div role="tabpanel" aria-label={TABS.find((item) => item.id === tab).label}>
            {!valid && <Alert variant="warning">The start date is after the end date.</Alert>}
            {valid && tab === 'report' && (report.data ? <ReportTab report={report.data} /> : !report.error && <Skeleton variant="card" />)}
            {valid && tab === 'browsing' && <BrowsingTab filters={filters} />}
            {valid && tab === 'snapshots' && <SnapshotsTab filters={filters} />}
            {valid && tab === 'activity' && <ActivityTab filters={filters} />}
          </div>
        </>
      )}
    </section>
  )
}
