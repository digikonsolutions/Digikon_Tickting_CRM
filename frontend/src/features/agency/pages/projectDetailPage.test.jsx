import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { authService } from '../../../auth/authService'
import { ProjectDetailPage } from './ProjectDetailPage'

const who = { current: { id: 1, role: 'agency_owner', name: 'Olive Owner' } }
const showToast = vi.fn()

vi.mock('../../../auth/useAuth', () => ({ useAuth: () => ({ user: who.current }) }))
vi.mock('../../../components/ui/useToast', () => ({ useToast: () => ({ showToast }) }))
vi.mock('../../../auth/authService', () => ({
  authService: {
    getAgencyProject: vi.fn(),
    listProjectTickets: vi.fn(),
    listMyAssignments: vi.fn(),
    listProjectAttachments: vi.fn(),
    getTimeline: vi.fn(),
    getProjectActivity: vi.fn(),
    getServiceCatalog: vi.fn(),
    getProjectUpdateStatus: vi.fn(),
    cancelTicket: vi.fn(),
    duplicateTicket: vi.fn(),
    reorderProjectTickets: vi.fn(),
  },
  getErrorMessage: (error) => error?.message ?? 'Something went wrong',
}))

const baseProject = {
  id: 7,
  title: 'Website rebuild',
  description: 'Full marketing site refresh and funnel setup.',
  status: 'in_progress',
  schedule_state: 'confirmed',
  timeline_status: 'confirmed',
  start_date: '2026-12-10',
  due_date: '2026-12-24',
  estimated_hours: 20,
  planned_hours: 20,
  assignment_id: 3,
  assignment_status: 'active',
  tickets_done: 1,
  tickets_total: 3,
  employee: { id: 5, name: 'Ann Lee', headline: 'Full-stack developer', skills: [{ name: 'GoHighLevel', level: 'expert' }] },
  hours: { total: 20, allocated: 12, remaining: 8, logged: 6, by_service: [] },
  services: [{ id: 1, key: 'funnel', label: 'Funnel build', estimated_hours: 10, details: { notes: 'Three-step opt-in' } }],
  brief: { objective: 'Launch high-converting landing pages' },
  ghl_work: true,
  ghl_brief: null,
}

const baseTickets = [
  {
    id: 11, key: 'NW-1', title: 'Build hero section', description: 'Hero banner and CTA',
    status: 'done', priority: 'normal', position: 1, estimated_hours: 4, logged_hours: 4,
    comments_count: 2, due_date: '2026-12-15', created_by: 1, created_by_name: 'Olive Owner', created_by_role: 'agency_owner',
  },
  {
    id: 12, key: 'NW-2', title: 'Connect payment form', description: 'Stripe checkout integration',
    status: 'waiting_on_client', waiting_on: 'client', priority: 'high', position: 2, estimated_hours: 5, logged_hours: 2,
    comments_count: 1, due_date: '2026-12-20', created_by: 1, created_by_name: 'Olive Owner', created_by_role: 'agency_owner',
  },
  {
    id: 13, key: 'NW-3', title: 'Mobile QA pass', description: 'Verify tablet and phone breakpoints',
    status: 'in_progress', priority: 'normal', position: 3, estimated_hours: 3, logged_hours: 0,
    comments_count: 0, due_date: '2026-12-23', created_by: 2, created_by_name: 'Cara Client', created_by_role: 'agency_client',
  },
]

function renderPage(path = '/agency/projects/7') {
  return render(
    <MemoryRouter initialEntries={[path]}>
      <Routes>
        <Route path="/agency/projects/:id" element={<ProjectDetailPage />} />
      </Routes>
    </MemoryRouter>,
  )
}

describe('ProjectDetailPage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    who.current = { id: 1, role: 'agency_owner', name: 'Olive Owner' }
    authService.getAgencyProject.mockResolvedValue({ project: baseProject })
    authService.listProjectTickets.mockResolvedValue({ tickets: baseTickets })
    authService.listMyAssignments.mockResolvedValue({ assignments: [] })
    authService.listProjectAttachments.mockResolvedValue({ attachments: [], can_upload: true, limits: { extensions: ['pdf'] } })
    authService.getTimeline.mockResolvedValue({
      timeline: { status: 'confirmed', project_manager: { name: 'Sam PM' }, can_respond: false },
      project: baseProject,
      days: [],
      tickets: [],
      events: [],
    })
    authService.getProjectActivity.mockResolvedValue({ events: [], pagination: { current_page: 1, last_page: 1, total: 0 } })
    authService.getServiceCatalog.mockResolvedValue({ types: [] })
    authService.getProjectUpdateStatus.mockResolvedValue({ available: false })
    authService.cancelTicket.mockResolvedValue({})
  })

  it('renders the header, 4 KPI tiles, tickets workspace, and sticky sidebar context', async () => {
    renderPage()

    expect(await screen.findByRole('heading', { name: 'Website rebuild', level: 1 })).toBeInTheDocument()

    const kpis = screen.getByRole('list', { name: 'Project at a glance' })
    expect(within(kpis).getByText('1 / 3')).toBeInTheDocument()
    expect(within(kpis).getByText('12 h / 20 h')).toBeInTheDocument()

    const sidebar = screen.getByRole('complementary', { name: 'Project details and context' })
    expect(within(sidebar).getByText('Ann Lee')).toBeInTheDocument()
    expect(within(sidebar).getByText('8 h')).toBeInTheDocument()
    expect(within(sidebar).getByText('Full marketing site refresh and funnel setup.')).toBeInTheDocument()

    expect(screen.getByRole('link', { name: 'Build hero section' })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Connect payment form' })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Mobile QA pass' })).toBeInTheDocument()
  })

  it('filters tickets by status pills, waiting KPI click, and search', async () => {
    const user = userEvent.setup()
    renderPage()

    await screen.findByRole('heading', { name: 'Website rebuild', level: 1 })

    const kpis = screen.getByRole('list', { name: 'Project at a glance' })
    await user.click(within(kpis).getByRole('button', { name: /Waiting on you/ }))
    expect(screen.getByRole('link', { name: 'Connect payment form' })).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Build hero section' })).not.toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: /^All/ }))
    expect(screen.getByRole('link', { name: 'Build hero section' })).toBeInTheDocument()

    await user.type(screen.getByRole('searchbox', { name: 'Search tickets' }), 'NW-3')
    expect(screen.getByRole('link', { name: 'Mobile QA pass' })).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Build hero section' })).not.toBeInTheDocument()
  })

  it('confirms before cancelling a ticket via the row action menu', async () => {
    const user = userEvent.setup()
    renderPage()

    await screen.findByRole('heading', { name: 'Website rebuild', level: 1 })

    await user.click(screen.getByRole('button', { name: 'Actions for NW-3' }))
    await user.click(screen.getByRole('menuitem', { name: 'Cancel ticket' }))
    expect(authService.cancelTicket).not.toHaveBeenCalled()

    const dialog = screen.getByRole('dialog', { name: 'Cancel ticket?' })
    await user.click(within(dialog).getByRole('button', { name: 'Cancel ticket' }))
    expect(authService.cancelTicket).toHaveBeenCalledWith(13)
  })

  it('switches to Brief & scope and Hours & timeline tabs and surfaces schedule change alert', async () => {
    const user = userEvent.setup()
    authService.getAgencyProject.mockResolvedValue({
      project: { ...baseProject, timeline_status: 'changes_requested' },
    })
    renderPage()

    await screen.findByRole('heading', { name: 'Website rebuild', level: 1 })
    expect(screen.getByText('Schedule changes requested')).toBeInTheDocument()

    await user.click(screen.getByRole('tab', { name: /Brief & scope/ }))
    expect(await screen.findByText('Launch high-converting landing pages')).toBeInTheDocument()
    expect(screen.getByText('Funnel build')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Add brief' }))
    expect(screen.getByRole('dialog', { name: 'GoHighLevel brief' })).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Cancel' }))

    await user.click(screen.getByRole('button', { name: 'Review & reply' }))
    expect(await screen.findByText('Timeline & tracking')).toBeInTheDocument()
    expect(screen.getByText('Hours')).toBeInTheDocument()
  })

  it('shows plain unestimated message and never prints "/ 0 h" when no hours are planned', async () => {
    authService.getAgencyProject.mockResolvedValue({
      project: { ...baseProject, estimated_hours: 0, planned_hours: null, schedule_state: 'awaiting', hours: { total: 0, allocated: 0, remaining: 0, logged: 0, by_service: [] } },
    })
    authService.listProjectTickets.mockResolvedValue({ tickets: [] })

    const { container } = renderPage()

    expect(await screen.findByRole('heading', { name: 'Website rebuild', level: 1 })).toBeInTheDocument()
    expect(screen.getAllByText('No hours are planned for this project yet.').length).toBeGreaterThanOrEqual(1)
    expect(container.textContent).not.toMatch(/(\/|of) 0 h/)
  })
})
