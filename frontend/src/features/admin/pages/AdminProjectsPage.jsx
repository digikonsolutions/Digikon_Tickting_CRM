import { useCallback, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, EmptyState, FilterChips, Input, PageHeader, Pagination, Skeleton } from '../../../components/ui'
import { pluralize } from '../../../lib/format'
import { AdminProjectCard } from '../components/AdminProjectCard'
import './adminProjects.css'

const STATUS_FILTERS = [
  { value: '', label: 'All' },
  { value: 'scheduled', label: 'Scheduled' },
  { value: 'in_progress', label: 'In progress' },
  { value: 'completed', label: 'Completed' },
  { value: 'cancelled', label: 'Cancelled' },
]

export function AdminProjectsPage() {
  const [page, setPage] = useState(1)
  const [search, setSearch] = useState('')
  const [searchInput, setSearchInput] = useState('')
  // Links from the dashboard (?status=in_progress) open the list already filtered.
  const [searchParams] = useSearchParams()
  const [status, setStatus] = useState(() => {
    const wanted = searchParams.get('status') ?? ''
    return STATUS_FILTERS.some((filter) => filter.value === wanted) ? wanted : ''
  })
  const load = useCallback(() => authService.listAdminProjects({ page, search, status: status || undefined }), [page, search, status])
  const { data, error, isLoading, reload } = useAsync(load)
  const projects = data?.projects ?? []
  const pagination = data?.pagination ?? { current_page: page, last_page: 1, total: 0 }
  const filtered = Boolean(search || status)

  function submitSearch(event) {
    event.preventDefault()
    setSearch(searchInput.trim())
    setPage(1)
  }

  function clearFilters() {
    setSearchInput('')
    setSearch('')
    setStatus('')
    setPage(1)
  }

  return (
    <section className="page admin-projects">
      <PageHeader eyebrow="Administration" title="All projects" subtitle="Every agency's projects, newest first. Open one to see its tickets and hours." />

      <div className="apj-controls">
        <form className="ui-toolbar" onSubmit={submitSearch} role="search">
          <Input
            id="admin-project-search"
            label="Search projects"
            type="search"
            value={searchInput}
            onChange={(event) => setSearchInput(event.target.value)}
            placeholder="Project, client, employee or agency"
          />
          <Button type="submit" variant="secondary" loading={isLoading && Boolean(searchInput)} loadingText="Searching…">Search</Button>
        </form>
        <FilterChips label="Filter by status" options={STATUS_FILTERS} value={status} disabled={isLoading} onChange={(value) => { setStatus(value); setPage(1) }} />
        {data && <p className="apj-count" role="status">{pagination.total} {pluralize(pagination.total, 'project')}{filtered ? ' found' : ''}</p>}
      </div>

      <ApiErrorMessage error={error} />
      {error && <div><Button type="button" variant="secondary" onClick={reload}>Try again</Button></div>}

      {isLoading && !data && (
        <div className="apj-grid" role="status" aria-label="Loading projects">
          {Array.from({ length: 6 }, (_, index) => <Skeleton key={index} variant="card" className="apj-skeleton" />)}
        </div>
      )}

      {data && projects.length === 0 && (
        <EmptyState
          title={filtered ? 'No matching projects' : 'No projects found'}
          action={filtered ? <Button type="button" variant="secondary" size="sm" onClick={clearFilters}>Clear search and filters</Button> : null}
        >
          {filtered ? 'Try a different status or search.' : 'Projects will appear here when an agency creates them.'}
        </EmptyState>
      )}

      {projects.length > 0 && (
        <ul className="apj-grid" aria-label="Projects" aria-busy={isLoading}>
          {projects.map((project) => <li key={project.id}><AdminProjectCard project={project} /></li>)}
        </ul>
      )}

      <Pagination
        page={pagination.current_page}
        lastPage={pagination.last_page}
        total={pagination.total}
        noun="project"
        loading={isLoading}
        onPrevious={() => setPage((value) => value - 1)}
        onNext={() => setPage((value) => value + 1)}
      />
    </section>
  )
}
