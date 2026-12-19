import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { BrandingProvider } from '../branding/BrandingProvider'
import { ToastProvider } from '../components/ui'

// What an agency owner or client reads must never mention the platform, the admin side, other agencies or a shared pool.
const FORBIDDEN = /digikon|administrator|\badmin\b|shared|another agency|other agency|\bplatform\b|specialist/i

const mocks = vi.hoisted(() => {
  const dashboard = {
    role: 'agency_owner', agency: { id: 1, name: 'Northwind' }, contract: null,
    limits: {
      employees: { used: 1, allowed: 1, remaining: 0, reached: true, nearly: true },
      hours: { used: 4, allowed: 40, remaining: 36, reached: false, nearly: false, period_start: '2026-11-01', period_end: '2026-11-30', burn_rate_per_day: 0.5, projected_run_out: null },
      open_projects: { used: 1, allowed: null, remaining: null, reached: false, nearly: false },
      client_accounts: { used: 1, allowed: null, remaining: null, reached: false, nearly: false },
    },
    weekly: { week_start: '2026-11-23', week_end: '2026-11-28', budget_per_employee: 36, remaining_hours: 30 },
    usage: { week_hours: 6, month_hours: 4, last_14_days: [] },
    employees: [{ id: 5, name: 'Sam Team', assignment_id: 3, since: '2026-11-01', used_hours: 6, budget_hours: 36, utilization_percent: 17, photo_url: null, headline: 'Builder', availability: 'available', top_skills: ['GoHighLevel'], days: [] }],
    attention: [], recent_projects: [],
    seats: { seats: 1, used: 1, remaining: 0, full: true, custom_plan: false, admin_assigned: true, can_add: false, reason: 'Employees are assigned by your account manager. Use “Request an employee” to ask for one.' },
    kpis: { open_projects: 1, tickets_in_progress: 1, tickets_waiting_on_you: 1, clients: 1 },
    needs_attention: [
      { type: 'tickets_waiting', severity: 'warning', count: 1, label: '1 ticket is waiting for your review or answer', action: { label: 'Open tickets', to: '/agency/tickets?waiting=you' } },
      { type: 'no_employee', severity: 'warning', count: 1, label: 'No employee is assigned to your agency yet', action: { label: 'Request an employee', request: 'employee' } },
    ],
    active_projects: [{ id: 2, title: 'Website', status: 'in_progress', client_name: 'Cara Client', employee: { id: 5, name: 'Sam Team' }, due_date: '2026-12-01', estimated_hours: 6, ticket_hours_total: 2, ticket_hours_done: 1, progress_percent: 50, health: 'on_track' }],
    activity: [
      { key: 'e1', type: 'comment', text: 'Northwind Support commented on “Header”', at: '2026-11-23T06:00:00Z', to: null },
      { key: 'e2', type: 'status_changed', actor: 'Cara Client', action: 'moved “Footer”', ticket_key: 'NW-7', text: 'Cara Client moved “Footer”', at: '2026-11-23T05:00:00Z', to: '/tickets/NW-7' },
    ],
  }
  dashboard.employees[0].days = [{ date: '2026-11-23', hours: 6 }, { date: '2026-11-24', hours: 9 }, { date: '2026-11-25', hours: 0 }]
  const queueFixture = {
    employee: { id: 5, name: 'Sam Team', photo_url: null },
    now: { kind: 'ticket', ticket_id: 1, ticket_key: 'NW-4', title: 'Build header', work_item_id: 2, project_title: 'Website', started_at: '2026-11-23T06:00:00Z', hours_logged: 1, hours_estimated: 4 },
    up_next: [{ work_item_id: 11, title: 'Brochure', client_name: 'Cara Client', created_by_id: 2, estimated_hours: '6.00', planned_start: '2026-11-24', planned_end: '2026-11-24', due_date: '2026-12-01', status: 'scheduled', position: 2, fits: false }],
    pinned_work_item_ids: [2],
    capacity: { daily_hours: 6, weekly_hours: 36, hours_today_used: '6.00', hours_week_used: '12.00', hours_week_remaining: '24.00', free_from: { date: '2026-11-30', available_hours: '6.00' } },
  }
  const rushFixture = [
    { id: 7, type: 'priority_insert', title: 'Fix checkout', status: 'quoted', estimated_hours: '3.00', needed_by: '2026-11-30', employee: { id: 5, name: 'Sam Team' }, message: null, quote: { amount_minor: 25000, currency: 'USD', amount_display: '250.00 USD', expires_at: '2026-11-25T10:00:00Z', note: 'Priority slot.' } },
    { id: 8, type: 'extra_employee', title: 'More hands', status: 'rejected', estimated_hours: '6.00', needed_by: '2026-11-30', employee: null, message: 'No team member is available for this request.', quote: null },
    { id: 9, type: 'priority_insert', title: 'Old fix', status: 'expired', estimated_hours: '2.00', needed_by: '2026-11-20', employee: { id: 5, name: 'Sam Team' }, message: null, quote: null },
  ]
  const handlers = {
    isMockMode: false,
    getAgencyDashboard: () => Promise.resolve({ dashboard }),
    getAgencyEmployeesSummary: () => Promise.resolve({ seats: dashboard.seats, can_add: false, requests: [] }),
    listMyAssignments: () => Promise.resolve({ assignments: [{ id: 3, employee: { id: 5, name: 'Sam Team', email: 'sam@example.test' }, status: 'active', capacity: { weekly_hours: 36, daily_hours: 6 }, weekly_usage: { used: '6.00', days: [] } }] }),
    listAvailableEmployees: () => Promise.resolve({ employees: [{ id: 6, name: 'Pat Team', email: 'pat@example.test', role: 'team_member', headline: null, top_skills: [], availability: 'available' }] }),
    listAgencyDirectory: () => Promise.resolve({ users: [{ id: 5, name: 'Sam Team', email: 'sam@example.test', role: 'team_member', agency_name: 'Northwind', is_active: true }, { id: 9, name: 'Olive Owner', email: 'olive@example.test', role: 'agency_owner', agency_name: 'Northwind', is_active: true }] }),
    listAgencyClients: () => Promise.resolve({ clients: [{ id: 2, name: 'Cara Client', email: 'cara@example.test', status: 'active', is_active: true, projects_count: 1, last_activity_at: null, company_name: 'Cara Co', phone: null }], pagination: { current_page: 1, last_page: 1, per_page: 25, total: 1 }, limit: { used: 1, allowed: 3, reached: false }, summary: { total: 1, active: 1, inactive: 0, with_projects: 1, invited: 1 } }),
    listAgencyTickets: () => Promise.resolve({ tickets: [], pagination: { current_page: 1, last_page: 1, per_page: 25, total: 0 } }),
    listAgencyProjects: () => Promise.resolve({ projects: [], pagination: { current_page: 1, last_page: 1, total: 0 }, summary: {} }),
    getProjectAutomation: () => Promise.resolve({ ask_update: 'ask', ai_notes: false, ai_available: false, max_per_run: 10 }),
    getProjectActionFeed: () => Promise.resolve({ decisions: [], activity: [] }),
    listAgencyRequests: () => Promise.resolve({ requests: [] }),
    getAssignmentQueue: () => Promise.resolve(queueFixture),
    listRushRequests: () => Promise.resolve({ rush_requests: rushFixture }),
    getRushRequest: () => Promise.resolve({ rush_request: { ...rushFixture[0], impact: { fits: true, requires_confirmation: true, new_project: { planned_start: '2026-12-08', planned_end: '2026-12-08', due_date: '2026-12-10', slips_by_days: 0 }, affected: [{ work_item_id: 12, title: 'Landing page', due_date: '2026-12-10', planned_end: '2026-12-11', slips_by_days: 1 }] } } }),
    getAgencyBranding: () => Promise.resolve({ branding: null }),
    getAgencyBrief: () => Promise.resolve({ brief: {
      date: '2026-11-23', headline: '1 thing needs you today.',
      facts: [{ key: 'waiting', severity: 'warning', text: '1 ticket waits for your review or answer.', link: '/agency/tickets?waiting=you' }],
      ai: { available: false, brief: null, message: null },
    } }),
    // One employee who has accepted the work notice and one who has not, so every label of the work history shows.
    getAgencyMonitoring: () => Promise.resolve({
      range: { from: '2026-11-20', to: '2026-11-26' }, snapshots_enabled: true,
      totals: { employees: 2, sharing: 1, active_seconds: 3600, idle_seconds: 60, browsing_seconds: 600, pages: 3, snapshots: 1 },
      employees: [
        { id: 5, name: 'Sam Team', photo_url: null, shared_since: '2026-11-20T09:00:00Z', active_seconds: 3600, idle_seconds: 60, browsing_seconds: 600, pages: 3, snapshots: 1, last_activity_at: '2026-11-23T06:00:00Z' },
        { id: 6, name: 'Pat Team', photo_url: null, shared_since: null, active_seconds: 0, idle_seconds: 0, browsing_seconds: 0, pages: 0, snapshots: 0, last_activity_at: null },
      ],
      top_sites: [{ domain: 'app.gohighlevel.com', visits: 3, seconds: 600 }],
      latest_snapshots: [{ id: 1, captured_at: '2026-11-23T06:00:00Z', domain: 'app.gohighlevel.com', title: 'Workflows', employee: { id: 5, name: 'Sam Team' }, ticket: null }],
    }),
    agencySnapshotUrl: () => '#',
    agencyContractDocumentUrl: () => '#',
    requestAttachmentUrl: () => '#',
  }
  const user = { id: 9, name: 'Olive Owner', email: 'olive@example.test', role: 'agency_owner', agency_id: 1, agency_name: 'Northwind', agency: { slug: 'northwind', display_name: 'Northwind' }, branding: null }

  return { dashboard, handlers, user, current: { user }, rushFixture }
})

vi.mock('../auth/authService', () => ({
  authService: new Proxy({}, { get: (_target, name) => mocks.handlers[name] ?? (() => Promise.resolve({})) }),
  isKnownRole: () => true,
  getErrorMessage: (error) => error?.message ?? 'Error',
}))
vi.mock('../auth/useAuth', () => ({ useAuth: () => ({ user: mocks.current.user, isLoading: false, signOut: vi.fn(), updateUser: vi.fn(), updateBranding: vi.fn(), refreshSession: vi.fn() }) }))

async function visible(element) {
  const { container } = render(<MemoryRouter><BrandingProvider><ToastProvider>{element}</ToastProvider></BrandingProvider></MemoryRouter>)
  // Let the mocked requests resolve and the page settle.
  await waitFor(() => expect(container.textContent.length).toBeGreaterThan(40))
  await new Promise((resolve) => setTimeout(resolve, 80))
  return container.textContent
}

const PAGES = [
  ['dashboard (owner)', async () => (await import('../features/dashboard/pages/roles/agency/AgencyDashboard')).AgencyDashboard, 'agency_owner'],
  ['dashboard (client)', async () => (await import('../features/dashboard/pages/roles/agency/AgencyDashboard')).AgencyDashboard, 'agency_client'],
  ['work history (owner)', async () => (await import('../features/history/pages/AgencyWorkHistoryPage')).AgencyWorkHistoryPage, 'agency_owner'],
  ['employees (owner)', async () => (await import('../features/agency/pages/AgencyEmployeesPage')).AgencyEmployeesPage, 'agency_owner'],
  ['employees (client)', async () => (await import('../features/agency/pages/AgencyEmployeesPage')).AgencyEmployeesPage, 'agency_client'],
  ['directory', async () => (await import('../features/agency/pages/AgencyDirectoryPage')).AgencyDirectoryPage, 'agency_owner'],
  ['clients', async () => (await import('../features/agency/pages/AgencyClientsPage')).AgencyClientsPage, 'agency_owner'],
  ['tickets', async () => (await import('../features/agency/pages/AgencyTicketsPage')).AgencyTicketsPage, 'agency_owner'],
  ['projects', async () => (await import('../features/agency/pages/AgencyProjectsPage')).AgencyProjectsPage, 'agency_owner'],
  ['projects (client)', async () => (await import('../features/agency/pages/AgencyProjectsPage')).AgencyProjectsPage, 'agency_client'],
  ['rush requests (owner)', async () => { const { RushRequestsPanel } = await import('../features/queue/components/RushRequestsPanel'); return () => <RushRequestsPanel requests={mocks.rushFixture} isOwner onChanged={() => {}} /> }, 'agency_owner'],
  ['rush requests (client)', async () => { const { RushRequestsPanel } = await import('../features/queue/components/RushRequestsPanel'); return () => <RushRequestsPanel requests={mocks.rushFixture.map((r) => ({ ...r, quote: null }))} isOwner={false} onChanged={() => {}} /> }, 'agency_client'],
  ['urgent help dialog', async () => { const { RushRequestModal } = await import('../features/queue/components/RushRequestModal'); return () => <RushRequestModal assignments={[{ id: 3, employee: { id: 5, name: 'Sam Team' } }]} onClose={() => {}} /> }, 'agency_owner'],
  ['profile (owner)', async () => (await import('../features/auth/pages/ProfilePage')).ProfilePage, 'agency_owner'],
  ['profile (client)', async () => (await import('../features/auth/pages/ProfilePage')).ProfilePage, 'agency_client'],
]

describe('agency-facing copy', () => {
  beforeEach(() => {
    mocks.current.user = mocks.user
  })

  it.each(PAGES)('%s never mentions the platform, admins, other agencies or a shared pool', async (_name, load, role) => {
    mocks.current.user = { ...mocks.user, role }
    mocks.dashboard.role = role
    const Page = await load()

    const text = await visible(<Page />)

    expect(text.length).toBeGreaterThan(40)
    expect(text).not.toMatch(FORBIDDEN)
  })

  it('actually renders the agency\'s own content, so the check above is not passing on an empty page', async () => {
    mocks.current.user = mocks.user
    mocks.dashboard.role = 'agency_owner'
    const { AgencyDashboard } = await import('../features/dashboard/pages/roles/agency/AgencyDashboard')

    const text = await visible(<AgencyDashboard />)

    expect(text).toMatch(/Northwind/)
    expect(text).toMatch(/Needs action/)
    expect(text).toMatch(/Sam Team/)
    expect(screen.queryByText(/Northwind Support commented/)).toBeInTheDocument()
    // Projects as a table with an assignee, the team as a heatmap, and activity that names who acted.
    expect(screen.getByRole('columnheader', { name: 'Assignee' })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Website' })).toHaveAttribute('href', '/agency/projects/2')
    expect(screen.getByRole('table', { name: /Hours booked per person and day/ })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Cara Client moved “Footer”' })).toHaveAttribute('href', '/tickets/NW-7')
    expect(screen.getByText('NW-7')).toBeInTheDocument()
  })

  it('the employees page really renders the team queue and the employee card, so its copy check is not passing on an empty page', async () => {
    mocks.current.user = mocks.user
    const { AgencyEmployeesPage } = await import('../features/agency/pages/AgencyEmployeesPage')

    const text = await visible(<AgencyEmployeesPage />)

    expect(text).toMatch(/Sam Team/)
    expect(text).toMatch(/Today/)
    expect(text).toMatch(/Up next/)
    expect(text).toMatch(/Brochure/)
    expect(text).toMatch(/Request urgent help/)
    const overview = screen.getByRole('region', { name: 'Employee overview' })
    expect(within(overview).getByText('Team members').closest('button')).toHaveTextContent('1')
    expect(within(overview).getByText('Working now').closest('button')).toHaveTextContent('1')
    expect(within(overview).getByText('Waiting').closest('button')).toHaveTextContent('1')
    expect(within(overview).getByText('Open rush requests').closest('button')).toHaveTextContent('1')
  })

  it('the clients page renders agency-wide KPI cards', async () => {
    mocks.current.user = mocks.user
    const { AgencyClientsPage } = await import('../features/agency/pages/AgencyClientsPage')

    await visible(<AgencyClientsPage />)

    const overview = screen.getByRole('region', { name: 'Client overview' })
    expect(within(overview).getByText('All clients').closest('button')).toHaveTextContent('1')
    expect(within(overview).getByText('Active').closest('button')).toHaveTextContent('1')
    expect(within(overview).getByText('With projects').closest('article')).toHaveTextContent('1')
  })

  it('the clients page uses a dropdown for row actions', async () => {
    mocks.current.user = mocks.user
    const { AgencyClientsPage } = await import('../features/agency/pages/AgencyClientsPage')

    await visible(<AgencyClientsPage />)

    fireEvent.click(screen.getByRole('button', { name: 'Actions for Cara Client' }))
    expect(screen.getByRole('menuitem', { name: 'View client' })).toBeInTheDocument()
    expect(screen.getByRole('menuitem', { name: 'Edit client' })).toBeInTheDocument()
  })

  it('the pattern itself catches the words it is meant to catch', () => {
    for (const bad of ['Welcome to Digikon', 'Ask your Administrator', 'a Shared employee', 'another agency', 'the platform team', 'Specialists']) {
      expect(bad).toMatch(FORBIDDEN)
    }
    for (const good of ['Request an employee', 'Northwind Support', 'Team member', 'Your account manager']) {
      expect(good).not.toMatch(FORBIDDEN)
    }
  })
})