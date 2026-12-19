import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom'
import { useAuth } from '../../../auth/useAuth'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Alert, Button, Card, DropdownMenu, FormActions, Icon, Modal, PageHeader, ProjectStatusBadge, Tabs, useToast } from '../../../components/ui'
import { formatDate, projectHoursTotal } from '../../../lib/format'
import { getAgencyLabels } from '../../../lib/labels'
import { can } from '../../../lib/permissions'
import { ProjectBriefView, ProjectFiles, readProjectBrief } from '../../briefs'
import { ActivityTimeline } from '../../activity'
import { TimelineChip, TimelinePanel } from '../../timeline'
import { ProjectServicesView } from '../components/projectCreate/ProjectServicesView'
import { BriefForm } from '../../workorder/BriefForm'
import { GhlBriefView } from '../../workorder/BriefView'
import { useProjectBrief } from '../../workorder/useProjectBrief'
import { AssignTicketModal } from '../components/AssignTicketModal'
import { TicketForm } from '../components/TicketForm'
import { ProjectHoursPanel } from '../components/ProjectHoursPanel'
import { EmployeeProfileDrawer } from '../components/EmployeeProfileDrawer'
import { ProjectDetailSkeleton } from '../components/projectDetail/ProjectDetailSkeleton'
import { ProjectSummaryStrip } from '../components/projectDetail/ProjectSummaryStrip'
import { ProjectTicketsPanel } from '../components/projectDetail/ProjectTicketsPanel'
import { ProjectSidebar } from '../components/projectDetail/ProjectSidebar'
import { ProjectEditModal } from '../components/projectDetail/ProjectEditModal'
import '../components/projectDetail/projectDetail.css'

const TAB_IDS = ['tickets', 'brief', 'timeline']

function hasProjectBrief(brief) {
  if (!brief) return false
  if (brief.has_access_details) return true
  return Object.entries(brief).some(
    ([key, value]) => key !== 'has_access_details' && (Array.isArray(value) ? value.length > 0 : Boolean(value)),
  )
}

export function ProjectDetailPage() {
  const { id } = useParams()
  const { user } = useAuth()
  const navigate = useNavigate()
  const { showToast } = useToast()
  const labels = getAgencyLabels(user.role)
  const [searchParams, setSearchParams] = useSearchParams()

  const [editor, setEditor] = useState(null)
  const [projectEditor, setProjectEditor] = useState(null)
  const [confirmCancel, setConfirmCancel] = useState(false)
  const [profileId, setProfileId] = useState(null)
  const [mutationError, setMutationError] = useState(null)
  const [isSaving, setIsSaving] = useState(false)
  const [briefEditor, setBriefEditor] = useState(false)
  const [briefError, setBriefError] = useState(null)
  const [assigning, setAssigning] = useState(null)
  const [ticketFilter, setTicketFilter] = useState('all')
  const brief = useProjectBrief(null)

  const requestedTab = searchParams.get('tab')
  const activeTab = TAB_IDS.includes(requestedTab) ? requestedTab : 'tickets'

  const setActiveTab = useCallback((nextTab) => {
    setSearchParams((prev) => {
      const next = new URLSearchParams(prev)
      if (nextTab === 'tickets') next.delete('tab')
      else next.set('tab', nextTab)
      return next
    }, { replace: true })
  }, [setSearchParams])

  const loadData = useCallback(async () => {
    const [projectResponse, ticketResponse] = await Promise.all([
      authService.getAgencyProject(id),
      authService.listProjectTickets(id),
    ])
    return {
      project: projectResponse.project,
      tickets: ticketResponse.tickets,
    }
  }, [id])

  const { data, error, isLoading, reload } = useAsync(loadData)
  const project = data?.project
  const tickets = useMemo(() => [...(data?.tickets ?? [])].sort((a, b) => a.position - b.position), [data?.tickets])

  const canManage = project?.assignment_status === 'active'
  const isOpen = ['scheduled', 'in_progress'].includes(project?.status)
  const canEdit = canManage && isOpen
  const canAddTicket = canManage && ['scheduled', 'in_progress', 'completed'].includes(project?.status)
  const isOwner = user.role === 'agency_owner'
  const canEditProject = isOwner || user.role === 'agency_client'
  const canSchedule = can(user, 'schedule.set')
  const scheduleState = project?.schedule_state ?? 'confirmed'
  const planned = scheduleState !== 'awaiting'

  const projectTicketHours = tickets
    .filter((ticket) => ticket.status !== 'cancelled')
    .reduce((sum, ticket) => sum + Number(ticket.estimated_hours), 0)
  const hoursTotal = projectHoursTotal(project)
  const expectedDelivery = tickets
    .filter((ticket) => !['done', 'cancelled'].includes(ticket.status) && ticket.due_date)
    .map((ticket) => ticket.due_date)
    .sort()
    .pop()

  async function mutate(action) {
    setMutationError(null)
    setIsSaving(true)
    try {
      const result = await action()
      const moved = result?.rescheduled?.length ?? 0
      if (moved > 0) showToast(`${moved} ticket${moved === 1 ? ' was' : 's were'} rescheduled.`)
      setEditor(null)
      setConfirmCancel(false)
      await reload()
    } catch (reason) {
      setMutationError(reason)
    } finally {
      setIsSaving(false)
    }
  }

  async function ticketSaved(result, { created, uploadNotice } = {}) {
    const moved = result?.rescheduled?.length ?? 0
    if (moved > 0) showToast(`${moved} ticket${moved === 1 ? ' was' : 's were'} rescheduled.`)
    if (uploadNotice) showToast(`Ticket created, but the files were not uploaded: ${uploadNotice}`, 'error')
    if (created) showToast('Ticket created.')
    setEditor(null)
    await reload()
  }

  async function duplicateTicket(ticket) {
    await mutate(async () => {
      const result = await authService.duplicateTicket(id, ticket.id)
      showToast('Ticket duplicated.')
      return result
    })
  }

  function openBriefEditor() {
    brief.reset(project.ghl_brief)
    setBriefError(null)
    setBriefEditor(true)
  }

  async function saveBrief(event) {
    event.preventDefault()
    setIsSaving(true)
    setBriefError(null)
    try {
      await authService.updateProjectBrief(id, brief.payload({ replaceAll: true }))
      setBriefEditor(false)
      showToast('Brief saved.')
      await reload()
    } catch (reason) {
      setBriefError(reason)
    } finally {
      setIsSaving(false)
    }
  }

  const wanted = searchParams.get('edit') ? 'edit' : searchParams.get('newTicket') ? 'ticket' : null
  useEffect(() => {
    if (!wanted || !project) return
    setSearchParams((prev) => {
      const next = new URLSearchParams(prev)
      next.delete('edit')
      next.delete('newTicket')
      return next
    }, { replace: true })
    if (wanted === 'edit' && canEditProject) openProjectEditor()
    if (wanted === 'ticket' && canAddTicket) {
      setMutationError(null)
      setEditor({ ticket: null })
    }
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [wanted, project?.id])

  async function openProjectEditor() {
    setMutationError(null)
    setProjectEditor({ assignments: [] })
    if (isOpen) {
      try {
        const { assignments } = await authService.listMyAssignments()
        setProjectEditor({ assignments })
      } catch {
        // The employee select then only offers the current one.
      }
    }
  }

  async function saveProject(event) {
    event.preventDefault()
    const formData = new FormData(event.currentTarget)
    const payload = {
      title: String(formData.get('title')).trim(),
      description: String(formData.get('description')).trim(),
      ...readProjectBrief(formData),
    }
    if (isOpen) {
      const rawHours = String(formData.get('estimated_hours') ?? '').trim()
      if (rawHours !== '' && Number(rawHours) !== Number(project.estimated_hours)) payload.estimated_hours = Number(rawHours)
      if (canSchedule) {
        if (String(formData.get('start_date')) !== project.start_date) payload.start_date = String(formData.get('start_date'))
        if (String(formData.get('due_date')) !== project.due_date) payload.due_date = String(formData.get('due_date'))
      }
      const assignment = Number(formData.get('assignment_id'))
      if (!planned && assignment && assignment !== project.assignment_id) payload.assignment_id = assignment
    }
    setMutationError(null)
    setIsSaving(true)
    try {
      await authService.updateAgencyProject(id, payload)
      setProjectEditor(null)
      showToast('Project updated.')
      await reload()
    } catch (reason) {
      setMutationError(reason)
    } finally {
      setIsSaving(false)
    }
  }

  async function moveTicket(ticket, direction) {
    const index = tickets.findIndex((item) => item.id === ticket.id)
    const target = index + direction
    if (target < 0 || target >= tickets.length) return
    const reordered = [...tickets]
    ;[reordered[index], reordered[target]] = [reordered[target], reordered[index]]
    await mutate(() => authService.reorderProjectTickets(id, reordered.map((item) => item.id)))
  }

  async function cancelProject() {
    await mutate(async () => {
      await authService.cancelAgencyProject(id)
      navigate('/agency/projects', { replace: true })
    })
  }

  if (isLoading && !data) {
    return (
      <section className="page pd-page">
        <PageHeader className="pd-header" eyebrow="Project" title="Loading project…" />
        <ProjectDetailSkeleton />
      </section>
    )
  }

  if (error || !project) {
    return (
      <section className="page pd-page">
        <PageHeader className="pd-header" eyebrow="Agency workspace" title="Project details" />
        <ApiErrorMessage error={error} />
        <div>
          <Link className="ui-button ui-button-secondary ui-button-sm" to="/agency/projects">Back to projects</Link>
        </div>
      </section>
    )
  }

  const showBriefCard = hasProjectBrief(project.brief)
  const showGhlCard = project.ghl_work !== false && (project.ghl_brief || canEdit)
  const showPlainGhlCard = project.ghl_work === false && project.ghl_brief
  const briefItemCount = (project.services?.length ?? 0) + (showBriefCard ? 1 : 0) + (project.ghl_brief ? 1 : 0)

  const tabs = [
    { id: 'tickets', label: 'Tickets', count: tickets.length },
    { id: 'brief', label: 'Brief & scope', ...(briefItemCount > 0 ? { count: briefItemCount } : {}) },
    { id: 'timeline', label: 'Hours & timeline' },
  ]

  const headerMenuItems = [
    { label: 'Project report', to: `/agency/projects/${project.id}/report` },
    { label: 'All projects', to: '/agency/projects' },
    ...(canEdit && isOpen
      ? [{ label: 'Cancel project', danger: true, separator: true, onClick: () => setConfirmCancel(true) }]
      : []),
  ]

  return (
    <section className="page pd-page project-detail-page">
      <PageHeader
        className="pd-header"
        eyebrow={<Link className="pd-crumb" to="/agency/projects"><Icon name="arrow" size={13} /> Projects</Link>}
        title={project.title}
        subtitle={`${project.employee?.name ?? 'Employee'} · ${project.due_date ? `due ${formatDate(project.due_date)}` : 'no target date'}`}
        action={(
          <div className="pd-header-actions">
            {canAddTicket && (
              <Button type="button" size="sm" onClick={() => { setMutationError(null); setEditor({ ticket: null }) }}>
                <Icon name="plus" size={15} /> {project.status === 'completed' ? 'Create ticket' : 'Add ticket'}
              </Button>
            )}
            {canEditProject && (
              <Button type="button" size="sm" variant="secondary" onClick={openProjectEditor}>
                Edit project
              </Button>
            )}
            <DropdownMenu label="More project actions" triggerLabel="More" triggerVariant="secondary" items={headerMenuItems} />
          </div>
        )}
      />

      <div className="pd-header-meta">
        <ProjectStatusBadge project={project} />
        {isOpen && scheduleState !== 'awaiting' && <TimelineChip status={project.timeline_status} />}
      </div>

      <ApiErrorMessage error={mutationError} />

      {project.timeline_status === 'changes_requested' && (
        <Alert variant="warning" title="Schedule changes requested">
          <div className="pd-attention-banner">
            <span>Your project manager asked for changes before confirming the schedule.</span>
            <Button type="button" size="sm" variant="secondary" onClick={() => setActiveTab('timeline')}>
              Review & reply
            </Button>
          </div>
        </Alert>
      )}

      <ProjectSummaryStrip
        project={project}
        tickets={tickets}
        role={user.role}
        scheduleState={scheduleState}
        hoursTotal={hoursTotal}
        projectTicketHours={projectTicketHours}
        expectedDelivery={expectedDelivery}
        onSelectWaiting={() => { setActiveTab('tickets'); setTicketFilter('waiting') }}
        onOpenTimeline={() => setActiveTab('timeline')}
      />

      <div className="pd-layout">
        <div className="pd-main">
          <div className="pd-tabs-wrap">
            <Tabs tabs={tabs} activeTab={activeTab} onChange={setActiveTab} label="Project sections" />

            {activeTab === 'tickets' && (
              <div className="pd-tab-panel" role="tabpanel" aria-label="Tickets">
                <ProjectTicketsPanel
                  project={project}
                  tickets={tickets}
                  user={user}
                  labels={labels}
                  filter={ticketFilter}
                  onFilterChange={setTicketFilter}
                  canEdit={canEdit}
                  canAddTicket={canAddTicket}
                  isOwner={isOwner}
                  isSaving={isSaving}
                  onAddTicket={() => { setMutationError(null); setEditor({ ticket: null }) }}
                  onEditTicket={(ticket) => setEditor({ ticket })}
                  onMoveTicket={moveTicket}
                  onDuplicateTicket={duplicateTicket}
                  onAssignTicket={setAssigning}
                  onCancelTicket={(ticket) => mutate(() => authService.cancelTicket(ticket.id))}
                />
              </div>
            )}

            {activeTab === 'brief' && (
              <div className="pd-tab-panel" role="tabpanel" aria-label="Brief and scope">
                {showBriefCard && (
                  <Card title="Project brief">
                    <ProjectBriefView brief={project.brief} />
                  </Card>
                )}
                <ProjectServicesView services={project.services} />
                {showGhlCard && (
                  <Card
                    title="GoHighLevel brief"
                    description="Give this once; every ticket starts from it."
                    header={(
                      <div className="project-tickets-header">
                        <div>
                          <h2>GoHighLevel brief</h2>
                          <p>Give this once; every ticket starts from it.</p>
                        </div>
                        {canEdit && (
                          <Button type="button" variant="secondary" size="sm" onClick={openBriefEditor}>
                            {project.ghl_brief ? 'Edit brief' : 'Add brief'}
                          </Button>
                        )}
                      </div>
                    )}
                  >
                    {project.ghl_brief ? <GhlBriefView brief={project.ghl_brief} /> : <p className="ui-field-help">No brief yet.</p>}
                  </Card>
                )}
                {showPlainGhlCard && (
                  <Card title="Project brief">
                    <GhlBriefView brief={project.ghl_brief} />
                  </Card>
                )}
                <ProjectFiles projectId={project.id} />
                {!showBriefCard && !project.services?.length && !showGhlCard && !showPlainGhlCard && (
                  <Card title="Brief & scope">
                    <p className="ui-field-help">No brief or services added to this project yet.</p>
                  </Card>
                )}
              </div>
            )}

            {activeTab === 'timeline' && (
              <div className="pd-tab-panel" role="tabpanel" aria-label="Hours and timeline">
                <ProjectHoursPanel hours={project.hours} />
                <TimelinePanel projectId={project.id} onChanged={reload} />
                {isOwner && project.employee && <ActivityTimeline projectId={project.id} title="Employee timeline" />}
              </div>
            )}
          </div>
        </div>

        <ProjectSidebar
          project={project}
          isOwner={isOwner}
          scheduleState={scheduleState}
          hoursTotal={hoursTotal}
          projectTicketHours={projectTicketHours}
          expectedDelivery={expectedDelivery}
          onOpenProfile={setProfileId}
          onOpenHoursTab={() => setActiveTab('timeline')}
        />
      </div>

      <EmployeeProfileDrawer employeeId={profileId} onClose={() => setProfileId(null)} />
      {editor && (
        <TicketForm
          key={editor.ticket?.id ?? 'new'}
          project={project}
          tickets={tickets}
          ticket={editor.ticket}
          onClose={() => setEditor(null)}
          onSaved={ticketSaved}
        />
      )}
      {assigning && (
        <AssignTicketModal
          ticket={assigning}
          currentProjectId={project.id}
          onClose={() => setAssigning(null)}
          onAssigned={async (employeeName) => {
            setAssigning(null)
            showToast(`${assigning.key} was given to ${employeeName}. Our team will review the new dates.`)
            await reload()
          }}
        />
      )}
      <Modal
        open={briefEditor}
        onClose={() => !isSaving && setBriefEditor(false)}
        title="GoHighLevel brief"
        footer={null}
        className="client-modal"
      >
        {briefEditor && (
          <form className="ui-form" onSubmit={saveBrief} noValidate>
            <BriefForm brief={brief} errors={briefError?.errors} />
            {briefError && !briefError.errors && <ApiErrorMessage error={briefError} />}
            <FormActions submitLabel="Save brief" loadingLabel="Saving…" loading={isSaving} onCancel={() => setBriefEditor(false)} />
          </form>
        )}
      </Modal>
      <ProjectEditModal
        project={project}
        projectEditor={projectEditor}
        isOpen={isOpen}
        planned={planned}
        canSchedule={canSchedule}
        isSaving={isSaving}
        mutationError={mutationError}
        onClose={() => setProjectEditor(null)}
        onSubmit={saveProject}
      />
      <Modal
        open={confirmCancel}
        onClose={() => !isSaving && setConfirmCancel(false)}
        title="Cancel project?"
        footer={(
          <>
            <Button type="button" variant="secondary" disabled={isSaving} onClick={() => setConfirmCancel(false)}>Keep project</Button>
            <Button type="button" variant="danger" loading={isSaving} loadingText="Cancelling…" onClick={cancelProject}>Cancel project</Button>
          </>
        )}
      >
        <p>This will cancel the project and its tickets and release future scheduled hours.</p>
      </Modal>
    </section>
  )
}
