import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { addDays, calendarWeeks, draftChanges, ruleText, statusOptions, weekStart, filterTasks, NO_FILTERS, shiftMonth, today, toDraft } from './teamTasks'

const me = { id: 2, name: 'Mo Member', role: 'employee' }
const row = (extra) => ({
  id: 10, list_id: 5, parent_id: null, title: 'Fix the checkout page', status: 'todo', priority: 'normal', kind: null,
  start_date: null, due_date: null, estimate_hours: null, blocked_reason: null, progress: 0, subtasks_total: 0, subtasks_done: 0,
  assignees: [], created_by_id: 1, tags: [], checklist_total: 0, checklist_done: 0, logged_minutes: 0, running: false, permissions: { change_status: true, delete: false, log_time: false, start_timer: false }, subtasks: [], ...extra,
})
const payload = () => ({
  space: {
    id: 3, name: 'Web', description: null, archived: false, standing: 'member',
    members: [{ id: 1, name: 'Lena Lead', is_lead: true, is_active: true }, { id: 2, name: 'Mo Member', is_lead: false, is_active: true }],
    permissions: { manage: false, create_list: false, assign_others: false },
  },
  lists: [{ id: 5, name: 'Company website', archived: false }],
  tasks: [row(), row({ id: 11, title: 'Not mine to move', permissions: { change_status: false, delete: false, log_time: false, start_timer: false } })],
  kinds: [],
})
const api = {
  teamHoursCsvUrl: () => '#',
  teamTasksCsvUrl: (id) => `/export/${id}`,
  getTeamSpace: vi.fn(async () => payload()),
  getTeamPeople: vi.fn(async () => ({ people: [{ id: 1, name: 'Lena Lead' }, { id: 2, name: 'Mo Member' }, { id: 4, name: 'Mia Mate' }] })),
  updateTeamSpace: vi.fn(async () => ({})),
  getTeamSpaces: vi.fn(async () => ({ spaces: [] })),
  getTeamEmployees: vi.fn(async () => ({ employees: [], meta: { total: 0, page: 1, per_page: 50, last_page: 1 }, filters: { departments: [], disciplines: [] } })),
  getTeamTrash: vi.fn(async () => ({ tasks: [], keep_days: 30 })),
  restoreTeamTask: vi.fn(async () => ({})),
  moveTeamTask: vi.fn(async () => ({})),
  getTeamTask: vi.fn(async () => ({ task: { ...row(), description: null, list: { id: 5, name: 'Company website', archived: false }, parent: null, created_by: 'Lena Lead', history: [], time_entries: [], checklist: [{ id: 7, title: 'Test on a phone', done: false }], files: [], comments: [], mentionable: ['Lena Lead'] } })),
  updateTeamChecklistItem: vi.fn(async () => ({})),
  addTeamComment: vi.fn(async () => ({})),
  createTeamTask: vi.fn(async () => ({})),
  updateTeamTask: vi.fn(async () => ({})),
  getTeamDashboard: vi.fn(async () => dashboard()),
  startTeamTimer: vi.fn(async () => ({ stopped: false })),
  logTeamTime: vi.fn(async () => ({})),
  getTeamPerson: vi.fn(async () => ({ person: { id: 4, name: 'Mia Mate' }, period: { key: 'week', from: '2026-11-30', to: '2026-12-06' }, tasks: [], entries: [], total_minutes: 0 })),
}
const dashboard = (extra = {}) => ({
  me: { today_minutes: 90, today_team_minutes: 60, week_minutes: 600, week_team_minutes: 120 }, sees_team: false, can_export: false,
  my_tasks: { overdue: [], today: [row({ space: { id: 3, name: 'Web' }, list_name: 'Company website', permissions: { change_status: true, delete: false, log_time: true, start_timer: true } })], week: [], later: [], none: [] },
  quick_lists: [{ id: 5, name: 'Company website', space: 'Web', assigns_me: true }], working_now: [], progress: [], workload: [],
  hours: { key: 'week', from: '2026-11-30', to: '2026-12-06', total_minutes: 120, people: [], lists: [] }, ...extra,
})
vi.mock('../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))
const signedIn = { user: me }
vi.mock('../../auth/useAuth', () => ({ useAuth: () => signedIn }))
vi.mock('../../components/ui', async (original) => ({ ...(await original()), useToast: () => ({ showToast: () => {} }) }))

const { TeamSpacePage } = await import('./pages/TeamSpacePage')
const { TeamDashboardPage } = await import('./pages/TeamDashboardPage')
const { TeamMyWorkPage } = await import('./pages/TeamMyWorkPage')
const { TeamPeoplePage } = await import('./pages/TeamPeoplePage')
const { TeamHoursPage } = await import('./pages/TeamHoursPage')
const { TeamPersonPage } = await import('./pages/TeamPersonPage')
const { TeamSearch } = await import('./components/TeamSearch')
const { TeamOrgPage } = await import('./pages/TeamOrgPage')
const { TeamInboxPage } = await import('./pages/TeamInboxPage')
const { TeamWorkloadPage } = await import('./pages/TeamWorkloadPage')
const { DepartmentSprints } = await import('./components/DepartmentPlanning')
const { TeamSummary } = await import('./components/TeamSummary')
const { ListStatusesModal } = await import('./components/ListStatusesModal')
const { stepsFor } = await import('./teamTasks')
const { ListModal } = await import('./components/ListModal')
const { SpaceModal } = await import('./components/SpaceModal')
const { MoveTask } = await import('./components/TaskPlanning')
const { NewTaskModal } = await import('./components/NewTaskModal')
const { TrashModal } = await import('./components/TrashModal')

const show = (path = '/team/spaces/3') => render(
  <MemoryRouter initialEntries={[path]}><Routes><Route path="/team/spaces/:id" element={<TeamSpacePage />} /></Routes></MemoryRouter>,
)

describe('a team space', () => {
  beforeEach(() => vi.clearAllMocks())

  it('adds a task in place and offers a member no lead controls', async () => {
    const user = userEvent.setup()
    show()
    await user.type(await screen.findByLabelText('New task'), 'Test on a phone')
    await user.click(screen.getByRole('button', { name: 'Add task' }))
    expect(api.createTeamTask).toHaveBeenCalledWith(5, { title: 'Test on a phone' })
    expect(screen.queryByRole('button', { name: 'New list' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Members' })).not.toBeInTheDocument()
    expect(screen.queryByLabelText('Status of Not mine to move')).not.toBeInTheDocument()
  })

  it('asks what blocks a task before marking it blocked', async () => {
    const user = userEvent.setup()
    show()
    await user.selectOptions(await screen.findByLabelText('Status of Fix the checkout page'), 'blocked')
    expect(api.updateTeamTask).not.toHaveBeenCalled()
    await user.type(screen.getByLabelText(/Blocked by/), 'Waiting for the logo')
    await user.click(screen.getByRole('button', { name: 'Mark blocked' }))
    await waitFor(() => expect(api.updateTeamTask).toHaveBeenCalledWith(10, { status: 'blocked', blocked_reason: 'Waiting for the logo' }))
  })

  it('keeps the rarely used filters out of the way until asked, and clears them in one click', async () => {
    const user = userEvent.setup()
    show()
    await screen.findByLabelText('New task')
    expect(screen.queryByRole('button', { name: 'More actions' })).not.toBeInTheDocument()
    expect(screen.queryByLabelText('Priority')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Clear filters' })).not.toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'More filters' }))
    expect(screen.getByLabelText('Priority')).toBeInTheDocument()
    await user.selectOptions(screen.getByLabelText('Priority'), 'urgent')
    // A filter that is set stays in view, and the button says so.
    await user.click(screen.getByRole('button', { name: 'Fewer filters' }))
    expect(screen.getByLabelText('Priority')).toBeInTheDocument()
    expect(screen.queryByText('Fix the checkout page')).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Clear filters' }))
    expect(await screen.findByText('Fix the checkout page')).toBeInTheDocument()
    expect(screen.queryByLabelText('Priority')).not.toBeInTheDocument()
  })

  it('has quick filters for my tasks and blocked ones', async () => {
    const user = userEvent.setup()
    api.getTeamSpace.mockResolvedValueOnce({
      ...payload(),
      tasks: [
        row({ title: 'My own task', assignees: [{ id: 2, name: 'Mo Member' }] }),
        row({ id: 11, title: 'Someone else’s', assignees: [{ id: 1, name: 'Lena Lead' }] }),
        row({ id: 12, title: 'Stuck', status: 'blocked', blocked_reason: 'Waiting for the logo' }),
      ],
    })
    show()
    await user.click(await screen.findByRole('button', { name: 'Mine' }))
    expect(screen.getByRole('button', { name: 'Mine' })).toHaveAttribute('aria-pressed', 'true')
    expect(screen.queryByText('Someone else’s')).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Mine' }))
    await user.click(screen.getByRole('button', { name: 'Blocked' }))
    expect(screen.getByText('Stuck')).toBeInTheDocument()
    expect(screen.queryByText('My own task')).not.toBeInTheDocument()
  })

  it('opens the task named in the address and lets a member assign only themselves', async () => {
    show('/team/spaces/3?task=10')
    const user = userEvent.setup()
    const box = await screen.findByRole('combobox', { name: 'Assigned to: find a person' })
    expect(box).toHaveAttribute('placeholder', 'Add yourself')
    await user.click(box)
    const offered = within(screen.getByRole('listbox', { name: 'Assigned to: matches' })).queryAllByRole('option').map((option) => option.textContent)
    // Only the person themselves can be offered, whether or not they are already on the task.
    expect(offered.every((name) => name === 'Mo Member (me)')).toBe(true)
    expect(screen.queryByText('Lena Lead', { selector: 'button' })).not.toBeInTheDocument()
  })
})

describe('working together', () => {
  beforeEach(() => vi.clearAllMocks())

  it('shows the board by status and moves a card with its status box', async () => {
    const user = userEvent.setup()
    show('/team/spaces/3?view=board')
    expect(await screen.findByRole('region', { name: 'To do' })).toHaveTextContent('Fix the checkout page')
    expect(screen.getByRole('region', { name: 'Done' })).not.toHaveTextContent('Fix the checkout page')
    expect(screen.queryByLabelText('Status of Not mine to move')).not.toBeInTheDocument()
    await user.selectOptions(screen.getByLabelText('Status of Fix the checkout page'), 'in_review')
    expect(api.updateTeamTask).toHaveBeenCalledWith(10, { status: 'in_review' })
  })

  it('keeps the main controls in view and the rest under Details, with a count on each section', async () => {
    const user = userEvent.setup()
    show('/team/spaces/3?task=10')
    expect(await screen.findByRole('tab', { name: /^Checklist/ })).toHaveTextContent('1')
    expect(screen.getByLabelText('Priority')).toBeInTheDocument()
    expect(screen.getByLabelText('Due date')).toBeInTheDocument()
    expect(screen.queryByLabelText('Estimate (hours)')).not.toBeInTheDocument()
    expect(screen.getByRole('tab', { name: /^Checklist/ })).toHaveTextContent('1')
    await user.click(screen.getByRole('button', { name: 'Details' }))
    expect(screen.getByLabelText('Estimate (hours)')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Hide details' }))
    expect(screen.queryByLabelText('Estimate (hours)')).not.toBeInTheDocument()
  })

  it('ticks a checklist item and mentions someone in a comment', async () => {
    const user = userEvent.setup()
    show('/team/spaces/3?task=10')
    // The sections are tabs, each with its count.
    await user.click(await screen.findByRole('tab', { name: /^Checklist/ }))
    await user.click(await screen.findByRole('checkbox', { name: 'Test on a phone' }))
    expect(api.updateTeamChecklistItem).toHaveBeenCalledWith(7, { done: true })
    await user.click(screen.getByRole('tab', { name: /^Comments/ }))
    await user.type(screen.getByLabelText('New comment'), 'Please check')
    await user.selectOptions(screen.getByLabelText('Mention someone'), 'Lena Lead')
    await user.click(screen.getByRole('button', { name: 'Comment' }))
    expect(api.addTeamComment).toHaveBeenCalledWith(10, 'Please check @Lena Lead')
  })
})

describe('the team dashboard', () => {
  beforeEach(() => vi.clearAllMocks())

  it('lets a member quick add for themselves and start a timer in one click, without the team parts', async () => {
    const user = userEvent.setup()
    render(<MemoryRouter><TeamMyWorkPage /></MemoryRouter>)
    await user.type(await screen.findByLabelText('New task'), 'Write the brief')
    await user.click(screen.getByRole('button', { name: 'Add task' }))
    expect(api.createTeamTask).toHaveBeenCalledWith(5, { title: 'Write the brief', assignee_ids: [2] })
    await user.click(await screen.findByRole('button', { name: 'Start timer on Fix the checkout page' }))
    expect(api.startTeamTimer).toHaveBeenCalledWith(10)
    expect(screen.queryByText('Workload')).not.toBeInTheDocument()
    expect(screen.queryByText('Working now')).not.toBeInTheDocument()
    expect(screen.queryByLabelText('Team summary')).not.toBeInTheDocument()
  })

  it('offers the space’s own steps and keeps the step when a task is moved to one', async () => {
    const user = userEvent.setup()
    const steps = [{ id: 7, name: 'Waiting for client', base: 'in_progress' }]
    api.getTeamDashboard.mockResolvedValueOnce(dashboard({
      my_tasks: { overdue: [], today: [row({ space: { id: 3, name: 'Web', steps }, list_name: 'Company website' })], week: [], later: [], none: [] },
    }))
    render(<MemoryRouter><TeamMyWorkPage /></MemoryRouter>)
    await user.selectOptions(await screen.findByLabelText('Status of Fix the checkout page'), 'in_progress:7')
    expect(api.updateTeamTask).toHaveBeenCalledWith(10, { team_status_id: 7 })
  })

  it('shows the lead and admin a summary, what needs attention and spaces without a lead', async () => {
    const task = row({ id: 12, title: 'Stuck task', status: 'blocked', blocked_reason: 'Waiting for the logo', space: { id: 3, name: 'Web', steps: [] }, list_name: 'Company website' })
    api.getTeamDashboard.mockResolvedValueOnce(dashboard({
      sees_team: true,
      summary: { open: 9, blocked: 1, overdue: 2, due_today: 3, timing_now: 1 },
      attention: { blocked: [task], overdue: [] },
      spaces_without_lead: [{ id: 4, name: 'Ads' }],
      needs_you: { empty_spaces: [{ id: 4, name: 'Ads' }], unassigned_tasks: 2, overloaded: [{ id: 5, name: 'Eli Employee', hours: 50, capacity: 36 }] },
      my_tasks: { overdue: [], today: [], week: [], later: [], none: [] },
    }))
    render(<MemoryRouter><TeamDashboardPage /></MemoryRouter>)
    const summary = await screen.findByLabelText('Team summary')
    expect(summary).toHaveTextContent('Open tasks')
    expect(summary).toHaveTextContent('9')
    // The stuck task is named in Focus now (with what it waits for) and again in the Needs attention list.
    const focus = screen.getByRole('region', { name: 'Focus now' })
    expect(within(focus).getByRole('link', { name: 'Stuck task' })).toHaveAttribute('href', '/team/spaces/3?task=12')
    expect(within(focus).getByText('Waiting for: Waiting for the logo')).toBeInTheDocument()
    expect(screen.getAllByRole('link', { name: 'Stuck task' })).toHaveLength(2)
    expect(screen.getByText('Blocked by: Waiting for the logo')).toBeInTheDocument()
    expect(screen.getByText('1 department has no department lead')).toBeInTheDocument()
    // Work to give out is a step in Focus now, not a set-up problem.
    expect(within(screen.getByRole('region', { name: 'Focus now' })).getByText('2 open tasks have nobody on it')).toBeInTheDocument()
  })

  it('lets a lead approve a task waiting for review, or send it back with a note', async () => {
    const user = userEvent.setup()
    const waiting = (id, title) => row({ id, title, status: 'in_review', space: { id: 3, name: 'Web', steps: [] }, list_name: 'Company website', assignees: [{ id: 2, name: 'Mo Member' }] })
    api.getTeamDashboard.mockResolvedValue(dashboard({
      sees_team: true, summary: { open: 2, blocked: 0, overdue: 0, due_today: 0, timing_now: 0 }, attention: { blocked: [], overdue: [] }, spaces_without_lead: [],
      review: [waiting(20, 'Logo'), waiting(21, 'Banner')], my_tasks: { overdue: [], today: [], week: [], later: [], none: [] },
    }))
    api.addTeamComment.mockClear()
    render(<MemoryRouter><TeamDashboardPage /></MemoryRouter>)
    expect(await screen.findByText('Waiting for my review (2)')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Approve Logo' }))
    await waitFor(() => expect(api.updateTeamTask).toHaveBeenCalledWith(20, { status: 'done' }))

    await user.click(screen.getByRole('button', { name: 'Send back Banner' }))
    // (A task with open subtasks asks first: see the next test.)
    expect(screen.getByRole('button', { name: 'Send back' })).toBeDisabled()
    await user.type(screen.getByLabelText(/What should change/), 'Make it bigger')
    await user.click(screen.getByRole('button', { name: 'Send back' }))
    await waitFor(() => expect(api.updateTeamTask).toHaveBeenCalledWith(21, { status: 'in_progress' }))
    expect(api.addTeamComment).toHaveBeenCalledWith(21, 'Sent back for changes: Make it bigger')
    api.getTeamDashboard.mockImplementation(async () => dashboard())
  })

  it('asks before approving a task that still has open subtasks', async () => {
    const user = userEvent.setup()
    api.updateTeamTask.mockClear()
    const task = row({ id: 30, title: 'Checkout', status: 'in_review', subtasks_total: 2, subtasks_done: 1, space: { id: 3, name: 'Web', steps: [] }, list_name: 'Company website' })
    api.getTeamDashboard.mockResolvedValue(dashboard({
      sees_team: true, summary: { open: 1, blocked: 0, overdue: 0, due_today: 0, timing_now: 0 }, attention: { blocked: [], overdue: [] }, spaces_without_lead: [],
      review: [task], my_tasks: { overdue: [], today: [], week: [], later: [], none: [] },
    }))
    render(<MemoryRouter><TeamDashboardPage /></MemoryRouter>)
    await user.click(await screen.findByRole('button', { name: 'Approve Checkout' }))
    expect(api.updateTeamTask).not.toHaveBeenCalled()
    expect(screen.getByText(/still has 1 open subtask/)).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Approve anyway' }))
    await waitFor(() => expect(api.updateTeamTask).toHaveBeenCalledWith(30, { status: 'done' }))
    api.getTeamDashboard.mockImplementation(async () => dashboard())
  })

  it('does not show an administrator who is not an employee an empty list of their own tasks', async () => {
    api.getTeamDashboard.mockResolvedValueOnce(dashboard({
      me: null, sees_team: true, summary: { open: 0, blocked: 0, overdue: 0, due_today: 0, timing_now: 0 }, attention: { blocked: [], overdue: [] }, spaces_without_lead: [],
      my_tasks: { overdue: [], today: [], week: [], later: [], none: [] },
    }))
    render(<MemoryRouter><TeamDashboardPage /></MemoryRouter>)
    expect(await screen.findByLabelText('Team summary')).toBeInTheDocument()
    expect(screen.queryByText('My tasks')).not.toBeInTheDocument()
    expect(screen.queryByText('Nothing waiting for you')).not.toBeInTheDocument()
  })
})

describe('the team sections', () => {
  beforeEach(() => vi.clearAllMocks())

  it('shows a member the sections without People, and the overview preview of their work', async () => {
    render(<MemoryRouter><TeamDashboardPage /></MemoryRouter>)
    expect(await screen.findByText('Up next for you')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Fix the checkout page' })).toHaveAttribute('href', '/team/spaces/3?task=10')
    const nav = screen.getByRole('navigation', { name: 'Team sections' })
    for (const name of ['Overview', 'My work', 'Departments', 'Hours']) expect(within(nav).getByRole('link', { name })).toBeInTheDocument()
    expect(within(nav).queryByRole('link', { name: 'People' })).not.toBeInTheDocument()
  })

  it('shows a lead the hours by person on Hours', async () => {
    const lead = { sees_team: true, summary: { open: 1, blocked: 0, overdue: 0, due_today: 0, timing_now: 0 }, attention: { blocked: [], overdue: [] }, spaces_without_lead: [], workload: [{ user: { id: 4, name: 'Mia Mate' }, open_tasks: 3, estimated_hours: 5, unestimated: 1 }] }
    api.getTeamDashboard.mockResolvedValue(dashboard({ ...lead, hours: { key: 'week', from: '2026-11-30', to: '2026-12-06', total_minutes: 120, people: [{ user: { id: 4, name: 'Mia Mate' }, minutes: 120 }], lists: [] } }))
    render(<MemoryRouter><TeamHoursPage /></MemoryRouter>)
    expect(await screen.findByText('By person')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Mia Mate' })).toBeInTheDocument()
    api.getTeamDashboard.mockImplementation(async () => dashboard())
  })

  it('lists employees with role, departments and load, and tells a member the page is for leads', async () => {
    api.getTeamEmployees.mockResolvedValueOnce({
      employees: [{ id: 4, name: 'Mia Mate', email: 'mia@x.test', role: 'lead', code: null, headline: 'Designer', discipline: 'design', reports_to: 'Ada Admin', departments: [{ id: 3, name: 'Web', lead: true }], department_count: 4, open_tasks: 3, estimated_hours: 40, capacity_hours: 36, load: 111 }],
      meta: { total: 1, page: 1, per_page: 50, last_page: 1 }, filters: { departments: [{ id: 3, name: 'Web' }], disciplines: ['design'] },
    })
    const view = render(<MemoryRouter><TeamPeoplePage /></MemoryRouter>)
    expect(await screen.findByRole('link', { name: /Mia Mate/ })).toHaveAttribute('href', '/team/people/4')
    expect(within(screen.getByRole('table')).getByText('Lead')).toBeInTheDocument()
    expect(screen.getByText('111%')).toBeInTheDocument()
    expect(screen.getByText('+3')).toBeInTheDocument()
    await userEvent.setup().selectOptions(screen.getByRole('combobox', { name: 'Sort by' }), 'open')
    await waitFor(() => expect(api.getTeamEmployees).toHaveBeenLastCalledWith(expect.objectContaining({ sort: 'open' })))
    view.unmount()
    api.getTeamEmployees.mockRejectedValueOnce(Object.assign(new Error('Forbidden'), { status: 403 }))
    render(<MemoryRouter><TeamPeoplePage /></MemoryRouter>)
    expect(await screen.findByText('Only for department leads')).toBeInTheDocument()
  })
})

describe('a department’s page', () => {
  beforeEach(() => vi.clearAllMocks())

  it('counts tasks by status in a strip and groups the list by status, each group able to fold away', async () => {
    const user = userEvent.setup()
    api.getTeamSpace.mockResolvedValueOnce({
      ...payload(),
      tasks: [row({ title: 'Plan it' }), row({ id: 11, title: 'Build it', status: 'in_progress' }), row({ id: 12, title: 'Stuck', status: 'blocked', blocked_reason: 'Waiting' })],
    })
    show()
    const strip = await screen.findByLabelText('Tasks by status')
    expect(strip).toHaveTextContent('Open3')
    expect(strip).toHaveTextContent('Blocked1')
    expect(screen.getByRole('button', { name: 'To do, 1' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'In progress, 1' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /^Done,/ })).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'To do, 1' }))
    expect(screen.queryByText('Plan it')).not.toBeInTheDocument()
    expect(screen.getByText('Build it')).toBeInTheDocument()
  })
})

describe('a person’s page', () => {
  const open = () => render(<MemoryRouter initialEntries={['/team/people/4']}><Routes><Route path="/team/people/:id" element={<TeamPersonPage />} /></Routes></MemoryRouter>)

  it('offers snapshots and activity to the admin only', async () => {
    const lead = open()
    expect(await screen.findByText('Next tasks')).toBeInTheDocument()
    expect(screen.queryByText('Snapshots and activity')).not.toBeInTheDocument()
    lead.unmount()

    signedIn.user = { id: 1, name: 'Admin', role: 'admin' }
    open()
    expect(await screen.findByRole('link', { name: 'Open their team task records for this period' })).toHaveAttribute('href', '/admin/history?team_person=4&from=2026-11-30&to=2026-12-06')
    signedIn.user = me
  })

  it('shows who the person is and their departments, with the tasks on their own tab', async () => {
    const user = userEvent.setup()
    api.getTeamPerson.mockResolvedValueOnce({
      person: { id: 4, name: 'Mia Mate' }, period: { key: 'week', from: '2026-11-30', to: '2026-12-06' }, tasks: [], entries: [], total_minutes: 0,
      profile: { email: 'mia@x.test', role: 'lead', code: 'E-4', headline: 'Designer', discipline: 'design', capacity_hours: 36, timezone: 'Asia/Karachi', availability: 'available', reports_to: { id: 1, name: 'Ada Admin' }, departments: [{ id: 3, name: 'Web', lead: true }, { id: 5, name: 'Ads', lead: false }] },
    })
    open()
    expect((await screen.findAllByText('Department lead')).length).toBeGreaterThan(0)
    expect(screen.getByText('Designer')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Ada Admin' })).toHaveAttribute('href', '/team/people/1')
    await user.click(screen.getByRole('button', { name: 'Departments' }))
    expect(screen.getByRole('link', { name: /Web/ })).toHaveAttribute('href', '/team/spaces/3')
    await user.click(screen.getByRole('button', { name: 'Tasks' }))
    expect(screen.getByText('No open tasks')).toBeInTheDocument()
  })
})

describe('team task helpers', () => {
  it('hides finished work until asked and finds a task by a subtask holder', () => {
    const tasks = [row({ status: 'done' }), row({ id: 11, subtasks: [row({ id: 12, assignees: [{ id: 2 }] })] })]
    expect(filterTasks(tasks, NO_FILTERS, 2).map((task) => task.id)).toEqual([11])
    expect(filterTasks(tasks, { ...NO_FILTERS, status: 'all', assignee: 'me' }, 2).map((task) => task.id)).toEqual([11])
  })

  it('sends only what changed', () => {
    const before = toDraft(row({ due_date: '2027-01-02' }))
    expect(draftChanges(before, { ...before, due_date: '', estimate_hours: '2.5', tags: 'shop, , urgent fix ' })).toEqual({ due_date: null, estimate_hours: 2.5, tags: ['shop', 'urgent fix'] })
  })
})

describe('planning', () => {
  beforeEach(() => vi.clearAllMocks())

  it('lays a month out in whole weeks starting on Monday', () => {
    const march = calendarWeeks('2027-03')
    expect([march[0], march.at(-1), march.length]).toEqual(['2027-03-01', '2027-04-04', 35])
    expect(calendarWeeks('2027-01')[0]).toBe('2026-12-28')
    expect([shiftMonth('2027-01', -1), shiftMonth('2026-12', 1)]).toEqual(['2026-12', '2027-01'])
  })

  it('shows tasks on their due dates, finished ones too, and opens one', async () => {
    const user = userEvent.setup()
    api.getTeamSpace.mockResolvedValueOnce({ ...payload(), tasks: [row({ due_date: today() }), row({ id: 11, title: 'Finished today', status: 'done', due_date: today() }), row({ id: 12, title: 'Someday' })] })
    show('/team/spaces/3?view=calendar')
    expect(await screen.findByText('2 tasks are due this month. 1 without a due date is not on the calendar.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Someday' })).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Export tasks (CSV)' })).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Finished today' }))
    expect(api.getTeamTask).toHaveBeenCalledWith(11)
    await user.click(screen.getByRole('button', { name: 'Next month' }))
    expect(screen.getByText(/Nothing is due this month/)).toBeInTheDocument()
  })

  it('gives a lead the export and the repeat setting', async () => {
    const user = userEvent.setup()
    const lead = payload()
    lead.space = { ...lead.space, standing: 'lead', permissions: { manage: false, create_list: true, assign_others: true, export: true } }
    api.getTeamSpace.mockResolvedValue(lead)
    const detail = await api.getTeamTask()
    api.getTeamTask.mockResolvedValue({ task: { ...detail.task, due_date: '2027-03-05', repeat_every: null, permissions: { change_status: true, set_repeat: true } } })
    api.updateTeamTask.mockResolvedValueOnce({ task: { ...detail.task, due_date: '2027-03-05', repeat_every: 'weekly' } })
    show('/team/spaces/3?task=10')
    await user.click(await screen.findByRole('button', { name: 'More actions' }))
    expect(screen.getByRole('menuitem', { name: 'Export tasks (CSV)' })).toHaveAttribute('href', '/export/3')
    await user.click(screen.getByRole('button', { name: 'More actions' }))
    await user.click(await screen.findByRole('button', { name: 'Details' }))
    await user.selectOptions(await screen.findByLabelText('Repeats'), 'weekly')
    await user.click(screen.getByRole('button', { name: 'Save changes' }))
    await waitFor(() => expect(api.updateTeamTask).toHaveBeenCalledWith(10, { repeat_every: 'weekly' }))
  })
})

describe('a space\'s own setup', () => {
  beforeEach(() => vi.clearAllMocks())
  const setup = { statuses: [{ id: 4, name: 'Client approval', base: 'in_review' }], fields: [{ id: 2, name: 'Platform', type: 'choice', options: ['WordPress', 'Shopify'] }], templates: [], automations: [] }

  it('puts a step after its status and sends it as a step', () => {
    expect(statusOptions(setup.statuses).map(([value]) => value)).toEqual(['todo', 'in_progress', 'in_review', 'in_review:4', 'blocked', 'done'])
    const before = toDraft(row({ status: 'todo', fields: {} }))
    expect(draftChanges(before, { ...before, status: 'in_review:4', fields: { 2: 'Shopify' } })).toEqual({ team_status_id: 4, fields: { 2: 'Shopify' } })
    expect([weekStart('2027-03-07'), addDays('2027-02-28', 1)]).toEqual(['2027-03-01', '2027-03-01'])
    expect(ruleText({ trigger: 'done', action: 'tell_leads' }, [])).toBe('When a task is done, tell the department leads')
  })

  it('moves a task to a step and edits the space\'s fields', async () => {
    const user = userEvent.setup()
    api.getTeamSpace.mockResolvedValue({ ...payload(), setup })
    show()
    await user.selectOptions(await screen.findByLabelText('Status of Fix the checkout page'), 'Client approval')
    await waitFor(() => expect(api.updateTeamTask).toHaveBeenCalledWith(10, { team_status_id: 4 }))
    await user.click(screen.getByRole('button', { name: 'Fix the checkout page' }))
    await user.click(await screen.findByRole('button', { name: 'Details' }))
    await user.selectOptions(await screen.findByLabelText('Platform'), 'Shopify')
    await user.click(screen.getByRole('button', { name: 'Save changes' }))
    await waitFor(() => expect(api.updateTeamTask).toHaveBeenLastCalledWith(10, { fields: { 2: 'Shopify' } }))
  })

  it('draws dated tasks on the timeline', async () => {
    api.getTeamSpace.mockResolvedValue({ ...payload(), tasks: [row({ due_date: today() }), row({ id: 12, title: 'Someday' })] })
    show('/team/spaces/3?view=timeline')
    expect(await screen.findByText('1 without dates is not on the timeline.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Fix the checkout page' })).toBeInTheDocument()
  })
})

describe('an employee’s progress and attendance', () => {
  beforeEach(() => vi.clearAllMocks())
  const person = (extra = {}) => ({
    person: { id: 4, name: 'Mia Mate' }, period: { key: 'week', from: '2026-11-30', to: '2026-12-06' }, tasks: [], entries: [], total_minutes: 0,
    profile: { email: 'mia@x.test', role: 'member', discipline: 'design', capacity_hours: 36, departments: [] },
    progress: { weeks: Array.from({ length: 8 }, (_, index) => ({ week_start: `2026-10-${String(12 + index).padStart(2, '0')}`, done: index })), done_total: 28, with_due_date: 4, on_time: 3, on_time_rate: 75, recent: [{ id: 9, title: 'Shipped the footer', space_id: 3, space: 'Web', completed_at: '2026-12-01', due_date: '2026-12-02', on_time: true }] },
    ...extra,
  })
  const open = () => render(<MemoryRouter initialEntries={['/team/people/4']}><Routes><Route path="/team/people/:id" element={<TeamPersonPage />} /></Routes></MemoryRouter>)

  it('shows finished work and the on-time rate to a lead, but no attendance or record tabs', async () => {
    const user = userEvent.setup()
    api.getTeamPerson.mockResolvedValueOnce(person())
    open()
    await user.click(await screen.findByRole('button', { name: 'Progress' }))
    expect(screen.getByText('75%')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Shipped the footer' })).toHaveAttribute('href', '/team/spaces/3?task=9')
    expect(screen.queryByRole('button', { name: 'Attendance' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Record' })).not.toBeInTheDocument()
  })

  it('gives the administrator the month of attendance and a link to the employee record', async () => {
    const user = userEvent.setup()
    signedIn.user = { id: 1, name: 'Admin', role: 'admin' }
    api.getTeamPerson.mockResolvedValueOnce(person())
    const month = `${new Date().getFullYear()}-${String(new Date().getMonth() + 1).padStart(2, '0')}`
    api.getAdminAttendanceMonth = vi.fn(async () => ({
      month, employee: { id: 4, name: 'Mia Mate' },
      summary: { present: 12, scheduled_days: 14, late: 2, absent: 1, on_leave: 1, normal_minutes: 5400, target_minutes: 6048 },
      days: [{ date: `${month}-02`, status: 'late', is_future: false, tracked_minutes: 120, record: { check_in_at: '2026-12-02T09:20:00Z', check_out_at: '2026-12-02T17:00:00Z', worked_minutes: 440 } }],
    }))
    open()
    await user.click(await screen.findByRole('button', { name: 'Attendance' }))
    expect(await screen.findByText('Late', { selector: '.ui-badge' })).toBeInTheDocument()
    expect(api.getAdminAttendanceMonth).toHaveBeenCalledWith(4, month)
    await user.click(screen.getByRole('button', { name: 'Record' }))
    expect(screen.getByRole('link', { name: 'Open the full employee record' })).toHaveAttribute('href', '/admin/employees/4')
    signedIn.user = me
  })
})

describe('a department’s people', () => {
  beforeEach(() => vi.clearAllMocks())

  it('shows each member with their role, work and, for an administrator, today’s attendance', async () => {
    api.getTeamRoster = vi.fn(async () => ({
      space: { id: 3, name: 'Web' }, can_see_load: true, can_see_attendance: true, today: '2026-12-04',
      people: [
        { id: 1, name: 'Lena Lead', email: 'l@x.test', role: 'lead', headline: 'Head of web', discipline: 'web', open_tasks: 4, overdue: 1, done_30: 9, other_departments: 2, estimated_hours: 40, capacity_hours: 36, load: 111, attendance_today: 'present' },
        { id: 2, name: 'Mo Member', email: 'm@x.test', role: 'member', headline: null, discipline: 'design', open_tasks: 0, overdue: 0, done_30: 3, other_departments: 0, estimated_hours: 0, capacity_hours: 36, load: 0, attendance_today: null },
      ],
    }))
    const user = userEvent.setup()
    show('/team/spaces/3?view=people')
    expect(await screen.findByText('2 people, 1 department lead, 4 open tasks between them.')).toBeInTheDocument()
    const table = screen.getByRole('table')
    expect(within(table).getByText('Department lead')).toBeInTheDocument()
    expect(within(table).getByText('+2 more departments', { exact: false })).toBeInTheDocument()
    expect(within(table).getByText('111%')).toBeInTheDocument()
    expect(within(table).getByText('At work')).toBeInTheDocument()
    expect(within(table).getByText('Not in yet')).toBeInTheDocument()
    expect(within(table).getByRole('link', { name: /Lena Lead/ })).toHaveAttribute('href', '/team/people/1')
    await user.click(screen.getByRole('button', { name: 'List' }))
    expect(await screen.findByRole('group', { name: 'Quick filters' })).toBeInTheDocument()
  })
})

describe('a big department', () => {
  beforeEach(() => vi.clearAllMocks())

  it('opens with the newest tasks and loads the rest on request', async () => {
    const user = userEvent.setup()
    api.getTeamSpace.mockResolvedValueOnce({ ...payload(), tasks: [row({ id: 30, title: 'Newest one' })], tasks_total: 2, next_cursor: 30 })
    api.getTeamSpace.mockResolvedValueOnce({ ...payload(), tasks: [row({ id: 20, title: 'Older one' })], tasks_total: 2, next_cursor: null })
    show()
    expect(await screen.findByText('Newest one')).toBeInTheDocument()
    expect(screen.getByText(/Showing the newest 1 of 2 tasks/)).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Load more' }))
    expect(await screen.findByText('Older one')).toBeInTheDocument()
    expect(api.getTeamSpace).toHaveBeenLastCalledWith('3', { limit: 200, cursor: 30 })
    expect(screen.queryByText(/Showing the newest/)).not.toBeInTheDocument()
    expect(screen.getByText('Newest one')).toBeInTheDocument()
  })
})

describe('grouping the list', () => {
  beforeEach(() => vi.clearAllMocks())

  it('regroups the tasks by who holds them', async () => {
    const user = userEvent.setup()
    show()
    await screen.findByText('Fix the checkout page')
    expect(screen.getByRole('button', { name: /^To do,/ })).toBeInTheDocument()
    await user.selectOptions(screen.getByRole('combobox', { name: 'Group by' }), 'assignee')
    expect(screen.queryByRole('button', { name: /^To do,/ })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: /^Unassigned,|^Mo Member,|^Lena Lead,/ })).toBeInTheDocument()
  })
})

describe('creating a list', () => {
  beforeEach(() => vi.clearAllMocks())

  it('asks for purpose, owner and target date as well as a name', async () => {
    const user = userEvent.setup()
    const onSubmit = vi.fn(async () => {})
    render(<ListModal members={[{ id: 2, name: 'Mo Member', is_active: true }]} onSubmit={onSubmit} onClose={() => {}} />)
    expect(screen.getByRole('button', { name: 'Create list' })).toBeDisabled()
    await user.type(screen.getByLabelText(/List name/), 'Meta Ads')
    await user.type(screen.getByLabelText('What is this list for?'), 'Spring sale campaigns')
    await user.selectOptions(screen.getByLabelText('Owner'), '2')
    await user.click(screen.getByRole('radio', { name: '#6b46c1' }))
    await user.click(screen.getByRole('button', { name: 'Create list' }))
    expect(onSubmit).toHaveBeenCalledWith({ name: 'Meta Ads', description: 'Spring sale campaigns', color: '#6b46c1', owner_id: 2, due_date: null })
  })

  it('shows the lists as tabs with what the chosen one is for', async () => {
    api.getTeamSpace.mockResolvedValueOnce({ ...payload(), lists: [{ id: 5, name: 'Company website', archived: false, description: 'Rebuild the marketing site', color: '#2b6cb0', owner_id: 1, due_date: '2026-12-31' }] })
    show()
    await screen.findByText('Fix the checkout page')
    expect(screen.getByRole('button', { name: /^Company website/ })).toBeInTheDocument()
    await userEvent.setup().click(screen.getByRole('button', { name: /^Company website/ }))
    expect(await screen.findByText('Rebuild the marketing site')).toBeInTheDocument()
  })
})

describe('a list\'s own statuses', () => {
  it('offers a list-only step to that list\'s tasks and not to others', () => {
    const steps = [{ id: 1, name: 'Client approval', base: 'in_review', team_list_id: null }, { id: 2, name: 'Creative review', base: 'in_review', team_list_id: 5 }]
    expect(stepsFor(steps, 5).map((step) => step.name)).toEqual(['Client approval', 'Creative review'])
    expect(stepsFor(steps, 6).map((step) => step.name)).toEqual(['Client approval'])
  })

  it('adds a status to the chosen list', async () => {
    const user = userEvent.setup()
    api.addTeamStatus = vi.fn(async () => ({}))
    render(<ListStatusesModal list={{ id: 5, name: 'Company website' }} spaceId={3} steps={[]} onChanged={() => {}} onClose={() => {}} />)
    await user.type(screen.getByLabelText(/New status/), 'Creative review')
    await user.selectOptions(screen.getByLabelText('Counts as'), 'in_review')
    await user.click(screen.getByRole('button', { name: 'Add status' }))
    expect(api.addTeamStatus).toHaveBeenCalledWith(3, { name: 'Creative review', base: 'in_review', team_list_id: 5 })
  })
})

describe('the summary', () => {
  it('shows the week, the status ring and the latest activity', () => {
    const summary = {
      week: { completed: 2, updated: 5, created: 3, due_soon: 1 }, total: 4, overdue: 1,
      statuses: [{ key: 'todo', count: 3 }, { key: 'in_progress', count: 1 }, { key: 'in_review', count: 0 }, { key: 'blocked', count: 0 }, { key: 'done', count: 0 }],
      priorities: [{ key: 'urgent', count: 1 }, { key: 'high', count: 0 }, { key: 'normal', count: 3 }, { key: 'low', count: 0 }],
      kinds: [{ name: 'Ads', count: 4 }], load: [{ id: 2, name: 'Mo Member', open: 4 }],
      activity: [{ id: 1, actor: 'Lena Lead', what: 'created', task: 'Fix checkout', task_id: 9, space_id: 3, at: new Date().toISOString() }],
    }
    render(<MemoryRouter><TeamSummary summary={summary} /></MemoryRouter>)
    expect(screen.getByRole('img', { name: '4 tasks' })).toBeInTheDocument()
    expect(screen.getByText('Fix checkout')).toHaveAttribute('href', '/team/spaces/3?task=9')
    expect(screen.getByText('Mo Member')).toBeInTheDocument()
    expect(screen.getByLabelText('The last 7 days')).toHaveTextContent('Completed')
  })
})

describe('the org chart', () => {
  it('shows departments with their lead first and folds long member lists', async () => {
    const user = userEvent.setup()
    const people = Array.from({ length: 9 }, (_, index) => ({ id: 10 + index, name: `Member ${index + 1}`, is_lead: false, headline: 'Designer' }))
    api.getTeamOrg = vi.fn(async () => ({ administrators: [{ id: 1, name: 'Ada Admin' }], departments: [{ id: 3, name: 'Marketing', people: [{ id: 2, name: 'Ali Lead', is_lead: true, headline: null }, ...people] }] }))
    render(<MemoryRouter><TeamOrgPage /></MemoryRouter>)
    const branch = await screen.findByRole('article', { name: 'Marketing' })
    expect(within(branch).getByText('Department lead')).toBeInTheDocument()
    expect(screen.getByText(/Administrators: Ada Admin/)).toBeInTheDocument()
    expect(within(branch).queryByText('Member 9')).not.toBeInTheDocument()
    await user.click(within(branch).getByRole('button', { name: 'Show all 9' }))
    expect(within(branch).getByText('Member 9')).toBeInTheDocument()
  })

  it('shows the running sprint with its progress and lets a lead finish it, moving what is left on', async () => {
    const user = userEvent.setup()
    const task = (id, title, status, sprint) => row({ id, title, status, sprint_id: sprint, assignees: [] })
    api.getTeamPlanning = vi.fn(async () => ({
      can_plan: true,
      goals: [],
      sprints: [
        { id: 1, name: 'Sprint 1', goal: 'Ship the form', status: 'active', start_date: '2026-12-01', end_date: '2026-12-14', total: 2, done: 1, hours: 4 },
        { id: 2, name: 'Sprint 2', goal: null, status: 'planned', start_date: '2026-12-15', end_date: '2026-12-28', total: 0, done: 0, hours: 0 },
      ],
    }))
    api.completeTeamSprint = vi.fn(async () => ({}))
    const space = { id: 3, name: 'Web', members: [] }
    render(<MemoryRouter><DepartmentSprints space={space} tasks={[task(1, 'Done one', 'done', 1), task(2, 'Left over', 'todo', 1), task(3, 'In backlog', 'todo', null)]} onOpen={() => {}} onChanged={() => {}} /></MemoryRouter>)
    const running = await screen.findByRole('article', { name: 'Running sprint Sprint 1' })
    expect(within(running).getByText('1 of 2 done · 50%')).toBeInTheDocument()
    expect(within(running).getByText('Ship the form')).toBeInTheDocument()
    expect(within(screen.getByRole('article', { name: 'Backlog' })).getByText('In backlog')).toBeInTheDocument()
    await user.click(within(running).getByRole('button', { name: 'Finish sprint' }))
    const dialog = await screen.findByRole('dialog')
    await user.click(within(dialog).getByRole('button', { name: 'Finish sprint' }))
    expect(api.completeTeamSprint).toHaveBeenCalledWith(1, 2)
  })

  it('ranks people from free to full, with the over-planned person shown as over', async () => {
    api.getTeamDashboard.mockResolvedValueOnce(dashboard({
      sees_team: true,
      workload: [
        { user: { id: 2, name: 'Calm Person' }, open_tasks: 1, estimated_hours: 9, unestimated: 0, capacity_hours: 36 },
        { user: { id: 3, name: 'Busy Person' }, open_tasks: 6, estimated_hours: 50, unestimated: 2, capacity_hours: 36 },
      ],
    }))
    render(<MemoryRouter><TeamWorkloadPage /></MemoryRouter>)
    // It opens on today; the week is one click away.
    expect(await screen.findByText('Team today')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('tab', { name: 'Whole week' }))
    const bars = await screen.findAllByRole('progressbar')
    expect(bars[0]).toHaveAttribute('aria-label', 'Calm Person load')
    expect(bars[1]).toHaveAttribute('aria-label', 'Busy Person load')
    expect(bars[1]).toHaveAttribute('aria-valuenow', '139')
    expect(screen.getByText(/2 without an estimate/)).toBeInTheDocument()
  })

  it('sends the role chosen on a new task with the assignee', async () => {
    const user = userEvent.setup()
    api.createTeamTask.mockResolvedValue({ task: { id: 99 } })
    const here = [{ id: 5, name: 'Website' }]
    const crew = [{ id: 1, name: 'Lena Lead' }, { id: 2, name: 'Mo Member' }]
    render(<NewTaskModal lists={here} defaultListId={5} people={crew} userId={1} canAssignOthers kinds={[]} onClose={() => {}} onCreated={() => {}} />)
    await user.type(screen.getByLabelText(/Title/), 'Build the form')
    await user.selectOptions(screen.getByLabelText('Assign to'), '2')
    await user.type(screen.getByLabelText('Their role on this task'), 'Frontend developer')
    await user.click(screen.getByRole('button', { name: 'Create task' }))
    expect(api.createTeamTask).toHaveBeenLastCalledWith(5, expect.objectContaining({ assignee_ids: [2], assignee_roles: { 2: 'Frontend developer' } }))
  })

  it('sends only the roles that changed on a task', () => {
    const before = { status: 'todo', assignee_ids: [2, 3], assignee_roles: { 2: 'Designer', 3: '' } }
    expect(draftChanges(before, { ...before, assignee_roles: { 2: 'Designer', 3: 'QA tester' } }).assignee_roles).toEqual({ 3: 'QA tester' })
    expect(draftChanges(before, { ...before, assignee_roles: { 2: 'Designer', 3: '' } }).assignee_roles).toBeUndefined()
  })

  it('lists inbox items, marks one read when opened and can mark everything read', async () => {
    const user = userEvent.setup()
    const items = [
      { id: 'a1', kind: 'mention', title: 'Ali mentioned you', body: 'Please check the copy', actor: 'Ali', url: '/team/spaces/3', read: false, at: new Date().toISOString() },
      { id: 'b2', kind: 'assigned', title: 'You were assigned a task', body: 'Design homepage', actor: 'Admin', url: '/team/spaces/3', read: true, at: new Date().toISOString() },
    ]
    api.getTeamInbox = vi.fn(async () => ({ items, unread: 1 }))
    api.markNotificationRead = vi.fn(async () => ({}))
    api.readAllTeamInbox = vi.fn(async () => ({ unread: 0 }))
    render(<MemoryRouter><TeamInboxPage /></MemoryRouter>)
    expect(await screen.findByText('Ali mentioned you')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: /Ali mentioned you/ }))
    expect(api.markNotificationRead).toHaveBeenCalledWith('a1')
    await user.click(screen.getByRole('button', { name: 'Mentions' }))
    expect(api.getTeamInbox).toHaveBeenCalledWith('mentions')
    await user.click(screen.getByRole('button', { name: /Mark all as read/ }))
    expect(api.readAllTeamInbox).toHaveBeenCalled()
  })
})

describe('the search box', () => {
  beforeEach(() => vi.clearAllMocks())

  it('finds departments, people and tasks once two letters are typed', async () => {
    const user = userEvent.setup()
    api.searchTeam = vi.fn(async () => ({
      departments: [{ id: 3, name: 'Web' }],
      people: [{ id: 4, name: 'Mia Mate', email: 'mia@example.test' }],
      tasks: [{ id: 9, title: 'Fix checkout', space_id: 3, space: 'Web', status: 'todo' }],
    }))
    render(<MemoryRouter><TeamSearch open onClose={() => {}} /></MemoryRouter>)
    expect(screen.getByText('Type at least two letters.')).toBeInTheDocument()
    await user.type(screen.getByRole('searchbox'), 'we')
    expect(await screen.findByText('Fix checkout')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Web' })).toHaveAttribute('href', '/team/spaces/3')
    expect(screen.getByRole('link', { name: /Mia Mate/ })).toHaveAttribute('href', '/team/people/4')
    expect(api.searchTeam).toHaveBeenCalledWith('we')
  })
})

describe('taking someone out of a space', () => {
  beforeEach(() => vi.clearAllMocks())

  it('offers to hand their open tasks to someone who stays, and sends the choice', async () => {
    const user = userEvent.setup()
    const space = { ...payload().space, members: [{ id: 1, name: 'Lena Lead', is_lead: true }, { id: 2, name: 'Mo Member', is_lead: false }] }
    render(<SpaceModal space={space} onClose={() => {}} onSaved={() => {}} />)

    await screen.findByLabelText('Mo Member is department lead')
    expect(screen.queryByLabelText(/Give the open tasks/)).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Remove Mo Member' }))
    await user.selectOptions(screen.getByLabelText(/Give the open tasks of Mo Member to/), '1')
    await user.click(screen.getByRole('button', { name: 'Save department' }))

    await waitFor(() => expect(api.updateTeamSpace).toHaveBeenCalledWith(3, expect.objectContaining({ members: [{ user_id: 1, is_lead: true }], hand_over_to: 1 })))
  })
})

describe('the trash of a space', () => {
  beforeEach(() => vi.clearAllMocks())

  it('lists what was deleted and brings a task back, but not into an archived list', async () => {
    const user = userEvent.setup()
    const restored = vi.fn()
    api.getTeamTrash.mockResolvedValue({ keep_days: 30, tasks: [
      { id: 10, title: 'Fix the checkout page', list: 'Company website', list_archived: false, parent: null, subtasks: 1, deleted_by: 'Lena Lead', deleted_at: '2026-12-01T10:00:00Z' },
      { id: 11, title: 'Old banner', list: 'Archived list', list_archived: true, parent: null, subtasks: 0, deleted_by: null, deleted_at: '2026-12-01T10:00:00Z' },
    ] })
    render(<TrashModal space={payload().space} onClose={() => {}} onRestored={restored} />)

    expect(await screen.findByText(/stay here for 30 days/)).toBeInTheDocument()
    expect(screen.getByText(/1 subtask/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Restore Old banner' })).toBeDisabled()
    await user.click(screen.getByRole('button', { name: 'Restore Fix the checkout page' }))

    await waitFor(() => expect(api.restoreTeamTask).toHaveBeenCalledWith(10))
    await waitFor(() => expect(restored).toHaveBeenCalled())
  })

  it('shows the Deleted tasks entry only where the space allows it', async () => {
    const user = userEvent.setup()
    api.getTeamSpace.mockResolvedValue({ ...payload(), space: { ...payload().space, permissions: { ...payload().space.permissions, trash: true, export: true } } })
    show()
    await user.click(await screen.findByRole('button', { name: 'More actions' }))
    expect(await screen.findByRole('menuitem', { name: 'Deleted tasks' })).toBeInTheDocument()
  })
})

describe('adding a task with its details', () => {
  beforeEach(() => vi.clearAllMocks())
  const lists = [{ id: 5, name: 'Company website' }, { id: 6, name: 'Shop' }]
  const people = [{ id: 1, name: 'Lena Lead' }, { id: 2, name: 'Mo Member' }]

  it('sends the title, the list, the person, the priority and the dates, and tells the page', async () => {
    const user = userEvent.setup()
    const created = vi.fn()
    api.createTeamTask.mockResolvedValue({ task: { id: 99 } })
    render(<NewTaskModal lists={lists} defaultListId={5} people={people} userId={1} canAssignOthers kinds={[]} onClose={() => {}} onCreated={created} />)

    expect(screen.getByRole('button', { name: 'Create task' })).toBeDisabled()
    await user.type(screen.getByLabelText(/Title/), 'Redo the footer')
    await user.selectOptions(screen.getByLabelText('List'), '6')
    await user.selectOptions(screen.getByLabelText('Assign to'), '2')
    await user.selectOptions(screen.getByLabelText('Priority'), 'high')
    await user.type(screen.getByLabelText('Due date'), '2026-12-20')
    await user.type(screen.getByLabelText('Description'), 'Match the new logo')
    await user.click(screen.getByRole('button', { name: 'Create task' }))

    await waitFor(() => expect(api.createTeamTask).toHaveBeenCalledWith(6, { title: 'Redo the footer', priority: 'high', assignee_ids: [2], due_date: '2026-12-20', description: 'Match the new logo' }))
    await waitFor(() => expect(created).toHaveBeenCalledWith({ id: 99 }, 'Redo the footer'))
  })

  it('lets a member give the task only to themselves, and refuses a due date before the start', async () => {
    const user = userEvent.setup()
    render(<NewTaskModal lists={lists} defaultListId={5} people={people} userId={2} canAssignOthers={false} onClose={() => {}} onCreated={() => {}} />)

    const options = within(screen.getByLabelText('Assign to')).getAllByRole('option').map((option) => option.textContent)
    expect(options).toEqual(['Mo Member (me)'])
    await user.type(screen.getByLabelText(/Title/), 'Mine')
    await user.type(screen.getByLabelText('Start date'), '2026-12-20')
    await user.type(screen.getByLabelText('Due date'), '2026-12-10')
    expect(screen.getByText('The due date is before the start date.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Create task' })).toBeDisabled()
  })
})

describe('the space dialog', () => {
  beforeEach(() => vi.clearAllMocks())

  it('counts members and leads, warns when nobody leads, and finds a person', async () => {
    const user = userEvent.setup()
    const everyone = ['Ann', 'Ben', 'Cy', 'Di', 'Ed', 'Flo', 'Gus'].map((name, index) => ({ id: index + 10, name }))
    // The server does the searching: only the matches come back.
    api.getTeamPeople.mockImplementation(async ({ q } = {}) => ({ people: everyone.filter((person) => person.name.toLowerCase().includes((q ?? '').toLowerCase())) }))
    render(<SpaceModal onClose={() => {}} onSaved={() => {}} />)

    expect(screen.getByText(/0 members, 0 department leads/)).toBeInTheDocument()
    expect(screen.queryByText(/Nobody leads this department yet/)).not.toBeInTheDocument()
    const box = screen.getByRole('combobox', { name: 'Add people: find a person' })
    await user.type(box, 'an')
    await user.click(await screen.findByRole('button', { name: 'Ann' }))
    expect(screen.getByText(/1 member, 0 department leads/)).toBeInTheDocument()
    expect(screen.getByText(/Nobody leads this department yet/)).toBeInTheDocument()
    await user.click(screen.getByLabelText('Ann is department lead'))
    expect(screen.queryByText(/Nobody leads this department yet/)).not.toBeInTheDocument()

    await user.type(box, 'gu')
    expect(await screen.findByRole('button', { name: 'Gus' })).toBeInTheDocument()
    expect(api.getTeamPeople).toHaveBeenLastCalledWith({ q: 'gu', limit: 20 })
    expect(screen.queryByRole('button', { name: 'Ben' })).not.toBeInTheDocument()
    expect(screen.getByLabelText('Ann is department lead'), 'a chosen person stays listed while searching').toBeInTheDocument()
  })
})

describe('moving a task to another space', () => {
  beforeEach(() => vi.clearAllMocks())

  it('offers only the other spaces the person leads, then a list, and moves the task', async () => {
    const user = userEvent.setup()
    const moved = vi.fn()
    api.getTeamSpaces.mockResolvedValue({ spaces: [
      { id: 3, name: 'Web', standing: 'lead', archived: false },
      { id: 4, name: 'Ads', standing: 'lead', archived: false },
      { id: 6, name: 'Company', standing: 'member', archived: false },
      { id: 7, name: 'Old', standing: 'admin', archived: true },
    ] })
    api.getTeamSpace.mockResolvedValue({ ...payload(), lists: [{ id: 9, name: 'Campaigns', archived: false }, { id: 10, name: 'Gone', archived: true }] })
    render(<MoveTask task={{ id: 10 }} spaceId={3} onMoved={moved} />)

    await user.click(screen.getByRole('button', { name: 'Move to another department' }))
    const space = await screen.findByLabelText('Move to department')
    await waitFor(() => expect(within(space).getAllByRole('option').map((option) => option.textContent)).toEqual(['Choose a department', 'Ads']))
    await user.selectOptions(space, '4')
    await user.selectOptions(await screen.findByLabelText('List'), '9')
    expect(screen.queryByRole('option', { name: 'Gone' })).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Move task' }))

    await waitFor(() => expect(api.moveTeamTask).toHaveBeenCalledWith(10, 9))
    await waitFor(() => expect(moved).toHaveBeenCalled())
  })
})
