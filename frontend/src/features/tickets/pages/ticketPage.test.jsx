import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { authService } from '../../../auth/authService'
import { TicketPage } from './TicketPage'

const who = { current: { id: 1, role: 'agency_owner', name: 'Olive Owner' } }
const showToast = vi.fn()

vi.mock('../../../auth/useAuth', () => ({ useAuth: () => ({ user: who.current }) }))
vi.mock('../../../components/ui/useToast', () => ({ useToast: () => ({ showToast }) }))
vi.mock('../../../auth/authService', () => ({
  authService: {
    getTicketByKey: vi.fn(),
    updateTicket: vi.fn(),
    reviewTicket: vi.fn(),
    transitionTicket: vi.fn(),
    getTicketSubmissions: vi.fn(),
    getTicketTime: vi.fn(),
    getTicketTimeline: vi.fn(),
    listTicketComments: vi.fn(),
    listTicketAccess: vi.fn(),
    listTicketAttachments: vi.fn(),
    getTimerStatus: vi.fn(),
    attachmentUrl: (id) => `/attachments/${id}`,
  },
  getErrorMessage: (error) => error?.message ?? 'Something went wrong',
}))

const baseProject = {
  id: 7,
  title: 'Website rebuild',
  status: 'in_progress',
  agency_name: 'Northwind',
  ghl_work: true,
  employee: { id: 5, name: 'Ann Lee', photo_url: null },
}

const baseTicket = {
  id: 12,
  key: 'NW-12',
  title: 'Connect payment form',
  description: 'Integrate Stripe checkout and verify webhook.',
  status: 'in_progress',
  priority: 'high',
  due_date: '2026-12-24',
  estimated_hours: 6,
  logged_hours: 2,
  remaining_hours: 4,
  comments_count: 3,
  service: { id: 1, key: 'funnel', label: 'Funnel build' },
  waiting_on: null,
  waiting_since: null,
  status_reason: null,
  creator: { id: 1, name: 'Olive Owner' },
  allowed_actions: [],
  schedule: [{ work_date: '2026-12-21', hours: 3 }, { work_date: '2026-12-22', hours: 3 }],
  brief: null,
  details_summary: { work_type_label: 'Integration', checklist_done: 1, checklist_total: 3, completeness: 100 },
  hours_request: null,
}

function renderTicket(path = '/tickets/NW-12') {
  return render(
    <MemoryRouter initialEntries={[path]}>
      <Routes>
        <Route path="/tickets/:key" element={<TicketPage />} />
      </Routes>
    </MemoryRouter>,
  )
}

describe('TicketPage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    who.current = { id: 1, role: 'agency_owner', name: 'Olive Owner' }
    authService.getTicketByKey.mockResolvedValue({ ticket: baseTicket, project: baseProject, related_tickets: [], timeline: { events: [] } })
    authService.updateTicket.mockResolvedValue({ ticket: baseTicket, rescheduled: [] })
    authService.getTicketSubmissions.mockResolvedValue({ submissions: [] })
    authService.getTicketTime.mockResolvedValue({ entries: [], entries_visible: false, totals: { logged_hours: 2, estimated_hours: 6 } })
    authService.getTicketTimeline.mockResolvedValue({ events: [], next_cursor: null })
    authService.listTicketComments.mockResolvedValue({ comments: [] })
    authService.listTicketAccess.mockResolvedValue({ entries: [], can_edit: false })
    authService.listTicketAttachments.mockResolvedValue({ attachments: [] })
    authService.getTimerStatus.mockResolvedValue({ running: false, active: null })
    authService.reviewTicket.mockResolvedValue({})
    authService.transitionTicket.mockResolvedValue({})
  })

  it('renders header with key copy, labeled status/priority/assignee meta, live tab counts, and sticky sidebar', async () => {
    authService.getTicketByKey.mockResolvedValueOnce({
      ticket: { ...baseTicket, status: 'todo', waiting_on: 'employee' },
      project: baseProject,
      related_tickets: [],
      timeline: { events: [] },
    })
    renderTicket()

    expect(await screen.findByRole('heading', { name: 'Connect payment form', level: 1 })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Copy NW-12' })).toBeInTheDocument()
    expect(screen.getByText('Status')).toBeInTheDocument()
    expect(screen.getAllByText('Priority').length).toBeGreaterThanOrEqual(1)
    expect(screen.getByText('Assigned to')).toBeInTheDocument()
    expect(screen.queryByText('With employee')).not.toBeInTheDocument()
    const stepper = screen.getByRole('group', { name: 'Ticket progress' })
    expect(within(stepper).getByText('Stage 1 of 4')).toBeInTheDocument()
    expect(within(within(stepper).getByRole('list')).getByText('To do').closest('li')).toHaveAttribute('aria-current', 'step')

    const summary = screen.getByLabelText('Ticket summary')
    expect(within(summary).getByText('Funnel build')).toBeInTheDocument()
    expect(within(summary).getByText('1 of 3 done')).toBeInTheDocument()
    expect(within(summary).getByText('4 h')).toBeInTheDocument()
    expect(within(summary).getByText('2 scheduled days')).toBeInTheDocument()

    expect(screen.getByRole('tab', { name: /Messages\s*3/ })).toBeInTheDocument()
    expect(screen.getByRole('tab', { name: /Time & schedule\s*2/ })).toBeInTheDocument()
    expect(screen.queryByRole('tab', { name: 'Schedule' })).not.toBeInTheDocument()

    const sidebar = screen.getByRole('complementary', { name: 'Ticket details' })
    expect(within(sidebar).getByText('Ann Lee')).toBeInTheDocument()
    expect(within(sidebar).getByRole('link', { name: 'Website rebuild' })).toHaveAttribute('href', '/agency/projects/7')
    expect(within(sidebar).getByText('2 days · 6 h')).toBeInTheDocument()
  })

  it('lets agency owners/clients inline edit title, priority, and estimated hours', async () => {
    const user = userEvent.setup()
    renderTicket()

    await screen.findByRole('heading', { name: 'Connect payment form', level: 1 })

    await user.click(screen.getByRole('button', { name: 'Edit title' }))
    const titleInput = screen.getByLabelText(/Ticket title/)
    await user.clear(titleInput)
    await user.type(titleInput, 'Connect Stripe checkout')
    await user.click(screen.getByRole('button', { name: 'Save title' }))
    expect(authService.updateTicket).toHaveBeenCalledWith(12, { title: 'Connect Stripe checkout' })

    const sidebar = screen.getByRole('complementary', { name: 'Ticket details' })
    await user.selectOptions(within(sidebar).getByLabelText('Change priority'), 'urgent')
    expect(authService.updateTicket).toHaveBeenCalledWith(12, { priority: 'urgent' })

    await user.click(within(sidebar).getByRole('button', { name: 'Edit estimate' }))
    const estInput = within(sidebar).getByLabelText('Estimated hours')
    await user.clear(estInput)
    await user.type(estInput, '8')
    await user.click(within(sidebar).getByRole('button', { name: 'Save' }))
    expect(authService.updateTicket).toHaveBeenCalledWith(12, { estimated_hours: 8 })
  })

  it('maps legacy ?tab=schedule links into the combined Time & schedule tab', async () => {
    renderTicket('/tickets/NW-12?tab=schedule')

    expect(await screen.findByRole('heading', { name: 'Connect payment form', level: 1 })).toBeInTheDocument()
    expect(screen.getByRole('tab', { name: /Time & schedule/ })).toHaveAttribute('aria-selected', 'true')
    expect(await screen.findByRole('heading', { name: 'Scheduled days' })).toBeInTheDocument()
  })

  it('shows review banner shortcut, review tab count, and comment modal for request_changes', async () => {
    const user = userEvent.setup()
    authService.getTicketByKey.mockResolvedValue({
      ticket: {
        ...baseTicket,
        status: 'in_review',
        waiting_on: 'client',
        allowed_actions: [
          { action: 'approve', label: 'Approve' },
          { action: 'request_changes', label: 'Request changes', requires_comment: true },
        ],
      },
      project: baseProject,
      related_tickets: [],
      timeline: { events: [] },
    })

    renderTicket()

    const banner = await screen.findByRole('region', { name: 'NW-12 is waiting for your review' })
    expect(screen.getByRole('tab', { name: /Review\s*1/ })).toBeInTheDocument()
    await user.click(within(banner).getByRole('button', { name: 'Open review' }))
    expect(screen.getByRole('tab', { name: /Review/ })).toHaveAttribute('aria-selected', 'true')

    await user.click(within(banner).getByRole('button', { name: 'Request changes' }))
    const dialog = screen.getByRole('dialog', { name: 'Request changes' })
    await user.type(within(dialog).getByLabelText(/What should change\?/), 'Please adjust button spacing.')
    await user.click(within(dialog).getByRole('button', { name: 'Request changes' }))
    expect(authService.reviewTicket).toHaveBeenCalledWith(12, {
      stage: 'agency',
      decision: 'changes_requested',
      feedback: 'Please adjust button spacing.',
    })
  })

  it('renders cancelled alert instead of stepper for cancelled tickets', async () => {
    authService.getTicketByKey.mockResolvedValue({
      ticket: { ...baseTicket, status: 'cancelled', status_reason: 'Client changed direction.' },
      project: baseProject,
      related_tickets: [],
      timeline: { events: [] },
    })

    renderTicket()

    expect(await screen.findByText('Ticket cancelled')).toBeInTheDocument()
    expect(screen.getByText('Client changed direction.')).toBeInTheDocument()
    expect(screen.queryByRole('group', { name: 'Ticket progress' })).not.toBeInTheDocument()
  })

  it('overflows extra employee actions into More menu and hides agency inline edits', async () => {
    const user = userEvent.setup()
    who.current = { id: 5, role: 'employee', name: 'Ann Lee' }
    authService.getTicketByKey.mockResolvedValue({
      ticket: {
        ...baseTicket,
        allowed_actions: [
          { action: 'send_to_review', label: 'Send for review' },
          { action: 'request_client_input', label: 'Ask client', requires_comment: true },
          { action: 'mark_blocked', label: 'Mark blocked', requires_comment: true },
          { action: 'pause', label: 'Pause work' },
        ],
      },
      project: baseProject,
      related_tickets: [],
      timeline: { events: [] },
    })

    renderTicket()

    expect(await screen.findByRole('button', { name: 'Send for review' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Message client' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Edit title' })).not.toBeInTheDocument()
    expect(screen.queryByLabelText('Change priority')).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: /More/ }))
    expect(screen.getByRole('menuitem', { name: 'Pause work' })).toBeInTheDocument()
  })
})
