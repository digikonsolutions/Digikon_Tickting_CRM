import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ suggestAssignee: vi.fn() }))
vi.mock('../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { AssigneeSuggestion } = await import('./components/AssigneeSuggestion')

const answer = {
  clear: true,
  message: null,
  suggestions: [
    { id: 5, name: 'Alice Able', reasons: ['Already works with Northwind.'], warnings: [] },
    { id: 6, name: 'Bob Baker', reasons: ['2 open support tickets.'], warnings: ['Away until 5 Dec.'] },
  ],
  reviewer: { id: 7, name: 'Cara Cole', warnings: [] },
  reviewer_message: null,
  record: { decided: 5, accepted: 4 },
}
const ticket = { ref: 'DG-1001', assigned_to: null, reviewer: null }
const ask = () => userEvent.setup().click(screen.getByRole('button', { name: 'Suggest who should take this' }))

beforeEach(() => {
  api.suggestAssignee.mockReset()
  api.suggestAssignee.mockResolvedValue(answer)
})

describe('assignee suggestion', () => {
  it('asks only when pressed, shows the reasons and assigns nothing by itself', async () => {
    const onAssign = vi.fn()
    render(<AssigneeSuggestion ticket={ticket} onAssign={onAssign} />)
    expect(api.suggestAssignee).not.toHaveBeenCalled()
    await ask()

    expect(await screen.findByText('Alice Able')).toBeInTheDocument()
    expect(api.suggestAssignee).toHaveBeenCalledExactlyOnceWith('DG-1001')
    expect(screen.getByText('Best match')).toBeInTheDocument()
    expect(screen.getByText('Already works with Northwind.')).toBeInTheDocument()
    expect(screen.getByText('Away until 5 Dec.')).toBeInTheDocument()
    expect(screen.getByText('First suggestion taken 4 of 5 times so far.')).toBeInTheDocument()
    expect(onAssign).not.toHaveBeenCalled()
  })

  it('makes the chosen person owner, and the suggested checker reviewer', async () => {
    const user = userEvent.setup()
    const onAssign = vi.fn()
    render(<AssigneeSuggestion ticket={ticket} onAssign={onAssign} />)
    await ask()

    await user.click(await screen.findByRole('button', { name: 'Make Bob Baker the owner' }))
    expect(onAssign).toHaveBeenLastCalledWith({ assigned_to_id: 6 }, 'Owner changed.')
    await user.click(screen.getByRole('button', { name: 'Make reviewer' }))
    expect(onAssign).toHaveBeenLastCalledWith({ reviewer_id: 7 }, 'Reviewer changed.')
  })

  it('marks the present owner and offers no second reviewer', async () => {
    render(<AssigneeSuggestion ticket={{ ...ticket, assigned_to: { id: 5 }, reviewer: { id: 9 } }} onAssign={() => {}} />)
    await ask()

    expect(await screen.findByRole('button', { name: 'Make Alice Able the owner' })).toBeDisabled()
    expect(screen.queryByRole('button', { name: 'Make reviewer' })).not.toBeInTheDocument()
  })

  it('shows a problem and can be tried again', async () => {
    api.suggestAssignee.mockRejectedValue(Object.assign(new Error('Too many requests.'), { status: 429 }))
    render(<AssigneeSuggestion ticket={ticket} onAssign={() => {}} />)
    await ask()

    expect(await screen.findByRole('alert')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Suggest who should take this' })).toBeEnabled()
  })
})
