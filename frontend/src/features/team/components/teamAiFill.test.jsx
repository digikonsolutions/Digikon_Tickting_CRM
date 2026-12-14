import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ getTeamAssistantStatus: vi.fn(), askTeamAssistant: vi.fn(), createTeamTask: vi.fn() }))
vi.mock('../../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { NewTaskForm } = await import('./NewTaskModal')

describe('Fill with AI on a new task', () => {
  beforeEach(() => {
    Object.values(api).forEach((fn) => fn.mockReset().mockResolvedValue({}))
    api.getTeamAssistantStatus.mockResolvedValue({ available: true, spaces: [{ id: 5, name: 'Design' }] })
  })

  it('fills the fields from one sentence and creates nothing until saved', async () => {
    const user = userEvent.setup()
    api.askTeamAssistant.mockResolvedValue({ steps: [{ key: 's1', calls: [{ call: 'create_task', list_id: 8, task: { title: 'Landing page copy', assignee_ids: [3], priority: 'high', due_date: '2027-02-12', estimate_hours: 4 }, checklist: [] }] }], questions: [], skipped: [] })
    render(<NewTaskForm lists={[{ id: 8, name: 'This week' }]} people={[{ id: 3, name: 'Sara' }]} userId={1} canAssignOthers spaceId={5} onCreated={() => {}} />)

    await user.type(await screen.findByRole('textbox', { name: /Fill with AI/ }), 'copy for Sara, Friday')
    await user.click(screen.getByRole('button', { name: 'Fill the form' }))

    await waitFor(() => expect(screen.getByRole('textbox', { name: /Title/ })).toHaveValue('Landing page copy'))
    expect(api.askTeamAssistant).toHaveBeenCalledWith(5, 'Create one new task in the list "This week": copy for Sara, Friday')
    expect(screen.getByLabelText('Assign to')).toHaveValue('3')
    expect(screen.getByLabelText('Priority')).toHaveValue('high')
    expect(screen.getByLabelText('Estimate (hours)')).toHaveValue(4)
    expect(api.createTeamTask).not.toHaveBeenCalled()
  })
})
