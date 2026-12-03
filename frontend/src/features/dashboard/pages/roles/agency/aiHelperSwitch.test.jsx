import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ getAiSettings: vi.fn(), saveAiSettings: vi.fn() }))
vi.mock('../../../../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { AiHelperSwitch } = await import('./AiHelperSwitch')

const base = {
  available: true,
  enabled: true,
  sent: [{ what: 'Ticket drafts', items: ['The title, description and service you typed on the ticket form'] }],
  never: ['Anything that looks like a password or key'],
}

beforeEach(() => {
  Object.values(api).forEach((fn) => fn.mockReset())
  api.getAiSettings.mockResolvedValue(base)
})

describe('AI helpers switch', () => {
  it('shows the state and what is sent, and turns the helpers off and back on', async () => {
    const user = userEvent.setup()
    api.saveAiSettings.mockResolvedValueOnce({ ...base, enabled: false }).mockResolvedValueOnce(base)
    render(<AiHelperSwitch />)

    expect(await screen.findByText('On for you and your clients.')).toBeInTheDocument()
    expect(screen.getByText('The title, description and service you typed on the ticket form')).toBeInTheDocument()
    expect(screen.getByText('Anything that looks like a password or key')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Turn off AI helpers' }))
    expect(await screen.findByText('Off. Nobody in your agency can use them.')).toBeInTheDocument()
    expect(api.saveAiSettings).toHaveBeenLastCalledWith(false)

    await user.click(screen.getByRole('button', { name: 'Turn on AI helpers' }))
    expect(await screen.findByText('On for you and your clients.')).toBeInTheDocument()
    expect(api.saveAiSettings).toHaveBeenLastCalledWith(true)
  })

  it('is hidden where the helpers are not offered', async () => {
    api.getAiSettings.mockResolvedValue({ ...base, available: false, enabled: false })
    const { container } = render(<AiHelperSwitch />)

    await waitFor(() => expect(api.getAiSettings).toHaveBeenCalled())
    expect(container).toBeEmptyDOMElement()
  })
})
