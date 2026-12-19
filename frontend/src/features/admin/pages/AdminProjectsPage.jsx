import { useCallback, useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, EmptyState, FilterChips, Input, KpiCard, PageHeader, Pagination, ProjectStatusBadge, Skeleton } from '../../../components/ui'
import { formatDate, formatHours, pluralize } from '../../../lib/format'
import { AdminProjectCard, projectDates, projectLoggedHours, projectProgress } from '../components/AdminProjectCard'
import './adminProjects.css'

const STATUS_FILTERS = [{ value: '', label: 'All' }, { value: 'scheduled', label: 'Scheduled' }, { value: 'in_progress', label: 'In progress' }, { value: 'completed', label: 'Completed' }, { value: 'cancelled', label: 'Cancelled' }]
const OPEN = ['scheduled', 'in_progress']
const overdue = (project) => OPEN.includes(project.status) && project.due_date && project.due_date < new Date().toISOString().slice(0, 10)
const includes = (value, query) => !query || String(value ?? '').toLowerCase().includes(query.toLowerCase())
const csvValue = (value) => `"${String(value ?? '').replaceAll('"', '""')}"`

function downloadProjectReport(projects) {
  const headings = ['Project', 'Client', 'Agency', 'Employee', 'Status', 'Deadline', 'Tickets completed', 'Tickets total', 'Progress', 'Logged hours', 'Estimated hours']
  const rows = projects.map((project) => {
    const progress = projectProgress(project)
    return [project.title, project.client?.name, project.agency_name, project.employee?.name, project.status, project.due_date, progress.done, progress.total, `${progress.percent}%`, projectLoggedHours(project), project.estimated_hours]
  })
  const blob = new Blob([[headings, ...rows].map((row) => row.map(csvValue).join(',')).join('\n')], { type: 'text/csv;charset=utf-8' })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url; link.download = 'digikon-projects-report.csv'; link.click()
  URL.revokeObjectURL(url)
}

export function AdminProjectsPage() {
  const [page, setPage] = useState(1); const [search, setSearch] = useState(''); const [searchInput, setSearchInput] = useState('')
  const [view, setView] = useState('list'); const [agency, setAgency] = useState(''); const [employee, setEmployee] = useState(''); const [client, setClient] = useState(''); const [deadline, setDeadline] = useState('all'); const [dateFrom, setDateFrom] = useState(''); const [dateTo, setDateTo] = useState(''); const [sort, setSort] = useState('newest')
  const [searchParams] = useSearchParams()
  const [status, setStatus] = useState(() => { const wanted = searchParams.get('status') ?? ''; return STATUS_FILTERS.some((filter) => filter.value === wanted) ? wanted : '' })
  const load = useCallback(() => authService.listAdminProjects({ page, perPage: 10, search, status: status || undefined }), [page, search, status])
  const { data, error, isLoading, reload } = useAsync(load)
  const projects = data?.projects ?? []; const pagination = data?.pagination ?? { current_page: page, last_page: 1, total: 0 }
  const options = useMemo(() => ({ agencies: [...new Set(projects.map((item) => item.agency_name).filter(Boolean))], employees: [...new Set(projects.map((item) => item.employee?.name).filter(Boolean))] }), [projects])
  const visible = useMemo(() => projects.filter((item) => {
    const dates = projectDates(item)
    return includes(item.client?.name, client) && (!agency || item.agency_name === agency) && (!employee || item.employee?.name === employee) && (deadline === 'all' || (deadline === 'overdue' && overdue(item)) || (deadline === 'upcoming' && !overdue(item) && OPEN.includes(item.status))) && (!dateFrom || (dates.end && dates.end >= dateFrom)) && (!dateTo || (dates.start && dates.start <= dateTo))
  }).sort((a, b) => { if (sort === 'deadline') return String(projectDates(a).end ?? '').localeCompare(String(projectDates(b).end ?? '')); if (sort === 'progress') return projectProgress(b).percent - projectProgress(a).percent; if (sort === 'hours') return Number(projectLoggedHours(b) ?? 0) - Number(projectLoggedHours(a) ?? 0); return sort === 'oldest' ? Number(a.id) - Number(b.id) : Number(b.id) - Number(a.id) }), [projects, agency, employee, client, deadline, dateFrom, dateTo, sort])
  const metrics = useMemo(() => ({ total: pagination.total, active: projects.filter((item) => item.status === 'in_progress').length, completed: projects.filter((item) => item.status === 'completed').length, overdue: projects.filter(overdue).length }), [projects, pagination.total])
  const localFiltered = Boolean(agency || employee || client || deadline !== 'all' || dateFrom || dateTo); const filtered = Boolean(search || status || localFiltered)
  const submitSearch = (event) => { event.preventDefault(); setSearch(searchInput.trim()); setPage(1) }
  const clearFilters = () => { setSearchInput(''); setSearch(''); setStatus(''); setAgency(''); setEmployee(''); setClient(''); setDeadline('all'); setDateFrom(''); setDateTo(''); setSort('newest'); setPage(1) }
  const statusOptions = STATUS_FILTERS.map((filter) => ({ ...filter, label: filter.value ? `${filter.label} (${projects.filter((item) => item.status === filter.value).length})` : `All (${pagination.total})` }))
  return <section className="page admin-projects">
    <PageHeader eyebrow="Administration / Projects" title="All projects" subtitle="Monitor delivery, workload and deadlines across every agency." action={<div className="apj-header-actions"><Button type="button" variant="secondary" disabled={!visible.length} onClick={() => downloadProjectReport(visible)}>Generate report</Button></div>} />
    <section className="apj-metrics" aria-label="Project overview"><KpiCard title="Total projects" value={metrics.total} subtext="Across all pages" icon="briefcase" /><KpiCard title="In progress" value={metrics.active} subtext="On this page" icon="play" /><KpiCard title="Completed" value={metrics.completed} subtext="On this page" icon="check" tone="green" /><KpiCard title="Overdue" value={metrics.overdue} subtext="Open projects on this page" icon="alert" tone="orange" /></section>
    <div className="apj-controls"><form className="ui-toolbar" onSubmit={submitSearch} role="search"><Input id="admin-project-search" label="Search projects" type="search" value={searchInput} onChange={(event) => setSearchInput(event.target.value)} placeholder="Project, client, employee or agency" /><Button type="submit" variant="secondary" loading={isLoading && Boolean(searchInput)} loadingText="Searching…">Search</Button></form><FilterChips label="Filter by status" options={statusOptions} value={status} disabled={isLoading} onChange={(value) => { setStatus(value); setPage(1) }} />
      <div className="apj-advanced" aria-label="Advanced filters"><Input id="project-client-filter" label="Client" value={client} onChange={(event) => setClient(event.target.value)} placeholder="Any client" /><FilterSelect label="Agency" value={agency} onChange={setAgency} empty="All agencies" options={options.agencies} /><FilterSelect label="Employee" value={employee} onChange={setEmployee} empty="All employees" options={options.employees} /><FilterSelect label="Deadline" value={deadline} onChange={setDeadline} options={[['all', 'Any deadline'], ['upcoming', 'Upcoming'], ['overdue', 'Overdue']]} /><label>From<input type="date" value={dateFrom} onChange={(event) => setDateFrom(event.target.value)} /></label><label>To<input type="date" value={dateTo} onChange={(event) => setDateTo(event.target.value)} /></label><FilterSelect label="Sort by" value={sort} onChange={setSort} options={[['newest', 'Newest'], ['oldest', 'Oldest'], ['deadline', 'Deadline'], ['progress', 'Progress'], ['hours', 'Logged hours']]} />{filtered && <Button type="button" variant="ghost" size="sm" onClick={clearFilters}>Clear filters</Button>}</div>
      <div className="apj-results"><p role="status">{visible.length} of {pagination.total} {pluralize(pagination.total, 'project')}{filtered ? ' match the active filters' : ''}</p><div className="apj-view-switch" role="group" aria-label="Project view"><Button type="button" size="sm" variant={view === 'grid' ? 'primary' : 'secondary'} aria-pressed={view === 'grid'} onClick={(event) => { event.stopPropagation(); setView('grid') }}>Grid</Button><Button type="button" size="sm" variant={view === 'list' ? 'primary' : 'secondary'} aria-pressed={view === 'list'} onClick={(event) => { event.stopPropagation(); setView('list') }}>List</Button></div></div></div>
    <ApiErrorMessage error={error} />{error && <div><Button type="button" variant="secondary" onClick={reload}>Try again</Button></div>}
    {isLoading && !data && <div className="apj-grid" role="status" aria-label="Loading projects">{Array.from({ length: 6 }, (_, index) => <Skeleton key={index} variant="card" className="apj-skeleton" />)}</div>}
    {data && visible.length === 0 && <EmptyState title={filtered ? 'No matching projects' : 'No projects found'} action={filtered ? <Button type="button" variant="secondary" size="sm" onClick={clearFilters}>Clear search and filters</Button> : null}>{filtered ? 'Try a different filter combination.' : 'Projects will appear here when an agency creates them.'}</EmptyState>}
    {visible.length > 0 && (view === 'grid' ? <ul className="apj-grid" aria-label="Projects" aria-busy={isLoading}>{visible.map((project) => <li key={project.id}><AdminProjectCard project={project} /></li>)}</ul> : <ProjectList projects={visible} loading={isLoading} />)}
    <Pagination page={pagination.current_page} lastPage={pagination.last_page} total={pagination.total} noun="project" loading={isLoading} onPrevious={() => setPage((value) => value - 1)} onNext={() => setPage((value) => value + 1)} />
  </section>
}

function FilterSelect({ label, value, onChange, options, empty }) { const items = options.map((item) => Array.isArray(item) ? item : [item, item]); return <label>{label}<select value={value} onChange={(event) => onChange(event.target.value)}>{empty && <option value="">{empty}</option>}{items.map(([key, text]) => <option key={key} value={key}>{text}</option>)}</select></label> }

function ProjectList({ projects, loading }) { return <div className="apj-table-wrap" aria-busy={loading}><table className="apj-table"><thead><tr><th>Project</th><th>Client</th><th>Agency</th><th>Employee</th><th>Status</th><th>Deadline</th><th>Tickets</th><th>Progress</th><th>Logged</th><th>Estimated</th><th><span className="sr-only">Actions</span></th></tr></thead><tbody>{projects.map((project) => { const progress = projectProgress(project); return <tr key={project.id}><th scope="row"><Link to={`/admin/projects/${project.id}`}>{project.title}</Link></th><td>{project.client?.name ?? '—'}</td><td>{project.agency_name ?? '—'}</td><td>{project.employee?.name ?? 'Unassigned'}</td><td><ProjectStatusBadge project={project} /></td><td>{formatDate(project.due_date)}</td><td>{progress.done}/{progress.total}</td><td>{progress.percent}%</td><td>{projectLoggedHours(project) == null ? '—' : formatHours(projectLoggedHours(project))}</td><td>{formatHours(project.estimated_hours)}</td><td><Link className="apj-open-link" to={`/admin/projects/${project.id}`}>Open<span className="sr-only"> {project.title}</span></Link></td></tr> })}</tbody></table></div> }
