import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ToastProvider } from '../../components/ui'

const api = vi.hoisted(() => ({ checkTeamAssignment: vi.fn(), getTeamGroups: vi.fn(), createTeamGroup: vi.fn(), getTeamScorecard: vi.fn(), createTeamTask: vi.fn() }))
vi.mock('../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { NewTaskModal } = await import('./components/NewTaskModal')
const { DepartmentTeams } = await import('./components/DepartmentTeams')
const { TeamScorecard } = await import('./components/TeamScorecard')

const open = (node) => render(<MemoryRouter><ToastProvider>{node}</ToastProvider></MemoryRouter>)
const people = [{ id: 1, name: 'Lena Lead', is_active: true }, { id: 2, name: 'Mia Mate', is_active: true }, { id: 3, name: 'Otto Other', is_active: true }]

describe('Team management additions', () => {
  beforeEach(() => Object.values(api).forEach((fn) => fn.mockReset()))

  it('warns before a task is given away, and sends the reviewer, criteria and skills', async () => {
    const user = userEvent.setup()
    api.checkTeamAssignment.mockResolvedValue({ people: [{ user_id: 2, name: 'Mia Mate', warnings: ['Their profile does not list Webflow.'] }] })
    api.createTeamTask.mockResolvedValue({ task: { id: 9 } })
    open(<NewTaskModal lists={[{ id: 5, name: 'Sites' }]} defaultListId={5} spaceId={4} people={people} userId={1} canAssignOthers kinds={[]} onClose={() => {}} onCreated={() => {}} />)

    await user.type(screen.getByRole('textbox', { name: /Title/ }), 'Landing page')
    await user.selectOptions(screen.getByRole('combobox', { name: 'Assign to' }), '2')
    await user.selectOptions(screen.getByRole('combobox', { name: 'Reviewer' }), '3')
    await user.type(screen.getByRole('textbox', { name: 'Skills needed' }), 'Webflow')
    await user.type(screen.getByRole('textbox', { name: 'Acceptance criteria' }), 'Loads on a phone')
    expect(await screen.findByText(/does not list Webflow/)).toBeInTheDocument()
    expect(api.checkTeamAssignment).toHaveBeenLastCalledWith(4, expect.objectContaining({ assignee_ids: [2], required_skills: ['Webflow'] }))

    // The warning is advice: the task can still be made.
    await user.click(screen.getByRole('button', { name: 'Create task' }))
    expect(api.createTeamTask).toHaveBeenCalledWith(5, expect.objectContaining({ assignee_ids: [2], reviewer_id: 3, required_skills: ['Webflow'], acceptance_criteria: 'Loads on a phone' }))
  })

  it('offers someone who leads a team only themselves and their people', () => {
    open(<NewTaskModal lists={[{ id: 5, name: 'Sites' }]} defaultListId={5} people={people} userId={1} canAssignOthers={false} assignableIds={[1, 2]} kinds={[]} onClose={() => {}} onCreated={() => {}} />)
    expect(screen.getByRole('option', { name: 'Mia Mate' })).toBeInTheDocument()
    expect(screen.queryByRole('option', { name: 'Otto Other' })).not.toBeInTheDocument()
    expect(screen.queryByRole('combobox', { name: 'Reviewer' })).not.toBeInTheDocument()
  })

  it('shows teams with their load to someone who may see it, and makes a new one', async () => {
    const user = userEvent.setup()
    api.getTeamGroups.mockResolvedValue({ can_manage: true, teams: [{ id: 1, name: 'Front end', lead: { id: 1, name: 'Lena Lead' }, sees_load: true, members: [{ id: 2, name: 'Mia Mate', open_tasks: 3, in_review: 1, estimated_hours: 20, capacity_hours: 14.4, days_off: 3, load: 139 }] }] })
    api.createTeamGroup.mockResolvedValue({})
    open(<DepartmentTeams spaceId={4} members={people} />)

    expect(await screen.findByText(/20 h of 14.4 h/)).toHaveTextContent('3 days off in the next 7')
    await user.click(screen.getByRole('button', { name: 'New team' }))
    await user.type(screen.getByRole('textbox', { name: /Team name/ }), 'Back end')
    await user.selectOptions(screen.getByRole('combobox', { name: 'Team lead' }), '3')
    await user.click(screen.getByRole('button', { name: 'Save team' }))
    expect(api.createTeamGroup).toHaveBeenCalledWith(4, { name: 'Back end', lead_id: 3, member_ids: [] })
  })

  it('puts the scorecard measures side by side and says how they are counted', async () => {
    api.getTeamScorecard.mockResolvedValue({
      from: '2027-02-01', to: '2027-03-02', timezone: 'Asia/Karachi',
      departments: [{
        id: 4, name: 'Web', managers: ['Lena Lead'], on_time: { rate: 75, on_time: 3, with_due_date: 4 }, overdue: { count: 1, average_days: 4, oldest_days: 4 },
        rework: { rate: null, reviewed: 0, sent_back: 0 }, review_hours: 72, blocked: { now: 0, cleared: 0, average_hours: null },
        estimate: { used_percent: 120, tasks: 2 }, balance: { over: 1, without_work: 0, people: 5 },
      }],
    })
    open(<TeamScorecard />)

    expect(await screen.findByText('75%')).toBeInTheDocument()
    expect(screen.getByText('3 days')).toBeInTheDocument()
    expect(screen.getByText('Managed by Lena Lead')).toBeInTheDocument()
    expect(screen.getByText('How each measure is counted')).toBeInTheDocument()
  })

  it('draws no scorecard for a plain member', async () => {
    api.getTeamScorecard.mockRejectedValue({ status: 403, message: 'No' })
    open(<TeamScorecard />)
    await vi.waitFor(() => expect(screen.queryByText('Manager scorecard')).not.toBeInTheDocument())
  })
})
