import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ToastProvider } from '../../components/ui'

const me = { id: 1, name: 'Lena Lead', role: 'employee' }
const api = vi.hoisted(() => ({
  getTeamDashboard: vi.fn(), getTeamTasks: vi.fn(), getTeamSidebar: vi.fn(), getTeamSpace: vi.fn(), createTeamTask: vi.fn(), checkTeamAssignment: vi.fn(async () => ({ people: [] })),
  getTeamAssistant: vi.fn(async () => ({ enabled: false })), createTeamSpace: vi.fn(), getTeamPeople: vi.fn(async () => ({ people: [] })), createTeamList: vi.fn(), shiftTeamWork: vi.fn(),
}))
vi.mock('../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))
vi.mock('../../auth/useAuth', () => ({ useAuth: () => ({ user: me }) }))

const { TeamDashboardPage } = await import('./pages/TeamDashboardPage')
const { TeamTasksPage } = await import('./pages/TeamTasksPage')
const { TeamAssignPage } = await import('./pages/TeamAssignPage')
const { TeamWorkloadPage } = await import('./pages/TeamWorkloadPage')
const { loadOf } = await import('./teamTasks')

function Where() {
  const location = useLocation()
  return <output aria-label="Address">{location.pathname}{location.search}</output>
}
const open = (node, at = '/') => render(
  <MemoryRouter initialEntries={[at]}><ToastProvider><Routes><Route path="*" element={<>{node}<Where /></>} /></Routes></ToastProvider></MemoryRouter>,
)
const task = (extra) => ({ id: 10, title: 'Fix the footer', status: 'todo', step: null, priority: 'normal', due_date: null, blocked_reason: null, assignees: [], space: { id: 3, name: 'Web' }, list_name: 'Site', ...extra })
const counts = { open: 2, due_today: 0, overdue: 1, in_review: 0, blocked: 1, unassigned: 1, done: 4, all: 6 }
const workload = [
  { user: { id: 2, name: 'Busy Bee' }, open_tasks: 5, estimated_hours: 40, unestimated: 0, capacity_hours: 36, days_off: 0 },
  { user: { id: 3, name: 'Calm Cat' }, open_tasks: 1, estimated_hours: 6, unestimated: 2, capacity_hours: 36, days_off: 0 },
  { user: { id: 4, name: 'Near Newt' }, open_tasks: 3, estimated_hours: 30, unestimated: 0, capacity_hours: 36, days_off: 0 },
]
const dashboard = (extra = {}) => ({
  me: null, sees_team: true, can_export: false, my_tasks: { overdue: [], today: [], week: [], later: [], none: [] }, quick_lists: [], working_now: [], progress: [],
  summary: { open: 7, in_review: 2, blocked: 1, overdue: 3, due_today: 1, timing_now: 0, over_capacity: 1, capacity_hours: 108, planned_hours: 76, free_hours: 36, overload_hours: 4 },
  attention: { blocked: [], overdue: [] }, review: [], spaces_without_lead: [], needs_you: null, departments: { total: 1, top: [] }, workload,
  hours: { key: 'week', from: '', to: '', total_minutes: 0, people: [], lists: [] }, ...extra,
})

describe('Team pages', () => {
  beforeEach(() => {
    Object.values(api).forEach((fn) => fn.mockClear())
    api.getTeamDashboard.mockResolvedValue(dashboard())
  })

  it('shows hours left and overload on Home, and every summary card opens its list', async () => {
    const user = userEvent.setup()
    open(<TeamDashboardPage />, '/team')
    const capacity = await screen.findByRole('link', { name: /Workload: 1 over capacity, 36 h left, 4 h overload/ })
    expect(within(capacity).getByText('Hours left').nextSibling).toHaveTextContent('36 h')
    expect(within(capacity).getByText('Overload').nextSibling).toHaveTextContent('4 h')
    expect(screen.getByRole('link', { name: 'Overdue: 3' })).toHaveAttribute('href', '/team/tasks?view=overdue&led=1')
    await user.click(screen.getByRole('link', { name: 'Blocked: 1' }))
    expect(screen.getByRole('status', { name: 'Address' })).toHaveTextContent('/team/tasks?view=blocked&led=1')
  })

  it('shows today only on Home: hours to work today, logged, left, and who is timing', async () => {
    const user = userEvent.setup()
    api.getTeamDashboard.mockResolvedValue(dashboard({ workload: [
      { ...workload[0], today_hours: 6, today_minutes: 90, due_today: 1, working_on: { task: { id: 10, title: 'Fix the footer' }, space: { id: 3, name: 'Web' }, started_at: null } },
      { ...workload[1], today_hours: 6, today_minutes: 0, due_today: 2, working_on: null },
      { ...workload[2], today_hours: 6, today_minutes: 360, working_on: null },
      { ...workload[2], user: { id: 9, name: 'Resting Rob' }, today_hours: 0, today_minutes: 0, working_on: null },
    ] }))
    open(<TeamDashboardPage />, '/team')
    const panel = (await screen.findByText('Team today')).closest('.ui-card')
    expect(within(panel).getByRole('tab', { name: 'Working now 1' })).toHaveAttribute('aria-selected', 'true')
    expect(within(panel).getByRole('link', { name: 'Fix the footer' })).toHaveAttribute('href', '/team/spaces/3?task=10')
    // 18 h can be worked today by the three who are in; 7.5 h is logged.
    const sum = within(panel).getByLabelText('Today in hours')
    expect(within(sum).getByText('Can work').nextSibling).toHaveTextContent('18 h')
    expect(within(sum).getByText('Logged').nextSibling).toHaveTextContent('7.5 h')
    expect(within(sum).getByText('Left').nextSibling).toHaveTextContent('10.5 h')
    expect(within(panel).getByText('1 timing now · 1 task due today · 1 off')).toBeInTheDocument()

    await user.click(within(panel).getByRole('tab', { name: 'Has time today 1' }))
    expect(within(panel).getByText('Calm Cat')).toBeInTheDocument()
    expect(within(panel).getByText('6 h left')).toBeInTheDocument()
    expect(within(panel).getByText('Nothing logged yet of 6 h · 2 due today')).toBeInTheDocument()
    await user.click(within(panel).getByRole('tab', { name: 'Day full 1' }))
    expect(within(panel).getByText('Near Newt')).toBeInTheDocument()
    await user.click(within(panel).getByRole('tab', { name: 'Off today 1' }))
    expect(within(panel).getByText('Not working today')).toBeInTheDocument()
  })

  it('lists tasks across departments with a count per tab, and filters through the address', async () => {
    const user = userEvent.setup()
    api.getTeamTasks.mockResolvedValue({ view: 'open', tasks: [task(), task({ id: 11, title: 'Stuck banner', status: 'blocked', blocked_reason: 'Waiting for copy', assignees: [{ id: 2, name: 'Busy Bee' }] })], counts, meta: { total: 2, page: 1, last_page: 1 }, departments: [{ id: 3, name: 'Web' }, { id: 4, name: 'Ads' }], people: [{ id: 2, name: 'Busy Bee' }], assignable: {} })
    open(<TeamTasksPage />, '/team/tasks?led=1')

    expect(await screen.findByRole('link', { name: 'Stuck banner' })).toHaveAttribute('href', '/team/spaces/3?task=11')
    expect(screen.getByText('Blocked by: Waiting for copy')).toBeInTheDocument()
    expect(screen.getByRole('tab', { name: 'Overdue 1' })).toBeInTheDocument()
    expect(api.getTeamTasks).toHaveBeenLastCalledWith({ led: '1' })

    await user.click(screen.getByRole('tab', { name: 'Unassigned 1' }))
    expect(api.getTeamTasks).toHaveBeenLastCalledWith({ led: '1', view: 'unassigned' })
    await user.selectOptions(screen.getByRole('combobox', { name: 'Department' }), '4')
    expect(api.getTeamTasks).toHaveBeenLastCalledWith({ led: '1', view: 'unassigned', space: '4' })
    await user.click(screen.getByRole('button', { name: 'Show all my departments' }))
    expect(api.getTeamTasks).toHaveBeenLastCalledWith({ view: 'unassigned', space: '4' })
  })

  it('assigns a task from its own page, showing who has room', async () => {
    const user = userEvent.setup()
    api.getTeamSidebar.mockResolvedValue({ departments: [{ id: 3, name: 'Web', archived: false }, { id: 4, name: 'Ads', archived: false }] })
    api.getTeamSpace.mockResolvedValue({
      space: { id: 3, name: 'Web', members: [{ id: 1, name: 'Lena Lead', is_active: true }, { id: 2, name: 'Busy Bee', is_active: true }, { id: 3, name: 'Calm Cat', is_active: true }], permissions: { assign_others: true, create_list: true }, assignable_ids: [1, 2, 3] },
      lists: [{ id: 5, name: 'Site', archived: false }], kinds: [], tasks: [],
    })
    api.createTeamTask.mockResolvedValue({ task: { id: 77 } })
    open(<TeamAssignPage />, '/team/assign?to=3')

    await user.selectOptions(await screen.findByRole('combobox', { name: 'Department' }), '3')
    expect(api.getTeamSpace).toHaveBeenCalledWith(3, { limit: 1 })
    expect(await screen.findByRole('option', { name: 'Calm Cat · 30 h free' })).toBeInTheDocument()
    expect(screen.getByRole('combobox', { name: 'Assign to' })).toHaveValue('3')
    expect(within(screen.getByText('Who has room').closest('.ui-card')).getAllByText(/free|over/)[0]).toHaveTextContent('30 h free')

    await user.type(screen.getByRole('textbox', { name: /Title/ }), 'New banner')
    await user.click(screen.getByRole('button', { name: 'Assign task' }))
    expect(api.createTeamTask).toHaveBeenCalledWith(5, expect.objectContaining({ title: 'New banner', assignee_ids: [3] }))
    expect(await screen.findByRole('link', { name: 'Open the task' })).toHaveAttribute('href', '/team/spaces/3?task=77')
  })

  it('groups the workload into over, nearly full and has room, with hours free and over', async () => {
    const user = userEvent.setup()
    open(<TeamWorkloadPage />, '/team/workload')
    await user.click(await screen.findByRole('tab', { name: 'Whole week' }))
    const over = await screen.findByRole('region', { name: 'Over their week' })
    expect(within(over).getByText('Busy Bee')).toBeInTheDocument()
    expect(within(over).getByText('4 h over')).toBeInTheDocument()
    expect(within(screen.getByRole('region', { name: 'Has room' })).getByText('30 h free')).toBeInTheDocument()
    expect(within(screen.getByRole('region', { name: 'Nearly full' })).getByText('Near Newt')).toBeInTheDocument()
    expect(screen.getByText('Hours left').nextSibling).toHaveTextContent('36 h')
    expect(screen.getByText('Overload').nextSibling).toHaveTextContent('4 h')
    expect(screen.getByRole('link', { name: '5 open tasks' })).toHaveAttribute('href', '/team/tasks?assignee=2&led=1')
    // Nobody over their week is offered more work.
    expect(within(over).queryByRole('link', { name: 'Assign' })).not.toBeInTheDocument()

    await user.click(screen.getByRole('tab', { name: 'Has room 1' }))
    expect(within(screen.getByRole('region', { name: 'Has room' })).queryByText('Busy Bee')).not.toBeInTheDocument()
  })

  it('suggests moving the overload to whoever has the most room, and lists free to full', async () => {
    const user = userEvent.setup()
    api.getTeamDashboard.mockResolvedValue(dashboard({ workload: [...workload, { user: { id: 5, name: 'Ace Ant' }, open_tasks: 2, estimated_hours: 20, unestimated: 0, capacity_hours: 36, days_off: 0 }] }))
    open(<TeamWorkloadPage />, '/team/workload')
    await user.click(await screen.findByRole('tab', { name: 'Whole week' }))
    const moves = await screen.findByRole('region', { name: 'Suggested moves' })
    // Busy Bee is 4 h over; Calm Cat has 30 h free, more than Near Newt's 6 h.
    expect(moves).toHaveTextContent('4 h from Busy Bee to Calm Cat')
    expect(within(moves).getByRole('button', { name: 'Shift work from Busy Bee to Calm Cat' })).toBeInTheDocument()

    const room = screen.getByRole('region', { name: 'Has room' })
    const order = () => within(room).getAllByRole('progressbar').map((bar) => bar.getAttribute('aria-label'))
    // Free to full by default: the groups and the people in them.
    expect(screen.getAllByRole('region').map((region) => region.getAttribute('aria-label')).filter((label) => label !== 'Suggested moves')).toEqual(['Has room', 'Nearly full', 'Over their week'])
    expect(order()).toEqual(['Calm Cat load', 'Ace Ant load'])
    await user.selectOptions(screen.getByRole('combobox', { name: 'Sort' }), 'full')
    expect(order()).toEqual(['Ace Ant load', 'Calm Cat load'])
    expect(screen.getAllByRole('progressbar')[0]).toHaveAttribute('aria-label', 'Busy Bee load')
  })

  it('suggests work only to someone in the department where it is, and never picks more than they have room for', async () => {
    const user = userEvent.setup()
    const [busy, calm, near] = workload
    // Calm Cat has the most room but is not in Web (3), where Busy Bee's work is. Near Newt is, with 6 h free.
    api.getTeamDashboard.mockResolvedValue(dashboard({ workload: [
      { ...busy, departments: [3], work_in: [3] },
      { ...calm, departments: [4], work_in: [] },
      { ...near, departments: [3], work_in: [3] },
    ] }))
    api.getTeamTasks.mockResolvedValue({
      tasks: [task({ id: 31, title: 'Big rebuild', estimate_hours: 10, assignees: [{ id: 2, name: 'Busy Bee' }] })],
      counts, meta: { total: 1, page: 1, last_page: 1 }, departments: [], people: [], assignable: { 3: [{ id: 2, name: 'Busy Bee' }, { id: 4, name: 'Near Newt' }] },
    })
    open(<TeamWorkloadPage />, '/team/workload')
    await user.click(await screen.findByRole('tab', { name: 'Whole week' }))
    const moves = screen.getByRole('region', { name: 'Suggested moves' })
    expect(moves).toHaveTextContent('4 h from Busy Bee to Near Newt')
    expect(moves).not.toHaveTextContent('Calm Cat')

    await user.click(screen.getByRole('button', { name: 'Shift work' }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByLabelText('Give it to')).toHaveValue('4')
    await user.click(await within(dialog).findByRole('button', { name: 'Pick enough to cover the overload' }))
    expect(within(dialog).getByRole('checkbox', { name: /Big rebuild/ })).not.toBeChecked()
    expect(within(dialog).getByText(/No task fits in the 6 h Near Newt has free/)).toBeInTheDocument()
  })

  it('shifts work from someone over their week to someone with room, only where they can take it', async () => {
    const user = userEvent.setup()
    const shared = [{ id: 2, name: 'Busy Bee' }, { id: 3, name: 'Calm Cat' }, { id: 4, name: 'Near Newt' }]
    api.getTeamTasks.mockResolvedValue({
      tasks: [
        task({ id: 21, title: 'Header', estimate_hours: 3, due_date: '2027-03-09', assignees: [{ id: 2, name: 'Busy Bee' }] }),
        task({ id: 22, title: 'Footer', estimate_hours: 2, due_date: '2027-03-02', assignees: [{ id: 2, name: 'Busy Bee' }] }),
        task({ id: 23, title: 'Ad set', estimate_hours: 5, space: { id: 4, name: 'Ads' }, assignees: [{ id: 2, name: 'Busy Bee' }] }),
      ],
      counts, meta: { total: 3, page: 1, last_page: 1 }, departments: [], people: shared,
      assignable: { 3: shared, 4: [{ id: 2, name: 'Busy Bee' }] },
    })
    api.shiftTeamWork.mockResolvedValue({ moved: [{ id: 21, title: 'Header', estimate_hours: 3 }, { id: 22, title: 'Footer', estimate_hours: 2 }], skipped: [], hours: 5 })
    open(<TeamWorkloadPage />, '/team/workload')
    await user.click(await screen.findByRole('tab', { name: 'Whole week' }))
    await user.click(await screen.findByRole('button', { name: 'Shift work' }))

    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByLabelText('Give it to')).toHaveValue('3')
    // Calm Cat is not in Ads, so that task cannot go to her.
    expect(await within(dialog).findByText(/Calm Cat is not in Ads/)).toBeInTheDocument()
    expect(within(dialog).getByRole('checkbox', { name: /Ad set/ })).toBeDisabled()

    // Busy Bee is 4 h over: the last-due tasks are picked until that is covered.
    await user.click(within(dialog).getByRole('button', { name: 'Pick enough to cover the overload' }))
    expect(within(dialog).getByRole('checkbox', { name: /Header/ })).toBeChecked()
    expect(within(dialog).getByRole('checkbox', { name: /Footer/ })).toBeChecked()
    expect(within(dialog).getByText('40 h → 35 h')).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: 'Move 2 tasks' }))
    expect(api.shiftTeamWork).toHaveBeenCalledWith({ fromUserId: 2, toUserId: 3, taskIds: [21, 22] })
    expect(await screen.findByText(/2 tasks \(5 h\) moved from Busy Bee to Calm Cat/)).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Done' }))
    expect(api.getTeamDashboard).toHaveBeenCalledTimes(2)
  })

  it('gives a manager a Focus now list with one button each, and opens Shift work from it', async () => {
    const user = userEvent.setup()
    api.getTeamTasks.mockResolvedValue({ tasks: [], counts, meta: { total: 0, page: 1, last_page: 1 }, departments: [], people: [], assignable: {} })
    api.getTeamDashboard.mockResolvedValue(dashboard({ workload: workload.map((row) => ({ ...row, today_hours: 6, today_minutes: 60 })) }))
    open(<TeamDashboardPage />, '/team')
    const focus = await screen.findByRole('region', { name: 'Focus now' })
    expect(within(focus).getByText('4 things need you, most important first.')).toBeInTheDocument()
    expect(within(focus).getByRole('link', { name: 'Review' })).toHaveAttribute('href', '/team/tasks?view=in_review&led=1')
    expect(within(focus).getByText('3 people have time left today')).toBeInTheDocument()
    await user.click(within(focus).getByRole('button', { name: 'Shift work' }))
    expect(await screen.findByRole('dialog', { name: 'Shift work from Busy Bee' })).toBeInTheDocument()
  })

  it('lets the administrator create a missing department, and its first list, without leaving the page', async () => {
    const user = userEvent.setup()
    api.getTeamSidebar.mockResolvedValueOnce({ can_manage: true, departments: [{ id: 3, name: 'Web', archived: false }] })
      .mockResolvedValue({ can_manage: true, departments: [{ id: 3, name: 'Web', archived: false }, { id: 9, name: 'SEO', archived: false }] })
    api.createTeamSpace.mockResolvedValue({ space: { id: 9, name: 'SEO' } })
    // The department has a list once the first one is made.
    api.getTeamSpace.mockImplementation(async () => ({ space: { id: 9, name: 'SEO', members: [], permissions: { assign_others: true, create_list: true }, assignable_ids: [] }, lists: api.createTeamList.mock.calls.length > 0 ? [{ id: 12, name: 'General', archived: false }] : [], kinds: [], tasks: [] }))
    api.createTeamList.mockResolvedValue({ list: { id: 12 } })
    open(<TeamAssignPage />, '/team/assign')

    await user.selectOptions(await screen.findByRole('combobox', { name: 'Department' }), 'new')
    await user.type(screen.getByRole('textbox', { name: /Name/ }), 'SEO')
    await user.click(screen.getByRole('button', { name: 'Create department' }))
    expect(api.createTeamSpace).toHaveBeenCalledWith(expect.objectContaining({ name: 'SEO' }))
    expect(await screen.findByText('SEO has no lists yet')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Make the list' }))
    expect(api.createTeamList).toHaveBeenCalledWith(9, { name: 'General' })
    expect(await screen.findByRole('button', { name: 'Assign task' })).toBeInTheDocument()
  })

  it('counts somebody away all week with work planned as over', () => {
    expect(loadOf({ capacity_hours: 0, estimated_hours: 5 })).toMatchObject({ level: 'over', over: 5, free: 0 })
    expect(loadOf({ capacity_hours: 0, estimated_hours: 0 })).toMatchObject({ level: 'away' })
  })
})


