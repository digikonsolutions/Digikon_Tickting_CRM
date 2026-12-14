import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({
  getTeamAssistantStatus: vi.fn(), askTeamAssistant: vi.fn(), createTeamList: vi.fn(), createTeamTask: vi.fn(),
  updateTeamTask: vi.fn(), addTeamComment: vi.fn(), addTeamChecklistItem: vi.fn(),
}))
vi.mock('../../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { TeamAssistant } = await import('./TeamAssistant')

const usage = { limit: 20, used: 0, left: 20, paused: false }
const steps = [
  { key: 's1', summary: 'Create the list "Launch"', details: [], needs: null, calls: [{ call: 'create_list', ref: 's1', name: 'Launch' }] },
  { key: 's2', summary: 'Create the task "Write copy" in Launch', details: ['Assign: Mira'], needs: 's1', calls: [{ call: 'create_task', list_ref: 's1', task: { title: 'Write copy', assignee_ids: [3] }, checklist: ['Draft'] }] },
  { key: 's3', summary: 'Send "Banner" back to In progress', details: [], needs: null, calls: [{ call: 'comment', task_id: 9, body: 'Blurred' }, { call: 'update_task', task_id: 9, changes: { status: 'in_progress' } }] },
]

async function showSteps(user) {
  await user.click(await screen.findByRole('button', { name: 'Ask AI' }))
  await user.type(screen.getByRole('textbox', { name: 'What do you need?' }), 'do it')
  await user.click(screen.getByRole('button', { name: 'Build the steps' }))
  await screen.findByRole('list', { name: 'Steps' })
}

describe('TeamAssistant', () => {
  beforeEach(() => {
    Object.values(api).forEach((fn) => fn.mockReset().mockResolvedValue({}))
    api.getTeamAssistantStatus.mockResolvedValue({ available: true, test_mode: false, usage, spaces: [{ id: 5, name: 'Design' }] })
    api.askTeamAssistant.mockResolvedValue({ steps, skipped: ['"Logo" is not waiting for review.'], questions: [], message: null, usage })
    api.createTeamList.mockResolvedValue({ list: { id: 40 } })
    api.createTeamTask.mockResolvedValue({ task: { id: 70 } })
  })

  it('changes nothing until Run, then sends the steps in order', async () => {
    const user = userEvent.setup()
    const onChanged = vi.fn()
    render(<TeamAssistant spaceId={5} onChanged={onChanged} />)
    await showSteps(user)

    expect(api.askTeamAssistant).toHaveBeenCalledWith(5, 'do it')
    expect(screen.getByText('"Logo" is not waiting for review.')).toBeInTheDocument()
    expect(api.createTeamList).not.toHaveBeenCalled()
    expect(api.updateTeamTask).not.toHaveBeenCalled()

    await user.click(screen.getByRole('button', { name: 'Run 3 steps' }))
    await waitFor(() => expect(onChanged).toHaveBeenCalled())
    expect(api.createTeamList).toHaveBeenCalledWith(5, { name: 'Launch' })
    expect(api.createTeamTask).toHaveBeenCalledWith(40, { title: 'Write copy', assignee_ids: [3] })
    expect(api.addTeamChecklistItem).toHaveBeenCalledWith(70, 'Draft')
    expect(api.addTeamComment).toHaveBeenCalledWith(9, 'Blurred')
    expect(api.updateTeamTask).toHaveBeenCalledWith(9, { status: 'in_progress' })
    expect(screen.getAllByText('Done.')).toHaveLength(3)
    expect(screen.queryByRole('button', { name: /^Run/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Fix with AI' })).not.toBeInTheDocument()
  })

  it('leaves out an unticked step and what depends on it, and says what failed', async () => {
    const user = userEvent.setup()
    api.updateTeamTask.mockRejectedValue({ message: 'Invalid', errors: { status: ['This task waits for: Logo.'] } })
    render(<TeamAssistant spaceId={5} />)
    await showSteps(user)

    await user.click(screen.getByRole('checkbox', { name: 'Create the list "Launch"' }))
    expect(screen.getByRole('checkbox', { name: 'Create the task "Write copy" in Launch' })).toBeDisabled()
    await user.click(screen.getByRole('button', { name: 'Run 1 step' }))

    expect(await screen.findByText('Only partly done: This task waits for: Logo.')).toBeInTheDocument()
    expect(api.createTeamList).not.toHaveBeenCalled()
    expect(api.createTeamTask).not.toHaveBeenCalled()

    // Fix with AI sends back what failed and why, and shows new steps to check before anything runs.
    api.askTeamAssistant.mockResolvedValue({ steps: [{ ...steps[2], summary: 'Finish "Logo" first' }], skipped: [], questions: [], message: null, usage })
    await user.click(screen.getByRole('button', { name: 'Fix with AI' }))
    expect(await screen.findByRole('checkbox', { name: 'Finish "Logo" first' })).toBeChecked()
    const [, repair] = api.askTeamAssistant.mock.calls.at(-1)
    expect(repair).toContain('This task waits for: Logo.')
    expect(repair).toContain('The first request was: do it')
    expect(api.updateTeamTask).toHaveBeenCalledTimes(1)
  })

  it('is not drawn for a department the person does not lead', async () => {
    render(<TeamAssistant spaceId={8} />)
    await waitFor(() => expect(api.getTeamAssistantStatus).toHaveBeenCalled())
    expect(screen.queryByRole('button', { name: 'Ask AI' })).not.toBeInTheDocument()
  })
})
