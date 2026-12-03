import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { draftChanges, filterTasks, NO_FILTERS, toDraft } from './teamTasks'

const me = { id: 2, name: 'Mo Member', role: 'employee' }
const row = (extra) => ({
  id: 10, list_id: 5, parent_id: null, title: 'Fix the checkout page', status: 'todo', priority: 'normal', kind: null,
  start_date: null, due_date: null, estimate_hours: null, blocked_reason: null, progress: 0, subtasks_total: 0, subtasks_done: 0,
  assignees: [], created_by_id: 1, permissions: { change_status: true, delete: false }, subtasks: [], ...extra,
})
const payload = () => ({
  space: {
    id: 3, name: 'Web', description: null, archived: false, standing: 'member',
    members: [{ id: 1, name: 'Lena Lead', is_lead: true, is_active: true }, { id: 2, name: 'Mo Member', is_lead: false, is_active: true }],
    permissions: { manage: false, create_list: false, assign_others: false },
  },
  lists: [{ id: 5, name: 'Company website', archived: false }],
  tasks: [row(), row({ id: 11, title: 'Not mine to move', permissions: { change_status: false, delete: false } })],
  kinds: [],
})
const api = {
  getTeamSpace: vi.fn(async () => payload()),
  getTeamTask: vi.fn(async () => ({ task: { ...row(), description: null, list: { id: 5, name: 'Company website', archived: false }, parent: null, created_by: 'Lena Lead', history: [] } })),
  createTeamTask: vi.fn(async () => ({})),
  updateTeamTask: vi.fn(async () => ({})),
}
vi.mock('../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))
vi.mock('../../auth/useAuth', () => ({ useAuth: () => ({ user: me }) }))
vi.mock('../../components/ui', async (original) => ({ ...(await original()), useToast: () => ({ showToast: () => {} }) }))

const { TeamSpacePage } = await import('./pages/TeamSpacePage')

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

  it('opens the task named in the address and lets a member assign only themselves', async () => {
    show('/team/spaces/3?task=10')
    expect(await screen.findByRole('checkbox', { name: 'Mo Member (me)' })).toBeInTheDocument()
    expect(screen.queryByRole('checkbox', { name: 'Lena Lead' })).not.toBeInTheDocument()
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
    expect(draftChanges(before, { ...before, due_date: '', estimate_hours: '2.5' })).toEqual({ due_date: null, estimate_hours: 2.5 })
  })
})
