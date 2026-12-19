import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { authService } from '../../../auth/authService'
import { AgencyTicketsPage } from './AgencyTicketsPage'
import { TicketListReportPage } from './TicketListReportPage'
import { TICKET_PARAMS, readTicketFilters, ticketHealthReason, ticketQuery } from '../ticketFilters'

const who = { current: { id: 1, role: 'agency_owner' } }
vi.mock('../../../auth/useAuth', () => ({ useAuth: () => ({ user: who.current }) }))
vi.mock('../../../components/ui/useToast', () => ({ useToast: () => ({ showToast: vi.fn() }) }))
vi.mock('../../../auth/authService', () => ({
  authService: { listAgencyTickets: vi.fn(), downloadAgencyTickets: vi.fn(), getAgencyTicketsReport: vi.fn(), applyTicketAction: vi.fn(), getProjectAutomation: vi.fn(), getProjectActionFeed: vi.fn(), undoProjectAction: vi.fn(), draftTicketNote: vi.fn(), updateProjectAutomation: vi.fn() },
  getErrorMessage: (error) => error?.message ?? 'Something went wrong',
}))

const ticket = {
  id: 5, key: 'WEB-12', title: 'Fix the header', status: 'in_progress', priority: 'high', due_date: '2026-12-10', estimated_hours: 4, logged_hours: 3.5,
  project_id: 7, project_title: 'Website rebuild', client_name: 'Cara Client', assignee: { id: 9, name: 'Ann Lee' },
  health: { state: 'stuck', reason: 'stuck', days: 9, percent: null },
  next_action: { key: 'ask_ticket_update', kind: 'apply', action: 'ask_update', label: 'Ask Ann for an update', detail: 'Review the note, then send it to Ann', to_name: 'Ann', note: 'WEB-12 has had no update for 9 days. Please add a note.' },
}
const waiting = { ...ticket, id: 6, key: 'WEB-13', title: 'Approve the logo', status: 'in_review', health: { state: 'on_track', reason: 'waiting_on_you', days: 4, percent: null }, next_action: { key: 'review_ticket', kind: 'link', label: 'Review it', detail: 'Waiting on you for 4 days', to: '/tickets/WEB-13' } }
const response = {
  tickets: [ticket, waiting],
  pagination: { current_page: 1, last_page: 1, per_page: 25, total: 2 },
  summary: { total: 14, open: 9, waiting: 2, waiting_overdue: 1, late: 1, stuck: 3, at_risk: 2, on_track: 3, due_this_week: 4, done: 5, done_this_week: 2 },
  filter_options: { projects: [{ id: 7, title: 'Website rebuild' }], clients: [{ id: 3, name: 'Cara Client' }], employees: [{ id: 9, name: 'Ann Lee', open: 4 }] },
}

const renderPage = (path = '/agency/tickets') => render(<MemoryRouter initialEntries={[path]}><AgencyTicketsPage /></MemoryRouter>)
const lastQuery = () => authService.listAgencyTickets.mock.calls.at(-1)[0]

describe('AgencyTicketsPage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    localStorage.clear()
    who.current = { id: 1, role: 'agency_owner' }
    authService.listAgencyTickets.mockResolvedValue(response)
    authService.getProjectAutomation.mockResolvedValue({ ask_update: 'ask', ai_notes: true, ticket_ask: 'ask', ticket_ai_notes: false, report_schedule: 'off', report_to_clients: false, ai_available: true, max_per_run: 10 })
    authService.getProjectActionFeed.mockResolvedValue({ decisions: [], activity: [] })
  })

  it('shows the owner the numbers, each ticket schedule with its reason, and who has it', async () => {
    renderPage()

    const kpis = await screen.findByRole('region', { name: 'Ticket overview' })
    expect(within(kpis).getByText('Open tickets').closest('article')).toHaveTextContent('9')
    expect(within(kpis).getByText('Waiting on you').closest('button')).toHaveTextContent('2')
    expect(within(kpis).getByText('Waiting on you').closest('button')).toHaveTextContent('1 waiting 2 days or more')
    expect(within(kpis).getByText('Stuck').closest('button')).toHaveTextContent('3')
    expect(within(kpis).getByText('Done this week').closest('article')).toHaveTextContent('2')

    const row = (await screen.findByRole('link', { name: 'Fix the header' })).closest('tr')
    expect(row).toHaveTextContent('WEB-12')
    expect(row).toHaveTextContent('Website rebuild · Cara Client')
    expect(row).toHaveTextContent('Stuck')
    expect(row).toHaveTextContent('No update for 9 days')
    expect(row).toHaveTextContent('Ann Lee')
    expect(row).toHaveTextContent('3.5 h / 4 h')
    const waitingRow = screen.getByRole('link', { name: 'Approve the logo' }).closest('tr')
    expect(waitingRow).toHaveTextContent('Waiting on you')
    expect(waitingRow).toHaveTextContent('Waiting on you for 4 days')
    expect(screen.getByRole('tab', { name: /Waiting on you\s*2/ })).toBeInTheDocument()
    expect(screen.getByRole('tab', { name: /Stuck\s*3/ })).toBeInTheDocument()
  })

  it('filters with views, pills and chips, and downloads exactly what is on screen', async () => {
    renderPage()
    await screen.findByRole('link', { name: 'Fix the header' })

    await userEvent.click(screen.getByRole('tab', { name: /Stuck\s*3/ }))
    await waitFor(() => expect(lastQuery().get('health')).toBe('stuck'))
    expect(screen.getByRole('tab', { name: /Stuck\s*3/ })).toHaveAttribute('aria-selected', 'true')

    await userEvent.click(screen.getByRole('button', { name: 'Add filter' }))
    await userEvent.click(screen.getByRole('button', { name: /Project/ }))
    await userEvent.click(screen.getByRole('button', { name: /Website rebuild/ }))
    await waitFor(() => expect(lastQuery().get('project_id')).toBe('7'))
    expect(screen.getByRole('status')).toHaveTextContent('Project: Website rebuild')

    const quick = screen.getByRole('generic', { name: 'Quick filters' })
    await userEvent.click(within(quick).getByRole('button', { name: /Ann Lee\s*4/ }))
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Sort by' }), 'due')
    await waitFor(() => expect([lastQuery().get('health'), lastQuery().get('project_id'), lastQuery().get('employee_id'), lastQuery().get('sort')]).toEqual(['stuck', '7', '9', 'due']))

    await userEvent.click(screen.getByRole('button', { name: /Download/ }))
    await userEvent.click(screen.getByRole('menuitem', { name: /Excel \(CSV\)/ }))
    const sent = authService.downloadAgencyTickets.mock.calls[0][0]
    expect([sent.get('health'), sent.get('project_id'), sent.get('employee_id'), sent.get('sort')]).toEqual(['stuck', '7', '9', 'due'])

    await userEvent.click(screen.getAllByRole('button', { name: /Clear all/ })[0])
    await waitFor(() => expect([lastQuery().get('health'), lastQuery().get('project_id'), lastQuery().get('employee_id'), lastQuery().get('sort')]).toEqual([null, null, null, null]))
  })

  it('shows one next action per ticket, and sends the note only after the owner has read and changed it', async () => {
    authService.applyTicketAction.mockResolvedValue({ applied: true, at: '2026-12-18T09:00:00Z', to: 'Ann Lee', note: 'x', channels: ['database'] })
    renderPage()
    const row = (await screen.findByRole('link', { name: 'Fix the header' })).closest('tr')
    expect(screen.getByRole('columnheader', { name: 'Next action' })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /Review it/ })).toHaveAttribute('href', '/tickets/WEB-13')

    await userEvent.click(within(row).getByRole('button', { name: /Ask Ann for an update/ }))
    const dialog = await screen.findByRole('dialog')
    const note = within(dialog).getByRole('textbox', { name: 'Note' })
    expect(note).toHaveValue('WEB-12 has had no update for 9 days. Please add a note.')
    expect(within(dialog).queryByRole('button', { name: /Suggest wording with AI/ })).not.toBeInTheDocument()
    expect(authService.applyTicketAction).not.toHaveBeenCalled()

    await userEvent.clear(note)
    await userEvent.type(note, 'Where does this stand?')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Send note' }))
    await waitFor(() => expect(authService.applyTicketAction).toHaveBeenCalledWith(5, 'ask_update', 'Where does this stand?'))
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
  })
  it('lists what needs a decision and the recent activity, and takes an ask back', async () => {
    authService.undoProjectAction.mockResolvedValue({ undone: true })
    authService.applyTicketAction.mockResolvedValue({ applied: true, at: '2026-12-18T09:00:00Z', to: 'Ann Lee', note: 'x', channels: ['database'] })
    authService.getProjectActionFeed.mockResolvedValue({
      decisions: [
        { ticket_id: 6, ticket_key: 'WEB-13', ticket_title: 'Approve the logo', project_id: 7, project_title: 'Website rebuild', due_date: null, next_action: { key: 'review_ticket', kind: 'link', label: 'Review it', detail: 'Waiting on you for 4 days', to: '/tickets/WEB-13' } },
        { ticket_id: 5, ticket_key: 'WEB-12', ticket_title: 'Fix the header', project_id: 7, project_title: 'Website rebuild', due_date: '2026-12-10', next_action: ticket.next_action },
      ],
      activity: [{ id: 31, type: 'ask_ticket_update', project_id: 7, project_title: 'Website rebuild', text: 'Asked Ann for an update on WEB-11', at: new Date().toISOString(), by: 'Owner', auto: false, undone: false, can_undo: true, to_name: 'Ann', note: 'Where does this stand?', channels: ['database'] }],
    })
    renderPage()
    const panel = await screen.findByRole('region', { name: 'Decisions and activity' })
    expect(authService.getProjectActionFeed).toHaveBeenCalledWith('tickets')
    expect(within(panel).getByRole('link', { name: 'WEB-13 Approve the logo' })).toHaveAttribute('href', '/tickets/WEB-13')
    expect(within(panel).getByText(/Waiting on you for 4 days/)).toBeInTheDocument()
    expect(within(panel).getByText(/Asked Ann for an update on WEB-11/)).toHaveTextContent('in Website rebuild')

    await userEvent.click(within(panel).getByRole('button', { name: 'Undo' }))
    await waitFor(() => expect(authService.undoProjectAction).toHaveBeenCalledWith(31))

    // The decision's button opens the same note dialog for that ticket.
    await userEvent.click(within(panel).getByRole('button', { name: /Ask Ann for an update/ }))
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Send note' }))
    await waitFor(() => expect(authService.applyTicketAction).toHaveBeenCalledWith(5, 'ask_update', expect.stringContaining('WEB-12')))
  })
  it('lets the owner choose how much happens by itself for tickets, and word a note with AI only on the button', async () => {
    authService.updateProjectAutomation.mockResolvedValue({})
    authService.draftTicketNote.mockResolvedValue({ note: 'Quick check-in on "Fix the header": no update for 9 days.', ai: true })
    authService.getProjectAutomation.mockResolvedValue({ ask_update: 'ask', ai_notes: false, ticket_ask: 'ask', ticket_ai_notes: true, report_schedule: 'off', report_to_clients: false, ai_available: true, max_per_run: 10 })
    renderPage()
    const row = (await screen.findByRole('link', { name: 'Fix the header' })).closest('tr')
    expect(await screen.findByText('Tickets: Ask me first')).toBeInTheDocument()

    await userEvent.click(screen.getByText('Tickets: Ask me first'))
    await userEvent.click(within(screen.getByRole('group', { name: 'When a ticket is late or stuck' })).getByRole('radio', { name: /Do it automatically/ }))
    await waitFor(() => expect(authService.updateProjectAutomation).toHaveBeenCalledWith({ ticket_ask: 'auto' }))

    await userEvent.click(within(row).getByRole('button', { name: /Ask Ann for an update/ }))
    const dialog = await screen.findByRole('dialog')
    expect(authService.draftTicketNote).not.toHaveBeenCalled()
    await userEvent.click(await within(dialog).findByRole('button', { name: /Suggest wording with AI/ }))
    await waitFor(() => expect(within(dialog).getByRole('textbox', { name: 'Note' })).toHaveValue('Quick check-in on "Fix the header": no update for 9 days.'))
    expect(authService.draftTicketNote).toHaveBeenCalledWith(5)
    expect(authService.applyTicketAction).not.toHaveBeenCalled()
  })

  it('sums up what needs attention in one line, with a button that shows those tickets', async () => {
    renderPage()
    const line = await screen.findByText(/2 waiting on you \(1 for 2 days or more\) · 1 late · 3 stuck · 2 at risk/)
    expect(line).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: /Show late, stuck and at risk/ }))
    await waitFor(() => expect(lastQuery().get('health')).toBe('attention'))
  })
  it('keeps the old "waiting on you" link working, as a pill the owner can remove', async () => {
    renderPage('/agency/tickets?waiting=you')
    await screen.findByRole('link', { name: 'Fix the header' })
    expect(lastQuery().get('waiting')).toBe('you')
    expect(screen.getByRole('tab', { name: /Waiting on you\s*2/ })).toHaveAttribute('aria-selected', 'true')
    await userEvent.click(screen.getByRole('button', { name: 'Remove Status filter' }))
    await waitFor(() => expect(lastQuery().get('waiting')).toBeNull())
  })

  it('saves the current filters as a view of its own', async () => {
    renderPage('/agency/tickets?health=late')
    await screen.findByRole('link', { name: 'Fix the header' })

    await userEvent.click(screen.getByRole('button', { name: /Save view/ }))
    await userEvent.type(screen.getByRole('textbox', { name: 'View name' }), 'Overdue work')
    await userEvent.click(within(screen.getByRole('form', { name: 'Save this view' })).getByRole('button', { name: 'Save view' }))
    expect(screen.getByRole('tab', { name: 'Overdue work' })).toHaveAttribute('aria-selected', 'true')
    expect(localStorage.getItem('agencyTicketViews:1')).toContain('health=late')

    await userEvent.click(screen.getByRole('tab', { name: /^All/ }))
    await userEvent.click(screen.getByRole('tab', { name: 'Overdue work' }))
    await waitFor(() => expect(lastQuery().get('health')).toBe('late'))
    await userEvent.click(screen.getByRole('button', { name: 'Delete the view Overdue work' }))
    expect(screen.queryByRole('tab', { name: 'Overdue work' })).not.toBeInTheDocument()
  })

  it('shows the Board with the same filters', async () => {
    renderPage('/agency/tickets?view=board&health=stuck')
    await screen.findByRole('region', { name: 'In progress, 1 tickets' })
    expect(lastQuery().get('per_page')).toBe('100')
    expect(lastQuery().get('health')).toBe('stuck')
    expect(screen.getByRole('region', { name: 'In review, 1 tickets' })).toHaveTextContent('Approve the logo')
    // A lane says how many of its tickets are behind, and a late or stuck card is marked.
    expect(screen.getByRole('region', { name: 'In progress, 1 tickets' })).toHaveTextContent('1 behind')
    expect(screen.getByRole('link', { name: 'Fix the header' }).closest('li')).toHaveClass('is-stuck')
    expect(screen.getByRole('region', { name: 'In review, 1 tickets' })).not.toHaveTextContent('behind')
  })

  it('tells a client only what is late, with no schedule filters, people or assignee column', async () => {
    who.current = { id: 3, role: 'agency_client' }
    authService.listAgencyTickets.mockResolvedValue({
      ...response,
      tickets: [{ ...ticket, assignee: null, health: { state: 'late', reason: 'past_due', days: 3, percent: null } }],
      summary: { ...response.summary, stuck: 0, at_risk: 0 },
      filter_options: { projects: [{ id: 7, title: 'Website rebuild' }], clients: [], employees: [] },
    })
    renderPage('/agency/tickets?health=stuck&employee=9')
    const row = (await screen.findByRole('link', { name: 'Fix the header' })).closest('tr')
    expect(row).toHaveTextContent('3 days past the due date')
    expect(screen.queryByRole('columnheader', { name: 'Assignee' })).not.toBeInTheDocument()
    expect(screen.queryByRole('generic', { name: 'Quick filters' })).not.toBeInTheDocument()
    expect(screen.queryByRole('tab', { name: /Stuck/ })).not.toBeInTheDocument()
    // The owner-only filters in an old link are not sent.
    expect([lastQuery().get('health'), lastQuery().get('employee_id')]).toEqual([null, null])
    await userEvent.click(screen.getByRole('tab', { name: /Overdue\s*1/ }))
    await waitFor(() => expect(lastQuery().get('deadline')).toBe('overdue'))
  })
})

describe('ticket filters', () => {
  it('reads the address bar and builds the API query', () => {
    const filters = readTicketFilters(new URLSearchParams('q=logo&status=open&project=7&client=3&health=stuck&cfrom=2026-12-01&sort=due'))
    expect(filters).toMatchObject({ search: 'logo', status: 'open', project: '7', client: '3', health: 'stuck', createdFrom: '2026-12-01', sort: 'due' })
    expect(Object.keys(TICKET_PARAMS)).toContain('waiting')
    expect(ticketQuery(filters, { isOwner: true }).toString()).toBe('search=logo&status=open&project_id=7&created_from=2026-12-01&sort=due&client_id=3&health=stuck')
    expect(ticketQuery(filters, { isOwner: false }).toString()).toBe('search=logo&status=open&project_id=7&created_from=2026-12-01&sort=due')
  })

  it('explains each schedule reason in a short line', () => {
    expect(ticketHealthReason({ state: 'late', reason: 'past_due', days: 1 })).toBe('1 day past the due date')
    expect(ticketHealthReason({ state: 'at_risk', reason: 'hours_nearly_used', percent: 92 })).toBe('92% of the estimated hours used')
    expect(ticketHealthReason({ state: 'at_risk', reason: 'due_soon_not_started', days: 0 })).toBe('Due today, not started')
    expect(ticketHealthReason({ state: null, reason: 'done' })).toBe('Done')
  })
})

describe('TicketListReportPage', () => {
  it('prints the filtered tickets with the schedule summary', async () => {
    who.current = { id: 1, role: 'agency_owner' }
    authService.getAgencyTicketsReport.mockResolvedValue({
      agency: { name: 'Iqra Designs', tagline: null, logo_url: null, color: '#0c66e4', email: 'hi@example.com' },
      tickets: [
        { key: 'WEB-12', title: 'Fix the header', project: 'Website rebuild', client: 'Cara Client', assignee: 'Ann Lee', status: 'in_progress', priority: 'high', health: 'stuck', health_reason: 'stuck', health_days: 9, due_date: '2026-12-10', estimated_hours: 4, logged_hours: 3.5 },
        { key: 'WEB-14', title: 'Old logo', project: 'Website rebuild', client: 'Cara Client', assignee: null, status: 'done', priority: 'low', health: null, due_date: null, estimated_hours: null, logged_hours: 1 },
      ],
      names: { project: 'Website rebuild' }, truncated: false, generated_at: '2026-12-18T09:00:00Z',
    })
    render(<MemoryRouter initialEntries={['/agency/tickets/print?project=7&health=attention']}><Routes><Route path="/agency/tickets/print" element={<TicketListReportPage />} /></Routes></MemoryRouter>)

    expect(await screen.findByRole('heading', { level: 1 })).toHaveTextContent('Needs attention (late, stuck or at risk) · Project: Website rebuild')
    expect(authService.getAgencyTicketsReport.mock.calls[0][0].toString()).toBe('project_id=7&health=attention')
    const attention = screen.getByRole('region', { name: 'Needs attention' })
    expect(attention).toHaveTextContent('WEB-12 Fix the header (Website rebuild): stuck, no update for 9 days.')
    const table = screen.getByRole('table')
    expect(within(table).getByText('Old logo').closest('tr')).toHaveTextContent('Done')
    expect(within(table).getByText('Fix the header').closest('tr')).toHaveTextContent('Ann Lee')
  })
})
