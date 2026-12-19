import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { authService } from '../../../auth/authService'
import { AgencyProjectsPage } from './AgencyProjectsPage'

const who = { current: { role: 'agency_owner' } }
vi.mock('../../../auth/useAuth', () => ({ useAuth: () => ({ user: who.current }) }))
vi.mock('../../../components/ui/useToast', () => ({ useToast: () => ({ showToast: vi.fn() }) }))
vi.mock('../../../auth/authService', () => ({
  authService: {
    listAgencyProjects: vi.fn(), listMyAssignments: vi.fn(), getAgencyProject: vi.fn(),
    getReportInsights: vi.fn(), summarizeReport: vi.fn(), downloadAgencyProjects: vi.fn(), applyProjectAction: vi.fn(), getProjectActionFeed: vi.fn(), getProjectAutomation: vi.fn(), updateProjectAutomation: vi.fn(), undoProjectAction: vi.fn(),
  },
  getErrorMessage: (error) => error?.message ?? 'Something went wrong',
}))

const project = {
  id: 7, title: 'Website rebuild', status: 'in_progress', schedule_state: 'confirmed', due_date: '2026-12-20',
  client: { id: 3, name: 'Cara Client' }, employee: { id: 9, name: 'Ann Lee' }, services: [{ id: 1, label: 'Web design' }],
  tickets_done: 3, tickets_total: 8, created_at: '2026-12-01T10:00:00Z', planned_hours: 24, estimated_hours: 40, assignment_status: 'active',
  health: { state: 'at_risk', reason: 'booked_past_due', days: 2, booked_until: '2026-12-22' },
  next_action: { key: 'ask_update', kind: 'apply', action: 'ask_update', label: 'Ask Ann for an update', detail: 'Review the note, then send it to Ann', to_name: 'Ann', note: 'It is 2 days past its due date. Please add a note.' },
}
const listResponse = {
  projects: [project],
  pagination: { current_page: 1, last_page: 1, total: 1 },
  summary: { total: 12, active: 5, scheduled: 2, in_progress: 3, completed: 6, cancelled: 1, overdue: 2, due_this_week: 1, on_track: 2, at_risk: 1, late: 2 },
  filter_options: { clients: [{ id: 3, name: 'Cara Client' }], employees: [{ id: 9, name: 'Ann Lee', open: 4 }] },
}
const insights = {
  tab: 'projects', range: { from: '2026-11-18', to: '2026-12-17' }, previous_range: { from: '2026-10-19', to: '2026-11-17' },
  comparison: [
    { key: 'projects_completed', label: 'Projects completed', unit: 'count', better: 'up', current: 4, previous: 2, change_percent: 100 },
    { key: 'on_time_rate', label: 'Completed on time', unit: '%', better: 'up', current: 75, previous: 100, change_percent: -25 },
  ],
  forecasts: { hours: null, projects: [], next_week: { people: [] } },
  facts: [{ key: 'late_projects', severity: 'danger', text: '1 open project looks likely to finish late.' }],
  ai: { available: true, summary: null, message: null },
}

const renderPage = (path = '/agency/projects') => render(<MemoryRouter initialEntries={[path]}><AgencyProjectsPage /></MemoryRouter>)

describe('AgencyProjectsPage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    localStorage.clear()
    who.current = { role: 'agency_owner' }
    authService.listAgencyProjects.mockResolvedValue(listResponse)
    authService.listMyAssignments.mockResolvedValue({ assignments: [{ id: 1 }] })
    authService.getReportInsights.mockResolvedValue({ insights })
  })

  it('shows the owner delivery KPIs, the summary and the projects as a table', async () => {
    renderPage()

    const kpis = await screen.findByRole('region', { name: 'Delivery overview' })
    expect(within(kpis).getByText('Past due').closest('button')).toHaveTextContent('2')
    expect(within(kpis).getByText('Delivered · last 30 days').closest('article')).toHaveTextContent('4')
    expect(within(kpis).getByText('▲ 100% vs prior 30 days')).toHaveClass('is-good')
    expect(within(kpis).getByText('75%')).toBeInTheDocument()
    expect(await screen.findByText('1 open project looks likely to finish late.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Summarize with AI/ })).toBeInTheDocument()

    const row = (await screen.findByRole('link', { name: 'Website rebuild' })).closest('tr')
    expect(row).toHaveTextContent('Web design')
    expect(row).toHaveTextContent('by Cara Client')
    expect(row).toHaveTextContent('Ann Lee')
    expect(row).toHaveTextContent('3/8')
    expect(row).toHaveTextContent('At risk')
    expect(row).toHaveTextContent('Work booked 2 days past the due date')
    expect(screen.getByRole('columnheader', { name: 'Schedule' })).toBeInTheDocument()
    expect(screen.getByRole('tab', { name: /Needs attention\s*3/ })).toBeInTheDocument()
    expect(screen.getByRole('tab', { name: /Active\s*5/ })).toBeInTheDocument()
  })

  it('filters with views, pills, quick chips and sort, and downloads what is on screen', async () => {
    renderPage()
    await screen.findByRole('link', { name: 'Website rebuild' })

    await userEvent.click(screen.getByRole('tab', { name: /Needs attention\s*3/ }))
    await waitFor(() => expect(authService.listAgencyProjects).toHaveBeenLastCalledWith(expect.objectContaining({ health: 'attention', page: 1 })))
    expect(screen.getByRole('tab', { name: /Needs attention\s*3/ })).toHaveAttribute('aria-selected', 'true')

    // + Add filter → Client → Cara.
    await userEvent.click(screen.getByRole('button', { name: 'Add filter' }))
    await userEvent.click(screen.getByRole('button', { name: /Client/ }))
    await userEvent.click(screen.getByRole('button', { name: /Cara Client/ }))
    await waitFor(() => expect(authService.listAgencyProjects).toHaveBeenLastCalledWith(expect.objectContaining({ health: 'attention', clientId: '3' })))
    expect(screen.getByRole('button', { name: 'Remove Client filter' })).toBeInTheDocument()
    expect(screen.getByRole('status')).toHaveTextContent('Client: Cara Client')

    // Quick chips: a schedule state and a person.
    const quick = screen.getByRole('generic', { name: 'Quick filters' })
    await userEvent.click(within(quick).getByRole('button', { name: /Late\s*2/ }))
    await userEvent.click(within(quick).getByRole('button', { name: /Ann Lee\s*4/ }))
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Sort by' }), 'due')
    await waitFor(() => expect(authService.listAgencyProjects).toHaveBeenLastCalledWith(expect.objectContaining({ health: 'late', clientId: '3', employeeId: '9', sort: 'due' })))

    await userEvent.click(screen.getByRole('button', { name: /Download/ }))
    await userEvent.click(screen.getByRole('menuitem', { name: /Excel \(CSV\)/ }))
    expect(authService.downloadAgencyProjects).toHaveBeenCalledWith(expect.objectContaining({ health: 'late', clientId: '3', employeeId: '9', sort: 'due' }))

    await userEvent.click(screen.getAllByRole('button', { name: /Clear all/ })[0])
    await waitFor(() => {
      const last = authService.listAgencyProjects.mock.calls.at(-1)[0]
      expect([last.health, last.clientId, last.employeeId, last.sort]).toEqual([undefined, undefined, undefined, 'newest'])
    })
  })

  it('saves the current filters as a view of its own', async () => {
    renderPage('/agency/projects?health=late')
    await screen.findByRole('link', { name: 'Website rebuild' })

    await userEvent.click(screen.getByRole('button', { name: /Save view/ }))
    await userEvent.type(screen.getByRole('textbox', { name: 'View name' }), 'Late work')
    await userEvent.click(within(screen.getByRole('form', { name: 'Save this view' })).getByRole('button', { name: 'Save view' }))
    expect(screen.getByRole('tab', { name: 'Late work' })).toHaveAttribute('aria-selected', 'true')

    await userEvent.click(screen.getByRole('tab', { name: /^All/ }))
    await userEvent.click(screen.getByRole('tab', { name: 'Late work' }))
    await waitFor(() => expect(authService.listAgencyProjects).toHaveBeenLastCalledWith(expect.objectContaining({ health: 'late' })))
    await userEvent.click(screen.getByRole('button', { name: 'Delete the view Late work' }))
    expect(screen.queryByRole('tab', { name: 'Late work' })).not.toBeInTheDocument()
  })

  it('shows the next action for each project and applies it with one click', async () => {
    authService.applyProjectAction.mockResolvedValue({ applied: true, at: '2026-12-18T09:00:00Z', to: 'Ann', note: 'x', channels: ['database'] })
    renderPage()
    const row = (await screen.findByRole('link', { name: 'Website rebuild' })).closest('tr')
    expect(screen.getByRole('columnheader', { name: 'Next action' })).toBeInTheDocument()
    expect(row).toHaveTextContent('Review the note, then send it to Ann')

    authService.listAgencyProjects.mockResolvedValue({ ...listResponse, projects: [{ ...project, next_action: { key: 'ask_update', kind: 'done', label: 'Asked Ann for an update', detail: 'just now' } }] })
    await userEvent.click(within(row).getByRole('button', { name: 'Ask Ann for an update' }))
    // The note is shown first, and can be changed; nothing is sent until Send.
    const dialog = await screen.findByRole('dialog')
    expect(authService.applyProjectAction).not.toHaveBeenCalled()
    const note = within(dialog).getByRole('textbox', { name: 'Note' })
    expect(note).toHaveValue('It is 2 days past its due date. Please add a note.')
    await userEvent.clear(note)
    await userEvent.type(note, 'Can you share where it stands?')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Send note' }))
    expect(authService.applyProjectAction).toHaveBeenCalledWith(7, 'ask_update', 'Can you share where it stands?')
    expect(await screen.findByText('Asked Ann for an update')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Ask Ann for an update' })).not.toBeInTheDocument()
  })

  it('links a next action that needs a screen, and hides the column from clients', async () => {
    authService.listAgencyProjects.mockResolvedValue({ ...listResponse, projects: [{ ...project, next_action: { key: 'review_tickets', kind: 'link', label: 'Review 2 tickets', detail: 'Waiting on you', to: '/agency/tickets?project=7&waiting=you' } }] })
    const { unmount } = renderPage()
    expect(await screen.findByRole('link', { name: 'Review 2 tickets' })).toHaveAttribute('href', '/agency/tickets?project=7&waiting=you')
    unmount()

    who.current = { role: 'agency_client' }
    renderPage()
    await screen.findByRole('link', { name: 'Website rebuild' })
    expect(screen.queryByRole('columnheader', { name: 'Next action' })).not.toBeInTheDocument()
  })

  it('lists what needs a decision and lets the owner undo a recent action', async () => {
    const feed = {
      decisions: [{ project_id: 7, project_title: 'Website rebuild', due_date: '2026-12-09', next_action: { key: 'review_tickets', kind: 'link', label: 'Review 2 tickets', detail: 'Waiting on you', to: '/agency/tickets?project=7&waiting=you' } }],
      activity: [{ id: 5, text: 'Asked Ann for an update', project_id: 7, project_title: 'Website rebuild', by: 'Iqra', at: new Date().toISOString(), undone: false, can_undo: true, to_name: 'Ann', channels: ['database'], note: 'It is 2 days past its due date. Please add a note.' }],
    }
    authService.getProjectActionFeed.mockResolvedValue(feed)
    authService.undoProjectAction.mockResolvedValue({ undone: true })
    renderPage()
    const panel = await screen.findByRole('region', { name: 'Decisions and activity' })
    expect(within(panel).getByRole('heading', { name: /Needs your decision/ })).toBeInTheDocument()
    expect(within(panel).getByRole('link', { name: 'Review 2 tickets' })).toHaveAttribute('href', '/agency/tickets?project=7&waiting=you')

    await userEvent.click(within(panel).getByText('See the note'))
    expect(within(panel).getByText('It is 2 days past its due date. Please add a note.')).toBeInTheDocument()
    expect(within(panel).getByText('Sent to Ann in their app inbox.')).toBeInTheDocument()

    authService.getProjectActionFeed.mockResolvedValue({ ...feed, activity: [{ ...feed.activity[0], undone: true, can_undo: false }] })
    await userEvent.click(within(panel).getByRole('button', { name: 'Undo' }))
    expect(authService.undoProjectAction).toHaveBeenCalledWith(5)
    expect(await within(panel).findByText('Taken back')).toBeInTheDocument()
  })

  it('lets the owner change how late projects are handled', async () => {
    authService.getProjectAutomation.mockResolvedValue({ ask_update: 'ask', ai_notes: false, ai_available: true, max_per_run: 10 })
    authService.updateProjectAutomation.mockResolvedValue({})
    renderPage()
    await userEvent.click(await screen.findByText('Automation'))
    const late = within(screen.getByRole('group', { name: 'When a project is late' }))
    expect(late.getByRole('radio', { name: /Ask me first/ })).toBeChecked()

    authService.getProjectAutomation.mockResolvedValue({ ask_update: 'auto', ai_notes: false, ai_available: true, max_per_run: 10 })
    await userEvent.click(late.getByRole('radio', { name: /Do it automatically/ }))
    expect(authService.updateProjectAutomation).toHaveBeenCalledWith({ ask_update: 'auto' })
    expect(await screen.findByText(/At most 10 notes a day\.$/)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('switch', { name: /Let AI word the notes I send(?! about)/ }))
    expect(authService.updateProjectAutomation).toHaveBeenLastCalledWith({ ai_notes: true })
  })

  it('lets the owner schedule the project report and include clients', async () => {
    authService.getProjectAutomation.mockResolvedValue({ ask_update: 'ask', ai_notes: false, ai_available: false, max_per_run: 10, report_schedule: 'off', report_to_clients: false })
    authService.updateProjectAutomation.mockResolvedValue({})
    renderPage()
    await userEvent.click(await screen.findByText('Automation'))
    expect(screen.queryByRole('switch', { name: /Also send each client/ })).not.toBeInTheDocument()

    authService.getProjectAutomation.mockResolvedValue({ ask_update: 'ask', ai_notes: false, ai_available: false, max_per_run: 10, report_schedule: 'weekly', report_to_clients: false })
    await userEvent.click(screen.getByRole('radio', { name: /Every Monday/ }))
    expect(authService.updateProjectAutomation).toHaveBeenCalledWith({ report_schedule: 'weekly' })
    await userEvent.click(await screen.findByRole('switch', { name: /Also send each client/ }))
    expect(authService.updateProjectAutomation).toHaveBeenLastCalledWith({ report_to_clients: true })
  })

  it('tells a client the schedule in terms of the planned date only', async () => {
    who.current = { role: 'agency_client' }
    authService.listAgencyProjects.mockResolvedValue({ ...listResponse, projects: [{ ...project, health: { state: 'at_risk', reason: 'booked_past_due', days: 2 } }] })
    renderPage()
    expect(await screen.findByText('May finish after the planned date')).toBeInTheDocument()
    expect(screen.queryByText(/booked/i)).not.toBeInTheDocument()
  })

  it('gives a client the list and filters, without KPIs, AI or the client filter', async () => {
    who.current = { role: 'agency_client' }
    renderPage()

    expect(await screen.findByRole('link', { name: 'Website rebuild' })).toBeInTheDocument()
    expect(screen.queryByRole('region', { name: 'Delivery overview' })).not.toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Add filter' }))
    expect(screen.queryByRole('button', { name: /Client/ })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Assigned to/ })).toBeInTheDocument()
    expect(authService.getReportInsights).not.toHaveBeenCalled()
  })
})
