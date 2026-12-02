import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { authService } from '../../auth/authService'
import { TurnFeedback } from './TurnFeedback'

describe('TurnFeedback', () => {
  beforeEach(() => vi.restoreAllMocks())

  it('shows nothing when the answer has no logged turn', () => {
    const { container } = render(<TurnFeedback turn={null} />)
    expect(container).toBeEmptyDOMElement()
  })

  it('rates an answer and takes the rating back on a second press', async () => {
    const rate = vi.spyOn(authService, 'rateAssistantTurn')
      .mockResolvedValueOnce({ rating: 'down' })
      .mockResolvedValueOnce({ rating: null })
    render(<TurnFeedback turn={7} />)

    await userEvent.click(screen.getByRole('button', { name: 'No' }))
    expect(rate).toHaveBeenLastCalledWith(7, 'down')
    expect(screen.getByRole('button', { name: 'No' })).toHaveAttribute('aria-pressed', 'true')
    expect(screen.getByText(/we will look at it/i)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'No' }))
    expect(rate).toHaveBeenLastCalledWith(7, 'none')
    expect(screen.getByRole('button', { name: 'No' })).toHaveAttribute('aria-pressed', 'false')
  })

  it('says so when the rating could not be saved', async () => {
    vi.spyOn(authService, 'rateAssistantTurn').mockRejectedValue(new Error('x'))
    render(<TurnFeedback turn={7} />)
    await userEvent.click(screen.getByRole('button', { name: 'Yes' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Could not save that.')
  })
})
