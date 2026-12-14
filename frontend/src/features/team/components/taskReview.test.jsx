import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ToastProvider } from '../../../components/ui'

const api = vi.hoisted(() => ({ updateTeamTask: vi.fn(), addTeamComment: vi.fn(), teamFileUrl: vi.fn(() => '/file') }))
vi.mock('../../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { TaskReview } = await import('./TaskReview')

const task = {
  id: 9, status: 'in_review', description: 'A banner for the sale', acceptance_criteria: '- Uses brand colours\n- Works on a phone',
  due_date: '2027-02-10', estimate_hours: 4, logged_minutes: 300, subtasks_total: 0, subtasks_done: 0, subtasks: [],
  assignees: [{ id: 3, name: 'Sara' }], reviewer: { id: 1, name: 'Iqra' },
  checklist: [{ id: 1, title: 'Draft', done: true }, { id: 2, title: 'Export', done: false }],
  files: [{ id: 5, name: 'banner.png', size_bytes: 1000, uploaded_by: 'Sara' }],
  comments: [{ id: 1, author: 'Sara', body: 'Handed in for review: in Figma', at: '2027-02-09T10:00:00Z' }],
  history: [{ id: 1, action: 'changed', actor: 'Sara', at: '2027-02-09T10:00:00Z', changes: [{ field: 'Status', from: 'In progress', to: 'In review' }] }],
  permissions: { approve: true, change_status: true, set_reviewer: true },
}

const show = (props) => render(<ToastProvider><TaskReview task={task} userId={1} onChanged={() => {}} {...props} /></ToastProvider>)

describe('reviewing a task', () => {
  beforeEach(() => [api.updateTeamTask, api.addTeamComment].forEach((fn) => fn.mockReset().mockResolvedValue({})))

  it('puts everything to check in one place and approves', async () => {
    const user = userEvent.setup()
    show()
    expect(screen.getByText('A banner for the sale')).toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: 'Uses brand colours' })).not.toBeChecked()
    expect(screen.getByText('5 h of 4 h planned')).toBeInTheDocument()
    expect(screen.getByText('1 of 2 done')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'banner.png' })).toHaveAttribute('href', '/file')

    await user.click(screen.getByRole('button', { name: /Approve task/ }))
    await waitFor(() => expect(api.updateTeamTask).toHaveBeenCalledWith(9, { status: 'done' }))
  })

  it('sends it back with the kind of change, the note and a new date', async () => {
    const user = userEvent.setup()
    show()
    await user.click(screen.getByRole('button', { name: /Request changes/ }))
    expect(screen.getByRole('button', { name: 'Send back' })).toBeDisabled()
    await user.click(screen.getByRole('button', { name: 'Design' }))
    await user.type(screen.getByRole('textbox', { name: /exactly what to change/ }), 'Make the title bigger')
    await user.type(screen.getByLabelText('New due date (optional)'), '2027-02-15')
    await user.click(screen.getByRole('button', { name: 'Send back' }))

    await waitFor(() => expect(api.updateTeamTask).toHaveBeenCalledWith(9, { status: 'in_progress', due_date: '2027-02-15' }))
    expect(api.addTeamComment).toHaveBeenCalledWith(9, 'Changes requested (Design): Make the title bigger')
  })

  it('lets the person doing it see what to change and hand it in again', async () => {
    const user = userEvent.setup()
    show({ userId: 3, task: { ...task, status: 'in_progress', comments: [{ id: 2, author: 'Iqra', body: 'Changes requested: bigger title' }] } })
    expect(screen.getByText('Iqra asked for changes')).toBeInTheDocument()
    await user.type(screen.getByRole('textbox', { name: 'What did you do?' }), 'Bigger now')
    await user.click(screen.getByRole('button', { name: 'Send for review' }))

    await waitFor(() => expect(api.updateTeamTask).toHaveBeenCalledWith(9, { status: 'in_review' }))
    expect(api.addTeamComment).toHaveBeenCalledWith(9, 'Handed in for review: Bigger now')
  })

  it('gives the person who handed it in no way to approve their own work', () => {
    show({ userId: 3, task: { ...task, permissions: { approve: false, change_status: true, set_reviewer: false } } })
    expect(screen.queryByRole('button', { name: /Approve/ })).not.toBeInTheDocument()
    expect(screen.getByText('Waiting for Iqra to review this.')).toBeInTheDocument()
  })
})
