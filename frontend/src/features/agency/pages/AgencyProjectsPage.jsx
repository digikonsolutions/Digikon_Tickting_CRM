import { useCallback, useEffect, useState } from 'react'
import { Link, Navigate, useNavigate, useSearchParams } from 'react-router-dom'
import { useAuth } from '../../../auth/useAuth'
import { authService, getErrorMessage } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Alert, Avatar, Button, DownloadMenu, DropdownMenu, EmptyState, Icon, Meter, PageHeader, Pagination, ProjectCardList, Skeleton, useToast } from '../../../components/ui'
import { formatDate, formatHours, pluralize } from '../../../lib/format'
import { ProjectFormModal } from '../components/ProjectFormModal'
import { ProjectFilterBar } from '../components/ProjectFilterBar'
import { SaveViewButton, useSavedViews } from '../components/SavedViews'
import { ProjectsOverview } from '../components/ProjectsOverview'
import { ProjectDecisions } from '../components/ProjectDecisions'
import { ProjectAutomation } from '../components/ProjectAutomation'
import { AskUpdateDialog } from '../components/AskUpdateDialog'
import { RushRequestModal } from '../../queue/components/RushRequestModal'
import { FILTER_KEYS, FILTER_PARAMS, HEALTH_LABELS, SORTS, VIEWS, apiFilters, clientHealthReason, describeFilters, healthReason, readFilters, viewIsActive, viewPatch } from '../projectFilters'
import '../../reports/components/reportInsights.css'
import '../../admin/pages/adminTickets.css'
import './agencyProjects.css'

const PROJECTS_PER_PAGE = 25
const QUICK_PEOPLE = 5
const P = FILTER_PARAMS

/** Schedule state in one word with a coloured dot, and the reason under it. Delivered and cancelled projects say so instead. */
export function HealthCell({ project, client = false }) {
  const state = project.health?.state ?? (project.status === 'completed' ? 'done' : 'cancelled')
  const label = HEALTH_LABELS[state] ?? (state === 'done' ? 'Delivered' : 'Cancelled')
  return (
    <span className="apr-health">
      <span className={`apr-health-label is-${state}`}><span className={`apr-dot is-${state}`} aria-hidden="true" />{label}</span>
      <small>{client ? clientHealthReason(project.health, project) : healthReason(project.health, project)}</small>
    </span>
  )
}

/** The one thing to do about a project: a pill that does it (or opens the right screen), with the reason under it. */
export function NextActionCell({ project, onApply }) {
  const action = project.next_action
  if (!action) return <span className="apr-muted">—</span>
  return (
    <span className="apr-next">
      {action.kind === 'apply' && (
        <button type="button" className="apr-next-btn" onClick={() => onApply(project, action)}>
          <Icon name="bell" size={14} />{action.label}
        </button>
      )}
      {action.kind === 'link' && (
        <Link className="apr-next-btn" to={action.to}>{action.label}<Icon name="arrow" size={14} /></Link>
      )}
      {action.kind === 'done' && <span className="apr-next-btn is-done"><Icon name="check" size={14} />{action.label}</span>}
      <small>{action.detail}</small>
    </span>
  )
}
function ProjectTable({ projects, actionsFor, showNext, onApply }) {
  return (
    <div className="ui-table-scroll">
      <table className="ui-table apr-table">
        <thead>
          <tr>
            <th scope="col">Project</th>
            <th scope="col">Schedule</th>
            {showNext && <th scope="col">Next action</th>}
            <th scope="col" className="apr-col-assignee">Assignee</th>
            <th scope="col">Progress</th>
            <th scope="col">Due</th>
            <th scope="col" className="apr-col-created">Created</th>
            <th scope="col" className="apr-num apr-col-hours">Hours</th>
            {actionsFor && <th scope="col"><span className="sr-only">Actions</span></th>}
          </tr>
        </thead>
        <tbody>
          {projects.map((project) => {
            const done = project.tickets_done ?? 0
            const total = project.tickets_total ?? 0
            return (
              <tr key={project.id}>
                <td data-label="Project">
                  <Link className="apr-title" to={`/agency/projects/${project.id}`}>{project.title}</Link>
                  {project.services?.length > 0 && <span className="apr-sub">{project.services.map((service) => service.label).join(', ')}</span>}
                </td>
                <td data-label="Schedule"><HealthCell project={project} client={!showNext} /></td>
                {showNext && <td data-label="Next action"><NextActionCell project={project} onApply={onApply} /></td>}
                <td data-label="Assignee" className="apr-col-assignee">
                  {project.employee ? <span className="apr-person"><Avatar name={project.employee.name} size="sm" />{project.employee.name}</span> : <span className="apr-muted">Unassigned</span>}
                </td>
                <td data-label="Progress">
                  {total > 0 ? (
                    <span className="apr-progress">
                      <Meter value={done} max={total} label={`${done} of ${total} tickets done`} />
                      <small>{done}/{total}</small>
                    </span>
                  ) : <span className="apr-muted">No tickets</span>}
                </td>
                <td data-label="Due">{project.due_date ? formatDate(project.due_date) : <span className="apr-muted">—</span>}</td>
                <td data-label="Created" className="apr-col-created">
                  <span className="apr-created">
                    <span>{project.created_at ? formatDate(project.created_at.slice(0, 10)) : '—'}</span>
                    {project.client?.name && <small>by {project.client.name}{project.client.role === 'agency_owner' ? ' (owner)' : ''}</small>}
                  </span>
                </td>
                <td data-label="Hours" className="apr-num apr-col-hours">
                  {formatHours(Number(project.planned_hours ?? 0))}
                  {project.estimated_hours ? <small className="apr-muted"> / {formatHours(Number(project.estimated_hours))}</small> : null}
                </td>
                {actionsFor && <td className="apr-actions">{actionsFor(project)}</td>}
              </tr>
            )
          })}
        </tbody>
      </table>
    </div>
  )
}

// The owner's (and a client's) project list. Owners get the delivery overview on top; everyone gets views, filters
// that cover every page, a download of what is on screen, and a table or card layout.
export function AgencyProjectsPage({ viewAs }) {
  const { user } = useAuth()
  const isClient = (viewAs ?? user.role) === 'agency_client'
  const isOwner = !isClient && user.role === 'agency_owner'
  const canManageProjects = ['agency_owner', 'agency_client'].includes(user.role)
  const { showToast } = useToast()
  const [params, setParams] = useSearchParams()
  const filters = readFilters(params)
  const page = Math.max(1, Number(params.get('page')) || 1)
  const [searchInput, setSearchInput] = useState(filters.search)
  const [layout, setLayout] = useState(() => (typeof localStorage !== 'undefined' && localStorage.getItem('agencyProjectsView')) || 'table')
  const [barOpen, setBarOpen] = useState(null)
  const [savedViews, setSavedViews] = useSavedViews('agencyProjectViews', user.id)
  const navigate = useNavigate()
  const [form, setForm] = useState({ open: false, project: null })
  const [opening, setOpening] = useState(false)
  const [openError, setOpenError] = useState(null)
  const [rush, setRush] = useState(null)

  const update = useCallback((changes) => {
    setParams((current) => {
      const next = new URLSearchParams(current)
      Object.entries(changes).forEach(([key, value]) => (value ? next.set(key, value) : next.delete(key)))
      if (!('page' in changes)) next.delete('page')
      return next
    }, { replace: true })
  }, [setParams])

  useEffect(() => {
    if (searchInput === filters.search) return undefined
    const timer = window.setTimeout(() => update({ [P.search]: searchInput.trim() }), 300)
    return () => window.clearTimeout(timer)
  }, [searchInput, filters.search, update])

  function chooseLayout(next) {
    setLayout(next)
    try { localStorage.setItem('agencyProjectsView', next) } catch { /* private mode */ }
  }

  const api = apiFilters(filters, { isOwner, isClient })
  const apiKey = JSON.stringify(api)
  const loadAssignments = useCallback(() => authService.listMyAssignments(), [])
  const loadProjects = useCallback(
    () => authService.listAgencyProjects({ page, perPage: PROJECTS_PER_PAGE, ...JSON.parse(apiKey) }),
    [page, apiKey],
  )
  const assignmentsState = useAsync(loadAssignments)
  const projectsState = useAsync(loadProjects)
  const loadFeed = useCallback(() => (isOwner ? authService.getProjectActionFeed() : Promise.resolve(null)), [isOwner])
  const feedState = useAsync(loadFeed)
  const error = assignmentsState.error ?? projectsState.error
  const projects = projectsState.data?.projects ?? []
  const pagination = projectsState.data?.pagination ?? { current_page: page, last_page: 1, total: 0 }
  const summary = projectsState.data?.summary
  const options = projectsState.data?.filter_options ?? { clients: [], employees: [] }
  const assignments = assignmentsState.data?.assignments ?? []
  const loading = projectsState.isLoading && !projectsState.data
  const names = {
    client: options.clients.find((item) => String(item.id) === filters.client)?.name,
    employee: options.employees.find((item) => String(item.id) === filters.employee)?.name,
  }
  const described = describeFilters(filters, names)
  const hasFilters = described.length > 0
  const currentQuery = FILTER_KEYS.filter((key) => params.get(key)).map((key) => `${key}=${encodeURIComponent(params.get(key))}`).join('&')
  const people = options.employees.filter((item) => item.open > 0).slice(0, QUICK_PEOPLE)
  const morePeople = Math.max(0, options.employees.length - people.length)

  function clearFilters() {
    setSearchInput('')
    setParams((current) => {
      const next = new URLSearchParams(current)
      ;[...FILTER_KEYS, 'page'].forEach((key) => next.delete(key))
      return next
    }, { replace: true })
  }

  function openSaved(view) {
    setSearchInput(new URLSearchParams(view.query).get(P.search) ?? '')
    setParams(() => new URLSearchParams(view.query), { replace: true })
  }

  function saveView(name) {
    setSavedViews([...savedViews.filter((view) => view.name !== name), { name, query: currentQuery }].slice(-8))
    showToast(`Saved “${name}”. It is in the views row.`, 'success')
  }

  // "Ask for an update" opens the note for the owner to read and change first; nothing is sent until they press Send.
  const [asking, setAsking] = useState(null)
  function applyAction(project, action) {
    setAsking({ projectId: project.id, title: project.title ?? projects.find((candidate) => candidate.id === project.id)?.title, action })
  }
  function noteSent(result) {
    setAsking(null)
    showToast(result.applied ? `Note sent to ${result.to}. Open Recent activity to read it.` : 'Already asked today.', 'success')
    projectsState.reload()
    feedState.reload()
  }
  async function undoAction(item) {
    try {
      await authService.undoProjectAction(item.id)
      showToast('Taken back.', 'success')
      projectsState.reload()
      feedState.reload()
    } catch (reason) {
      showToast(getErrorMessage(reason), 'error')
    }
  }

  async function openEdit(summaryRow) {
    setOpening(true)
    setOpenError(null)
    try {
      const { project } = await authService.getAgencyProject(summaryRow.id)
      setForm({ open: true, project })
    } catch (reason) {
      setOpenError(reason)
    } finally {
      setOpening(false)
    }
  }

  function closeForm() {
    setForm({ open: false, project: null })
    update({ new: '', page: params.get('page') ?? '' })
  }

  function saved(project, { created, uploadNotice }) {
    closeForm()
    if (uploadNotice) showToast(`Project created, but the files were not uploaded: ${uploadNotice} Add them from the project page.`, 'error')
    else showToast(created ? 'Project created and work hours scheduled.' : 'Project updated.')
    if (created && page !== 1) update({ page: '' })
    else projectsState.reload()
  }

  // Old links ("?new=1") open the full new-project page.
  if (params.get('new') === '1') return <Navigate to="/agency/projects/new" replace />

  const actionsFor = canManageProjects ? (project) => (
    <>
      <Link className="ui-button ui-button-ghost ui-button-sm" to={`/agency/projects/${project.id}/report`} aria-label={`Report for ${project.title}`}>Report</Link>
      {['scheduled', 'in_progress'].includes(project.status) && (
        <Button type="button" variant="secondary" size="sm" disabled={opening} onClick={() => openEdit(project)}>Edit project</Button>
      )}
      {project.status !== 'cancelled' && project.assignment_status === 'active' && (
        <Link className="ui-button ui-button-primary ui-button-sm" to={`/agency/projects/${project.id}?newTicket=1`}>Add ticket</Link>
      )}
    </>
  ) : undefined
  // The table keeps each row narrow: one "⋮" menu instead of a row of buttons.
  const menuFor = canManageProjects ? (project) => (
    <DropdownMenu
      label={`Actions for ${project.title}`}
      items={[
        ...(project.status !== 'cancelled' && project.assignment_status === 'active' ? [{ label: 'Add ticket', to: `/agency/projects/${project.id}?newTicket=1` }] : []),
        { label: 'Project report', to: `/agency/projects/${project.id}/report` },
        ...(['scheduled', 'in_progress'].includes(project.status) ? [{ label: 'Edit project', onClick: () => openEdit(project), disabled: opening }] : []),
      ]}
    />
  ) : undefined

  const download = (
    <DownloadMenu
      disabled={!projectsState.data || pagination.total === 0}
      onPdf={() => window.open(`/agency/projects/print${currentQuery ? `?${currentQuery}` : ''}`, '_blank', 'noopener')}
      onCsv={() => authService.downloadAgencyProjects(api)}
      pdfHint={hasFilters ? 'The projects on screen, branded, ready to print' : 'Every project, branded, ready to print'}
    />
  )

  return (
    <section className="page agency-projects-page apr-page">
      <PageHeader
        eyebrow="Delivery"
        title="Projects"
        subtitle={isClient ? 'Everything your agency is working on, and how each project is doing.' : 'Every client project in one place: how each is doing, what is due, and what needs you.'}
        action={(
          <div className="ui-header-actions">
            {download}
            <Button type="button" onClick={() => navigate('/agency/projects/new')}><Icon name="plus" size={16} /> New project</Button>
          </div>
        )}
      />
      <ApiErrorMessage error={openError} />

      {isOwner && <ProjectsOverview summary={summary} filters={filters} onFilter={update} />}
      {isOwner && <ProjectAutomation />}
      {isOwner && asking && <AskUpdateDialog target={asking} onClose={() => setAsking(null)} onSent={noteSent} />}
      {isOwner && <ProjectDecisions feed={feedState.data} onApply={applyAction} onUndo={undoAction} />}

      <section className="atk-table-card apr-board" aria-label="Projects">
        {/* Views: the cuts an owner reaches for most, then the ones they saved. */}
        <div className="apr-viewbar">
          <div className="atk-tabs" role="tablist" aria-label="Views">
            {VIEWS.map((view) => {
              const active = viewIsActive(view, filters) && !savedViews.some((saved) => saved.query === currentQuery && currentQuery)
              const count = view.count?.(summary)
              return (
                <button key={view.id} type="button" role="tab" aria-selected={active} className={`atk-tab${active ? ' is-active' : ''}${view.id === 'attention' && count ? ' is-alert' : ''}`} onClick={() => update(viewPatch(view))}>
                  {view.label}
                  {count !== undefined && count !== null && <span className="atk-tab-count">{count}</span>}
                </button>
              )
            })}
            {savedViews.map((view) => {
              const active = view.query === currentQuery
              return (
                <span key={view.name} className={`apr-saved${active ? ' is-active' : ''}`}>
                  <button type="button" role="tab" aria-selected={active} className={`atk-tab${active ? ' is-active' : ''}`} onClick={() => openSaved(view)}>{view.name}</button>
                  <button type="button" className="apr-saved-x" aria-label={`Delete the view ${view.name}`} onClick={() => setSavedViews(savedViews.filter((item) => item.name !== view.name))}><Icon name="close" size={10} /></button>
                </span>
              )
            })}
          </div>
          <SaveViewButton disabled={!currentQuery} onSave={saveView} />
        </div>

        {/* Filters as pills with "+ Add filter"; search, sort and layout on the right. */}
        <div className="atk-filter-top">
          <ProjectFilterBar filters={filters} options={options} isOwner={isOwner} onChange={update} onClear={clearFilters} open={barOpen} onOpen={setBarOpen} />
          <div className="atk-filter-right">
            <label className="atk-search" role="search">
              <Icon name="search" size={15} />
              <input type="search" aria-label="Search projects" placeholder="Project, client or person" value={searchInput} onChange={(event) => setSearchInput(event.target.value)} />
            </label>
            <label className="atk-sort">
              <span>Sort</span>
              <select aria-label="Sort by" value={filters.sort} onChange={(event) => update({ [P.sort]: event.target.value === 'newest' ? '' : event.target.value })}>
                {SORTS.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
              </select>
            </label>
            <span role="group" aria-label="Layout" className="apr-layout">
              <button type="button" className={`apr-layout-btn${layout === 'table' ? ' is-active' : ''}`} aria-pressed={layout === 'table'} onClick={() => chooseLayout('table')}>Table</button>
              <button type="button" className={`apr-layout-btn${layout === 'cards' ? ' is-active' : ''}`} aria-pressed={layout === 'cards'} onClick={() => chooseLayout('cards')}>Cards</button>
            </span>
          </div>
        </div>

        {/* Quick filters: one tap for a health or one of the busiest people. */}
        {summary && (
          <div className="atk-quick" aria-label="Quick filters">
            <div className="atk-quick-row">
              <span className="atk-quick-label">Schedule</span>
              <ul className="atk-quick-group" aria-label="By schedule">
                {['on_track', 'at_risk', 'late'].map((state) => {
                  const active = filters.health === state
                  const count = summary[state] ?? 0
                  return (
                    <li key={state}>
                      <button type="button" className={`atk-chip${active ? ' is-active' : ''}`} aria-pressed={active} disabled={!count && !active} onClick={() => update({ [P.health]: active ? '' : state })}>
                        <span className={`apr-dot is-${state}`} aria-hidden="true" />
                        {HEALTH_LABELS[state]}
                        <strong>{count}</strong>
                      </button>
                    </li>
                  )
                })}
              </ul>
            </div>
            {people.length > 0 && (
              <div className="atk-quick-row">
                <span className="atk-quick-label">People</span>
                <ul className="atk-quick-group" aria-label="Busiest people">
                  {people.map((person) => {
                    const active = filters.employee === String(person.id)
                    return (
                      <li key={person.id}>
                        <button type="button" className={`atk-chip${active ? ' is-active' : ''}`} aria-pressed={active} title={`${person.open} active ${pluralize(person.open, 'project')}`} onClick={() => update({ [P.employee]: active ? '' : String(person.id) })}>
                          <Avatar name={person.name} size="sm" />
                          {person.name}
                          <strong>{person.open}</strong>
                        </button>
                      </li>
                    )
                  })}
                  {morePeople > 0 && <li><button type="button" className="atk-chip atk-chip-more" onClick={() => setBarOpen({ anchor: 'add', field: 'assignee' })}>+ {morePeople} more</button></li>}
                </ul>
              </div>
            )}
            {isClient && (
              <div className="atk-quick-row">
                <span className="atk-quick-label">Whose</span>
                <ul className="atk-quick-group" aria-label="Whose projects">
                  {[['', 'All agency projects'], ['1', 'Created by me']].map(([value, label]) => (
                    <li key={label}>
                      <button type="button" className={`atk-chip${filters.mine === value ? ' is-active' : ''}`} aria-pressed={filters.mine === value} onClick={() => update({ [P.mine]: value })}>{label}</button>
                    </li>
                  ))}
                </ul>
              </div>
            )}
          </div>
        )}

        <div className="apr-results">
          <p role="status">
            <strong>{loading ? 'Loading projects…' : `${pagination.total} ${pluralize(pagination.total, 'project')}`}</strong>
            {!loading && hasFilters && <span className="apr-results-what">{described.join(' · ')}</span>}
          </p>
          {hasFilters && <button type="button" className="tfb-clear" onClick={clearFilters}>Clear all filters</button>}
        </div>

        {error ? (
          <div role="alert" className="apr-state">
            <ApiErrorMessage error={error} />
            <Button type="button" variant="secondary" onClick={() => { assignmentsState.reload(); projectsState.reload() }}>Try again</Button>
          </div>
        ) : loading ? (
          <div className="apr-state"><Skeleton /><Skeleton /></div>
        ) : projects.length === 0 ? (
          <EmptyState
            title={hasFilters ? 'No projects match these filters' : 'No projects yet'}
            action={hasFilters ? <Button type="button" variant="secondary" size="sm" onClick={clearFilters}>Clear all filters</Button> : <Button type="button" size="sm" onClick={() => navigate('/agency/projects/new')}>Create your first project</Button>}
          >
            {hasFilters ? 'Try another view, schedule or due date.' : 'Create a project to start assigning work to your team.'}
          </EmptyState>
        ) : layout === 'table' ? (
          <ProjectTable projects={projects} actionsFor={menuFor} showNext={isOwner} onApply={applyAction} />
        ) : (
          <ProjectCardList
            projects={projects}
            routeFor={(project) => `/agency/projects/${project.id}`}
            actionsFor={actionsFor}
            showClient
            showCreator
            emptyTitle="No projects"
            emptyText=""
          />
        )}
        {!error && projects.length > 0 && (
          <Pagination page={pagination.current_page} lastPage={pagination.last_page} total={pagination.total} noun="project" loading={projectsState.isLoading} onPrevious={() => update({ page: String(page - 1) })} onNext={() => update({ page: String(page + 1) })} />
        )}
      </section>

      {!assignmentsState.isLoading && assignments.length === 0 && !error && (
        <Alert variant="info">You have no employee on your agency yet, so projects cannot be created. <Link to="/agency/employees">Go to Employees</Link>.</Alert>
      )}
      {form.open && (
        <ProjectFormModal project={form.project} assignments={assignments} assignmentsLoading={assignmentsState.isLoading} onClose={closeForm} onSaved={saved} onRequestUrgent={(values) => { closeForm(); setRush(values) }} />
      )}
      {rush && (
        <RushRequestModal assignments={assignments} defaultAssignmentId={rush.assignmentId} defaults={rush.defaults} onClose={() => setRush(null)} onSubmitted={() => { setRush(null); showToast('Request sent. You will get a quote before anything is charged.') }} />
      )}
    </section>
  )
}
